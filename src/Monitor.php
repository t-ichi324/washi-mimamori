<?php
declare(strict_types=1);

namespace Mimamori;

/**
 * 確認・記録・通知。画面（notify: false）と cron（notify: true）が同じ処理を通る。
 *
 * - 「当日」は /_health?hours=<0 時からの経過時間> で取る。0 時をまたぐ最初の 1 時間は前日分の件数が少し混ざるが、
 *   種類ごとの記録は最終発生が当日のものだけにする
 * - 画面からの確認でも記録（issues）は残すが、通知の状態（応答なしの回数・通知済み）は cron だけが進める。
 *   画面で先に見つけたエラーも、次の cron で通知される
 *
 * 通知（cron のとき。1 回の実行で 1 通にまとめる）:
 *   エラー        まだ知らせていない種類があればメール（同じ種類は 1 日 1 通）
 *   警告が多い    当日の警告が warn_limit 以上で 1 日 1 通
 *   応答なし      down_after 回続いたら 1 通。復旧したら「復旧」を 1 通
 *   日次の報告    daily_report_hour 以降の最初の実行で、異常が無くても全サイトのまとめを 1 通
 */
final class Monitor
{
    public const LABELS = ['ok' => '正常', 'warn' => '警告', 'error' => 'エラー', 'down' => '応答なし'];

    public function __construct(private array $config, private Store $store, private Mailer $mailer) {}

    /**
     * @param string[]|null $keys 確認するサイト。null なら全部
     * @return array<string, array> サイトごとの結果（画面用）
     */
    public function run(?array $keys, bool $notify, ?int $now = null): array
    {
        $now ??= time();
        $sites = $keys === null ? $this->config['sites'] : array_intersect_key($this->config['sites'], array_flip($keys));
        $day = date('Y-m-d', $now);
        $at = date('Y-m-d H:i:s', $now);
        $midnight = strtotime("$day 00:00:00");
        $hours = max(1, (int)ceil(($now - $midnight) / 3600));

        $fetched = $sites ? Fetcher::fetchAll($sites, $hours, (int)$this->config['timeout']) : [];
        $results = [];
        $sections = [];
        $kinds = [];   // 件名用: 種類 => サイト名[]
        foreach ($sites as $key => $site) {
            $res = $fetched[$key];
            $result = $res['ok'] ? $this->recordHealthy($site, $res, $day, $at) : $this->recordDown($site, $res, $at);
            $results[$key] = $result;
            if ($notify && $site['notify']) {
                [$found, $text] = $this->notices($site, $result, $day, $at);
                if ($text === '') continue;
                $sections[] = $text;
                foreach ($found as $kind) $kinds[$kind][] = $site['name'];
            }
        }

        if ($notify) {
            if ($sections) $this->mailer->send($this->subject($kinds), implode("\n\n", $sections) . $this->footer(), $now);
            $this->dailyReport($results, $day, $now);
            $this->store->setMeta('last_cron', $at);
            $this->store->purge((int)$this->config['keep_days'], $now);
        }
        return $results;
    }

    /** 応答が取れたとき。種類ごとの記録を残す */
    private function recordHealthy(array $site, array $res, string $day, string $at): array
    {
        $data = $res['data'];
        $log = is_array($data['log'] ?? null) ? $data['log'] : null;
        $errors = (int)($log['error'] ?? 0);
        $warnings = (int)($log['warning'] ?? 0);

        $new = 0;
        foreach ($this->findings($data, $day, $at) as $issue) {
            if ($this->store->saveIssue($site['key'], $day, $issue)) $new++;
        }
        $this->store->addCheck($site['key'], $at, $data['status'], $errors, $warnings, $res['code'], '',
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return ['key' => $site['key'], 'name' => $site['name'], 'status' => $data['status'], 'errors' => $errors, 'warnings' => $warnings,
            'new' => $new, 'message' => '', 'checked_at' => $at, 'ms' => $res['ms'], 'data' => $data];
    }

    private function recordDown(array $site, array $res, string $at): array
    {
        $this->store->addCheck($site['key'], $at, 'down', 0, 0, $res['code'], $res['error'], null);
        return ['key' => $site['key'], 'name' => $site['name'], 'status' => 'down', 'errors' => 0, 'warnings' => 0,
            'new' => 0, 'message' => $res['error'], 'checked_at' => $at, 'ms' => $res['ms'], 'data' => null];
    }

    /**
     * /_health の中身を「種類ごとの記録」にする。ログの上位一覧のほか、DB・アプリ固有の確認・読めないログ行・メンテナンス中も 1 種類として扱う
     * @return list<array{fp: string, level: string, message: string, count: int, first: string, last: string}>
     */
    private function findings(array $data, string $day, string $at): array
    {
        $out = [];
        foreach ((array)($data['log']['top'] ?? []) as $g) {
            if (!in_array($g['level'] ?? '', ['error', 'warning'], true) || (string)($g['last'] ?? '') < "$day 00:00:00") continue;
            $out[] = ['fp' => (string)$g['fp'], 'level' => $g['level'], 'message' => (string)$g['message'], 'count' => (int)$g['count'],
                'first' => max((string)$g['first'], "$day 00:00:00"), 'last' => (string)$g['last']];
        }
        $one = fn(string $fp, string $level, string $message) => ['fp' => $fp, 'level' => $level, 'message' => $message, 'count' => 1, 'first' => $at, 'last' => $at];
        if (($data['db']['status'] ?? '') === 'error') $out[] = $one('db', 'error', 'DB に接続できません: ' . ($data['db']['message'] ?? ''));
        foreach ((array)($data['checks'] ?? []) as $name => $c) {
            $status = $c['status'] ?? 'ok';
            if ($status === 'ok') continue;
            $detail = array_diff_key((array)$c, ['status' => 1]);
            $out[] = $one("check:$name", $status === 'error' ? 'error' : 'warning',
                "確認「{$name}」: " . ($detail ? json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $status));
        }
        if (($data['log']['unparsed'] ?? 0) > 0) $out[] = $one('unparsed', 'warning', "読めないログ行 {$data['log']['unparsed']} 件（ログの書式が変わった可能性）");
        if (!empty($data['maintenance'])) $out[] = $one('maintenance', 'warning', 'メンテナンス中');
        return $out;
    }

    /**
     * このサイトについて知らせること。通知の状態もここで進める
     * @return array{0: list<string>, 1: string} [知らせる種類（件名用）, 本文。無ければ '']
     */
    private function notices(array $site, array $result, string $day, string $at): array
    {
        $state = $this->store->state($site['key']);
        $lines = [];
        $kinds = [];
        if ($result['status'] === 'down') {
            $state['fail_count']++;
            if ($state['fail_count'] >= (int)$this->config['down_after'] && !$state['down_notified']) {
                $lines[] = "応答なし（{$state['fail_count']} 回続けて）: {$result['message']}";
                $kinds[] = '応答なし';
                $state['down_notified'] = 1;
            }
        } else {
            if ($state['down_notified']) { $lines[] = '復旧しました'; $kinds[] = '復旧'; }
            $state['fail_count'] = 0;
            $state['down_notified'] = 0;

            $errors = $this->store->unnotifiedErrors($site['key'], $day);
            if ($errors) {
                $lines[] = 'エラー（当日 ' . $result['errors'] . ' 件）';
                $kinds[] = 'エラー';
                foreach ($errors as $e) $lines[] = '  ' . $this->issueLine($e);
                $this->store->markNotified($site['key'], $day, array_column($errors, 'fp'), $at);
            }
            $limit = $site['warn_limit'];
            if ($limit > 0 && $result['warnings'] >= $limit && $state['warn_day'] !== $day) {
                $lines[] = "警告が多くなっています（当日 {$result['warnings']} 件、上限 {$limit} 件）";
                $kinds[] = '警告多数';
                $warns = array_filter($this->store->issues($site['key'], $day), fn($i) => $i['level'] === 'warning');
                foreach (array_slice($warns, 0, 5) as $w) $lines[] = '  ' . $this->issueLine($w);
                $state['warn_day'] = $day;
            }
        }
        $this->store->saveState($state);
        if (!$lines) return [[], ''];
        return [$kinds, "■ {$site['name']}（{$site['key']}）\n" . implode("\n", $lines) . "\n" . $this->siteLink($site['key'])];
    }

    private function issueLine(array $i): string
    {
        $new = !empty($i['is_new']) ? '[NEW] ' : '';
        return sprintf('%s%s ×%d（最終 %s）', $new, $i['message'], $i['count'], substr($i['last'], 5, 11));
    }

    /** 例: [mimamori] エラー: ショップ / 応答なし: 会員サイト、社内システム（重いものから） */
    private function subject(array $kinds): string
    {
        $parts = [];
        foreach (['エラー', '応答なし', '警告多数', '復旧'] as $kind) {
            if (!empty($kinds[$kind])) $parts[] = "$kind: " . implode('、', $kinds[$kind]);
        }
        return $this->withPrefix(implode(' / ', $parts));
    }

    /** 件名の頭に mail_subject_prefix を付ける */
    private function withPrefix(string $subject): string
    {
        $prefix = trim((string)$this->config['mail_subject_prefix']);
        return $prefix !== '' ? "$prefix $subject" : $subject;
    }

    /** 日次の報告（1 日 1 通）。異常が無くても送る（届かなければ監視自体が止まっている） */
    private function dailyReport(array $results, string $day, int $now): void
    {
        $hour = $this->config['daily_report_hour'];
        if ($hour === null || (int)date('G', $now) < (int)$hour || $this->store->meta('daily_report') === $day) return;

        $over = fn(array $r) => ($limit = $this->config['sites'][$r['key']]['warn_limit'] ?? 0) > 0 && $r['warnings'] >= $limit;
        $bad = array_filter($results, fn($r) => $r['status'] !== 'ok' || $over($r));
        $subject = $this->withPrefix(sprintf('日次 %s 全%dサイト %s', $day, count($results), $bad ? '要確認 ' . count($bad) : '異常なし'));
        $lines = [];
        foreach ($results as $r) {
            $label = self::LABELS[$r['status'] === 'ok' && $over($r) ? 'warn' : $r['status']];
            $line = sprintf('%-6s %s（%s）', $label, $r['name'], $r['key']);
            $line .= $r['status'] === 'down' ? "  {$r['message']}" : "  エラー {$r['errors']} / 警告 {$r['warnings']}" . ($over($r) ? '（上限超え）' : '') . ($r['new'] ? " / NEW {$r['new']}" : '');
            $lines[] = $line;
        }
        $this->mailer->send($subject, implode("\n", $lines) . $this->footer(), $now);
        $this->store->setMeta('daily_report', $day);
    }

    private function siteLink(string $key): string
    {
        return $this->config['site_url'] !== '' ? rtrim($this->config['site_url'], '/') . '/?site=' . rawurlencode($key) : '';
    }

    /** 署名（mail_signature）と画面の URL。どちらも空なら付けない */
    private function footer(): string
    {
        $lines = array_filter([trim((string)$this->config['mail_signature']), (string)$this->config['site_url']], 'strlen');
        return $lines ? "\n\n--\n" . implode("\n", $lines) : '';
    }
}
