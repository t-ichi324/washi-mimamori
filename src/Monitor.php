<?php
declare(strict_types=1);

namespace Mimamori;

/**
 * 確認・記録・通知。画面と cron が同じ取得・記録を通り、違いは cron だけがメールを送ること。
 *
 * - 取る範囲はサイトごとに「前回の確認でサイトが返した checked_at より後」（/_health?since=）。画面を開いたときも cron も
 *   同じ続きから取って記録するので、期間が重ならず取りこぼしも無い。初回は 24 時間前から、最大 7 日前まで。
 *   同時に取りに行かないよう storage/check.lock で順番にする
 * - 画面の件数は記録から直近 24 時間分を足したもの（summarize）
 * - 通知の状態（応答なしの回数・通知済み）は cron だけが進める。画面で先に見つけたものも次の cron で知らせる
 *
 * - config のサイトごとの ignore（fp の一覧）は、画面・記録・件数・状態のどれからも外す（直せない既知のエラーで通知が埋もれないように）
 * - Washi の応答に加えて、ここでも確かめる: SSL 証明書の残り日数・時差（tz）の違い・上位 10 件に入らなかったエラー
 *
 * 通知（cron のとき。1 回の実行で 1 通にまとめる）:
 *   エラー        まだ知らせていない種類があればメール（同じ種類は 1 日 1 通）
 *   警告が多い    その日の警告の合計が warn_limit 以上で 1 日 1 通
 *   応答なし      down_after 回続いたら 1 通。復旧したら「復旧」を 1 通
 *   日次の報告    daily_report_hour 以降の最初の実行で、前回の報告からの全サイトのまとめを 1 通（異常が無くても）
 * 「通知した」の記録は、メールを送れたときだけ残す（送れなければ次の実行でもう一度送る）。
 * 終わったら heartbeat_url を GET する（外部の死活監視。監視サイト自体が止まったら外から知らせてもらう）。
 */
final class Monitor
{
    // 状態の呼び名（画面とメールで同じ）。warn を「注意」にするのは、ログの「警告」（件数）と紛らわしくしないため
    public const LABELS = ['ok' => '正常', 'warn' => '注意', 'error' => 'エラー', 'down' => '応答なし'];
    public const MAX_DAYS = 7;
    public const SCREEN_HOURS = 24;
    public const RANK = ['ok' => 0, 'warn' => 1, 'error' => 2, 'down' => 3];

    public function __construct(private array $config, private Store $store, private Mailer $mailer) {}

    /**
     * 取得して記録する。$notify（cron）ならメール・日次の報告・後片付けも
     * @param string[]|null $keys 確認するサイト。null なら全部
     * @return array<string, array> サイトごとの結果（今回の期間の分）
     */
    public function run(?array $keys, bool $notify, ?int $now = null): array
    {
        $now ??= time();
        $sites = $keys === null ? $this->config['sites'] : array_intersect_key($this->config['sites'], array_flip($keys));
        $day = date('Y-m-d', $now);
        $at = date('Y-m-d H:i:s', $now);

        $lock = fopen($this->config['storage'] . '/check.lock', 'c');
        if ($lock !== false) flock($lock, LOCK_EX);   // 画面と cron が同じ範囲を二重に取らないように
        try {
            $since = [];
            foreach ($sites as $key => $site) $since[$key] = $this->since($key, $now);
            $fetched = $sites ? Fetcher::fetchAll($sites, $since, (int)$this->config['timeout'], $now) : [];
            $results = [];
            foreach ($sites as $key => $site) {
                $res = $fetched[$key];
                $results[$key] = $res['ok'] ? $this->recordHealthy($site, $res, $since[$key], $at) : $this->recordDown($site, $res, $since[$key], $at);
            }
        } finally {
            if ($lock !== false) { flock($lock, LOCK_UN); fclose($lock); }
        }
        if (!$notify) return $results;

        $sections = [];
        $kinds = [];     // 件名用: 種類 => サイト名[]
        $commits = [];   // 送れたら残す「通知した」の記録
        foreach ($sites as $key => $site) {
            if (!$site['notify']) continue;
            [$found, $text, $commit] = $this->notices($site, $results[$key], $day, $at, $now);
            if ($text === '') continue;
            $sections[] = $text;
            $commits[] = $commit;
            foreach ($found as $kind) $kinds[$kind][] = $site['name'];
        }
        if ($sections && $this->mailer->send($this->subject($kinds), implode("\n\n", $sections) . $this->footer(), $now)) {
            foreach ($commits as $commit) $commit();
        }
        $this->dailyReport($results, $day, $now);
        $this->store->setMeta('last_cron', $at);
        $this->store->purge((int)$this->config['keep_days'], $now);
        if ($this->config['heartbeat_url'] !== '') {
            $error = Fetcher::ping($this->config['heartbeat_url'], (int)$this->config['timeout']);
            $this->store->setMeta('heartbeat', $error === null ? "$at ok" : "$at $error");
        }
        return $results;
    }

    /**
     * 画面用: 取得・記録してから、件数を直近 24 時間の記録の合計に置き換える。状態もその間のエラーを含めて決める
     * @return array<string, array>
     */
    public function summarize(?array $keys, ?int $now = null): array
    {
        $now ??= time();
        $from = date('Y-m-d H:i:s', $now - self::SCREEN_HOURS * 3600);
        $results = $this->run($keys, false, $now);
        foreach ($results as $key => &$r) {
            $sum = $this->store->totals($key, $from);
            $r['errors'] = $sum['errors'];
            $r['warnings'] = $sum['warnings'];
            $r['new'] = $this->store->newSince($key, $from);
            if ($r['status'] !== 'down' && $sum['errors'] > 0) $r['status'] = self::worse($r['status'], 'error');
        }
        return $results;
    }

    /** 取る範囲の始まり: 前回の確認でサイトが返した時刻。無ければ 24 時間前。7 日より前には戻らない */
    private function since(string $key, int $now): string
    {
        $last = $this->store->lastUpto($key);
        $floor = date('Y-m-d H:i:s', $now - self::MAX_DAYS * 86400);
        return $last === null ? date('Y-m-d H:i:s', $now - 86400) : max($last, $floor);
    }

    /** 応答が取れたとき。確認の結果と種類ごとの記録を残す */
    private function recordHealthy(array $site, array $res, string $since, string $at): array
    {
        $data = $res['data'];
        $log = is_array($data['log'] ?? null) ? $data['log'] : null;
        $errors = (int)($log['error'] ?? 0);
        $warnings = (int)($log['warning'] ?? 0);
        $certDays = $res['cert_expires'] ?? null ? (int)floor(($res['cert_expires'] - strtotime($at)) / 86400) : null;

        $findings = array_merge($this->findings($data, $at), $this->ownFindings($data, $certDays, $at));
        // ignore に書いた種類を外す。件数からも引き、状態は残ったものから決める
        $ignored = array_values(array_filter($findings, fn($i) => in_array($i['fp'], $site['ignore'], true)));
        $findings = array_values(array_filter($findings, fn($i) => !in_array($i['fp'], $site['ignore'], true)));
        foreach ($ignored as $i) {
            if (empty($i['log'])) continue;
            if ($i['level'] === 'error') $errors = max(0, $errors - $i['count']);
            elseif ($i['level'] === 'warning') $warnings = max(0, $warnings - $i['count']);
        }
        $status = self::statusOf($findings, $errors);   // Washi の status と同じ規則を、ignore を外した残りに当てる

        $new = 0;
        foreach ($findings as &$issue) {
            $issue['is_new'] = $this->store->saveIssue($site['key'], substr($issue['last'], 0, 10), $issue);
            if ($issue['is_new']) $new++;
        }
        unset($issue);
        // 次の since はサイト側の時刻（時計のずれがあっても期間がつながる）
        $upto = is_string($data['checked_at'] ?? null) && ($t = strtotime($data['checked_at'])) !== false ? date('Y-m-d H:i:s', $t) : $at;
        $this->store->addCheck($site['key'], $at, $status, $errors, $warnings, $res['code'], '',
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $upto);
        return ['key' => $site['key'], 'name' => $site['name'], 'status' => $status, 'errors' => $errors, 'warnings' => $warnings,
            'new' => $new, 'ignored' => count($ignored), 'cert_days' => $certDays, 'message' => '', 'since' => $since, 'checked_at' => $at,
            'ms' => $res['ms'], 'data' => $data, 'findings' => $findings];
    }

    private function recordDown(array $site, array $res, string $since, string $at): array
    {
        $this->store->addCheck($site['key'], $at, 'down', 0, 0, $res['code'], $res['error'], null, null);
        return ['key' => $site['key'], 'name' => $site['name'], 'status' => 'down', 'errors' => 0, 'warnings' => 0,
            'new' => 0, 'ignored' => 0, 'cert_days' => null, 'message' => $res['error'], 'since' => $since, 'checked_at' => $at,
            'ms' => $res['ms'], 'data' => null, 'findings' => []];
    }

    /** 残った種類から状態を決める。ログの警告（403 / 404 など）は Washi と同じく状態を変えない */
    private static function statusOf(iterable $findings, int $errors): string
    {
        $status = $errors > 0 ? 'error' : 'ok';
        foreach ($findings as $i) {
            if (!empty($i['log']) && $i['level'] !== 'error') continue;
            $status = self::worse($status, $i['level'] === 'error' ? 'error' : 'warn');
        }
        return $status;
    }

    public static function worse(string $a, string $b): string
    {
        return (self::RANK[$b] ?? 0) > (self::RANK[$a] ?? 0) ? $b : $a;
    }

    /**
     * /_health の中身を「種類ごとの記録」にする。ログの上位一覧のほか、DB・アプリ固有の確認・読めないログ行・メンテナンス中も 1 種類として扱う
     * @return list<array{fp: string, level: string, message: string, count: int, first: string, last: string}>
     */
    private function findings(array $data, string $at): array
    {
        $out = [];
        $isTime = fn($v) => is_string($v) && preg_match('/^\d{4}-\d\d-\d\d /', $v);
        foreach ((array)($data['log']['top'] ?? []) as $g) {
            if (!in_array($g['level'] ?? '', ['error', 'warning'], true) || !$isTime($g['last'] ?? null)) continue;
            $out[] = ['fp' => (string)$g['fp'], 'level' => $g['level'], 'message' => (string)$g['message'], 'count' => (int)$g['count'],
                'first' => (string)$g['first'], 'last' => (string)$g['last'], 'log' => true];
        }
        $one = fn(string $fp, string $level, string $message) => ['fp' => $fp, 'level' => $level, 'message' => $message, 'count' => 1, 'first' => $at, 'last' => $at];
        // 上位 10 件に入らなかったエラー（種類が多いとき）。件数の合計と上位の合計の差
        $listed = array_sum(array_map(fn($g) => ($g['level'] ?? '') === 'error' ? (int)($g['count'] ?? 0) : 0, (array)($data['log']['top'] ?? [])));
        if (($other = (int)($data['log']['error'] ?? 0) - $listed) > 0) {
            $out[] = ['count' => $other, 'log' => true] + $one('error:other', 'error', "上位 10 件以外のエラー（種類が多いため、内容はサイトのログで確認してください）");
        }
        if (($data['log']['writable'] ?? true) === false) $out[] = $one('log:unwritable', 'error', 'ログを書き込めません（フォルダの権限・ディスクの空きを確認してください。エラーが記録されていない可能性があります）');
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

    /** ここ（監視サイト）で確かめるもの（SSL 証明書・時差） */
    private function ownFindings(array $data, ?int $certDays, string $at): array
    {
        $out = [];
        $one = fn(string $fp, string $level, string $message) => ['fp' => $fp, 'level' => $level, 'message' => $message, 'count' => 1, 'first' => $at, 'last' => $at];
        $warnDays = (int)$this->config['cert_warn_days'];
        if ($certDays !== null && $warnDays > 0 && $certDays <= $warnDays) {
            $out[] = $one('cert', 'error', "SSL 証明書の期限まで残り {$certDays} 日（自動更新が止まっていないか確認してください）");
        }
        $local = date('P', (int)strtotime($at));
        if (is_string($data['tz'] ?? null) && $data['tz'] !== $local) {
            $out[] = $one('tz', 'warning', "時差が違います（サイト {$data['tz']}、監視サイト {$local}）。件数の期間がずれるので timezone をそろえてください");
        }
        return $out;
    }

    /**
     * このサイトについて知らせること。応答なしの回数はここで進めるが、「通知した」の記録は返す関数を呼んだとき（送れたとき）だけ残す
     * @return array{0: list<string>, 1: string, 2: ?callable} [知らせる種類（件名用）, 本文。無ければ '', 送れたら呼ぶ関数]
     */
    private function notices(array $site, array $result, string $day, string $at, int $now): array
    {
        $state = $this->store->state($site['key']);
        $lines = [];
        $kinds = [];
        $after = [];    // 送れたら state に入れるもの
        $errors = [];   // 送れたら通知済みにするエラー
        if ($result['status'] === 'down') {
            $state['fail_count']++;
            if ($state['fail_count'] >= (int)$this->config['down_after'] && !$state['down_notified']) {
                $lines[] = "応答なし（{$state['fail_count']} 回続けて）: {$result['message']}";
                $kinds[] = '応答なし';
                $after['down_notified'] = 1;
            }
        } else {
            if ($state['down_notified']) { $lines[] = '復旧しました'; $kinds[] = '復旧'; $after['down_notified'] = 0; }
            $state['fail_count'] = 0;

            // 画面で先に記録したものも拾うよう、日付は記録の残る範囲（7 日）で見る
            $fromDay = date('Y-m-d', $now - self::MAX_DAYS * 86400);
            $notIgnored = fn($i) => !in_array($i['fp'], $site['ignore'], true);
            $errors = array_values(array_filter($this->store->unnotified($site['key'], $fromDay, 'error'), $notIgnored));
            if ($errors) {
                $lines[] = 'エラー（' . count($errors) . ' 種類・計 ' . array_sum(array_column($errors, 'count')) . ' 件）';
                $kinds[] = 'エラー';
                foreach ($errors as $e) $lines[] = '  ' . $this->issueLine($e);
            }

            $limit = $site['warn_limit'];
            $warnings = $this->warningsToday($site['key'], $day);
            if ($limit > 0 && $warnings >= $limit && $state['warn_day'] !== $day) {
                $lines[] = "警告が多くなっています（今日の計 {$warnings} 件、上限 {$limit} 件）";
                $kinds[] = '警告多数';
                $warns = array_filter($this->store->issues($site['key'], $day), fn($i) => $i['level'] === 'warning' && $notIgnored($i));
                foreach (array_slice($warns, 0, 5) as $w) $lines[] = '  ' . $this->issueLine($w);
                $after['warn_day'] = $day;
            }
        }
        $this->store->saveState($state);
        if (!$lines) return [[], '', null];
        $commit = function () use ($site, $after, $errors, $at): void {
            if ($after) $this->store->saveState($after + $this->store->state($site['key']));
            if ($errors) $this->store->markNotified($site['key'], $errors, $at);
        };
        return [$kinds, "■ {$site['name']}（{$site['key']}）\n" . implode("\n", $lines) . "\n" . $this->siteLink($site['key']), $commit];
    }

    /** その日に取れた警告の合計（各回の期間は重ならない） */
    private function warningsToday(string $key, string $day): int
    {
        return $this->store->totals($key, date('Y-m-d H:i:s', strtotime("$day 00:00:00") - 1))['warnings'];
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

    /** 日次の報告（1 日 1 通）。前回の報告からの合計。異常が無くても送る（届かなければ監視自体が止まっている） */
    private function dailyReport(array $results, string $day, int $now): void
    {
        $hour = $this->config['daily_report_hour'];
        if ($hour === null || (int)date('G', $now) < (int)$hour || $this->store->meta('daily_report') === $day) return;

        $at = date('Y-m-d H:i:s', $now);
        $from = $this->store->meta('daily_report_at') ?? date('Y-m-d H:i:s', $now - 86400);
        $bad = 0;
        $lines = [];
        foreach ($results as $r) {
            $site = $this->config['sites'][$r['key']];
            $sum = $this->store->totals($r['key'], $from);
            $over = $site['warn_limit'] > 0 && $sum['warnings'] >= $site['warn_limit'];
            $status = match (true) {
                $r['status'] === 'down'                          => 'down',
                $r['status'] === 'error' || $sum['errors'] > 0   => 'error',
                $r['status'] === 'warn' || $over                 => 'warn',
                default                                          => 'ok',
            };
            if ($status !== 'ok') $bad++;
            $new = $this->store->newSince($r['key'], $from);
            $line = sprintf('%-6s %s（%s）', self::LABELS[$status], $r['name'], $r['key']);
            $line .= $r['status'] === 'down' ? "  {$r['message']}" : "  エラー {$sum['errors']} / 警告 {$sum['warnings']}" . ($over ? '（上限超え）' : '') . ($new ? " / NEW {$new}" : '')
                . ($r['cert_days'] !== null && $r['cert_days'] <= (int)$this->config['cert_warn_days'] ? " / SSL 残り {$r['cert_days']} 日" : '');
            $lines[] = $line;
        }
        $subject = $this->withPrefix(sprintf('日次 %s 全%dサイト %s', $day, count($results), $bad ? "要確認 $bad" : '異常なし'));
        $head = '期間: ' . substr($from, 0, 16) . ' 〜 ' . substr($at, 0, 16);
        if (!$this->mailer->send($subject, $head . "\n\n" . implode("\n", $lines) . $this->footer(), $now)) return;   // 送れなければ次の実行で
        $this->store->setMeta('daily_report', $day);
        $this->store->setMeta('daily_report_at', $at);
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
