<?php
declare(strict_types=1);

namespace Mimamori;

use function h;

/** 画面の HTML（閲覧のみ。フォームと JavaScript は置かない） */
final class View
{
    public static function page(string $title, string $body): string
    {
        return '<!DOCTYPE html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . h($title) . ' | mimamori</title><link rel="stylesheet" href="style.css"></head>'
            . '<body><header><a href="./" class="brand">washi-mimamori</a></header><main>' . $body . '</main></body></html>';
    }

    public static function message(int $status, string $text): string
    {
        return self::page((string)$status, '<p class="notice">' . h($text) . '</p>');
    }

    public static function badge(string $status): string
    {
        return '<span class="badge ' . h($status) . '">' . h(Monitor::LABELS[$status] ?? $status) . '</span>';
    }

    /** 一覧: 開いた時点の結果 + 最後の定期確認 + 最近の通知 */
    public static function index(array $results, ?string $lastCron, array $mails, int $now, array $config = []): string
    {
        $hours = (int)($config['screen_hours'] ?? 24);
        $rows = '';
        foreach ($results as $r) {
            $detail = $r['status'] === 'down'
                ? '<span class="muted">' . h($r['message']) . '</span>'
                : 'エラー <b>' . $r['errors'] . '</b> / 警告 ' . $r['warnings'] . ($r['new'] ? ' <span class="new">NEW ' . $r['new'] . '</span>' : '');
            $rows .= '<tr><td>' . self::badge($r['status']) . '</td><td><a href="?site=' . h(rawurlencode($r['key'])) . '">' . h($r['name']) . '</a>'
                . '<div class="muted">' . h($r['key']) . '</div></td><td>' . $detail . '</td><td class="muted">' . $r['ms'] . 'ms</td></tr>';
        }
        $body = '<h1>サイトの状態 <a class="btn" href="./">今すぐ確認</a></h1>'
            . '<p class="muted">' . h(date('Y-m-d H:i:s', $now)) . ' 時点の直近 ' . $hours . ' 時間（' . h(date('m-d H:i', $now - $hours * 3600)) . ' 以降）</p>'
            . ($rows ? '<table><thead><tr><th>状態</th><th>サイト</th><th>直近 ' . $hours . ' 時間</th><th>応答</th></tr></thead><tbody>' . $rows . '</tbody></table>'
                     : '<p class="notice">config.php の sites にサイトを書いてください。</p>');

        $stale = $lastCron === null || $now - strtotime($lastCron) > 25 * 3600;
        $cron = $lastCron === null ? '<span class="warn-text">まだ一度も動いていません（cron を設定してください）</span>'
            : h($lastCron) . ($stale ? ' <span class="warn-text">1 日以上前です。cron が止まっていないか確認してください</span>' : '');
        $body .= '<h2>定期確認</h2><p>最後に動いた日時: ' . $cron . '</p>' . self::cronHelp($stale);

        if ($config) $body .= self::settings($config);
        $body .= '<h2>最近の通知</h2>';
        if (!$mails) return self::page('サイトの状態', $body . '<p class="muted">まだありません。</p>');
        $body .= '<table><tbody>';
        foreach ($mails as $m) {
            $body .= '<tr><td class="muted nowrap">' . h($m['sent_at']) . '</td><td><details><summary>' . h($m['subject'])
                . ($m['ok'] ? '' : ' <span class="warn-text">送信できませんでした</span>') . '</summary><pre>' . h($m['body']) . '</pre></details></td></tr>';
        }
        return self::page('サイトの状態', $body . '</tbody></table>');
    }

    /** 今の設定を文章で見せる。トークンとパスワードのハッシュは出さない */
    private static function settings(array $c): string
    {
        $to = $c['mail_to'] ? implode('、', array_map('h', $c['mail_to'])) : '<span class="warn-text">（宛先なし: mail_to を設定してください）</span>';
        $send = $to . ' に送る' . ($c['mail_from'] !== '' ? '（差出人 ' . h($c['mail_from_name']) . ' &lt;' . h($c['mail_from']) . '&gt;）'
                : '<br><span class="warn-text">差出人がありません（mail_from を設定しないと送れません）</span>')
            . ($c['mail_driver'] === 'log' ? '<br><span class="warn-text">今は送らずに storage/mail.log に書くだけ（mail_driver = log。確認用）</span>' : '');
        $limit = fn(int $n) => $n > 0 ? "その日の定期確認で取れた警告が計 <b>{$n} 件以上</b>でメール（1 日 1 通）" : '警告ではメールしない（記録だけ）';
        $daily = $c['daily_report_hour'] === null ? '送らない' : '毎日 <b>' . (int)$c['daily_report_hour'] . ' 時</b>以降の最初の定期確認で、前回の報告からの全サイトのまとめを送る（異常なしでも）';

        $rows = [
            ['メール', $send],
            ['取る範囲', '前回の定期確認より後（取りこぼし・重なりなし。初回は 24 時間分、最大 7 日分）'],
            ['エラー', 'あればメール（同じ種類は 1 日 1 通）'],
            ['警告', $limit((int)$c['warn_limit']) . '。それ未満は記録だけ'],
            ['応答なし', '<b>' . (int)$c['down_after'] . ' 回</b>続いたらメール。復旧したら 1 通'],
            ['日次の報告', $daily],
            ['画面の件数', '直近 <b>' . (int)$c['screen_hours'] . ' 時間</b>（screen_hours）'],
            ['取得の待ち時間', (int)$c['timeout'] . ' 秒（1 サイトあたり）'],
            ['記録を残す期間', (int)$c['keep_days'] . ' 日'],
            ['画面を開ける IP', $c['allow_ips'] ? implode('、', array_map('h', $c['allow_ips'])) : '<span class="warn-text">制限なし</span>'],
            ['ログイン', 'ユーザー名 ' . h($c['user']) . ($c['password_hash'] !== '' ? '' : ' <span class="warn-text">（パスワード未設定）</span>')],
        ];
        $html = '<h2>設定</h2><table><tbody>';
        foreach ($rows as [$k, $v]) $html .= '<tr><th class="nowrap">' . h($k) . '</th><td>' . $v . '</td></tr>';
        $html .= '</tbody></table>';

        // サイトごとに既定と違うもの
        $special = '';
        foreach ($c['sites'] as $site) {
            $notes = [];
            if (!$site['notify']) $notes[] = 'メールしない（画面と記録だけ）';
            elseif ($site['warn_limit'] !== (int)$c['warn_limit']) $notes[] = $limit($site['warn_limit']);
            if ($notes) $special .= '<tr><th class="nowrap">' . h($site['name']) . '</th><td>' . implode('、', $notes) . '</td></tr>';
        }
        if ($special) $html .= '<p class="muted">サイトごとの設定</p><table><tbody>' . $special . '</tbody></table>';

        return $html . '<p class="muted">変えるときは ' . h(dirname(__DIR__)) . '/config.php を書き換えて保存（次の表示・次の定期確認から効く）</p>';
    }

    /**
     * cron の登録方法。コマンドはこのサーバーでの実際のパス。動いていない・止まっているときは開いて見せる。
     * 標準出力（毎回の要約）は捨て、エラー（標準エラー）だけ残す: さくらの「実行結果をメールで通知」で毎時メールが来ないように
     */
    private static function cronHelp(bool $open): string
    {
        $script = realpath(dirname(__DIR__) . '/bin/check.php') ?: dirname(__DIR__) . '/bin/check.php';
        $php = 'php';
        foreach (['/usr/local/bin/php', '/usr/bin/php'] as $candidate) {
            if (@is_executable($candidate)) { $php = $candidate; break; }
        }
        $command = "$php $script > /dev/null";
        return '<details class="help"' . ($open ? ' open' : '') . '><summary>cron の登録方法</summary>'
            . '<p>次のコマンドを定期的に実行するように登録します（このサーバーでのパスです）。'
            . '毎回「前回の定期確認より後」を取るので、1 日 1 回でも 1 時間ごとでも取りこぼしはありません。</p>'
            . '<pre>' . h($command) . '</pre>'
            . '<ul><li><b>1 時間ごと</b>: エラーに早く気づける。<code>down_after</code> は 2 のままでよい</li>'
            . '<li><b>1 日 1 回</b>（例: 毎日 10 時）: メールはその時刻にまとめて届く。<code>down_after</code> は 1 に、'
            . '<code>daily_report_hour</code> は実行する時刻以下にする（例: 8 → 10 時の実行で日次の報告も届く）</li></ul>'
            . '<h3>さくらのレンタルサーバー</h3><ol>'
            . '<li>コントロールパネル → 「スクリプト設定」 → 「CRON 設定」 → 「新規追加」</li>'
            . '<li>「実行コマンド」に上のコマンドを貼る（PHP のバージョンを指定するなら <code>/usr/local/php/8.3/bin/php</code> のように）</li>'
            . '<li>実行日時: 1 時間ごとなら分 <code>0</code>、時・日・月・曜日は <code>*</code>。1 日 1 回なら分 <code>0</code>・時 <code>10</code>、日・月・曜日は <code>*</code></li>'
            . '<li>保存して実行時刻を過ぎたら、この画面の「最後に動いた日時」が更新されていれば完了</li></ol>'
            . '<h3>crontab が使えるサーバー（Linux・WSL など）</h3>'
            . '<p><code>crontab -e</code> に次の 1 行を足します。</p>'
            . '<pre>' . h("0 * * * * $command") . '    ← 1 時間ごと' . "\n" . h("0 10 * * * $command") . '   ← 毎日 10 時</pre>'
            . '<h3>うまく動かないとき</h3><ul>'
            . '<li>まずサーバーに SSH で入り、上のコマンドから <code>&gt; /dev/null</code> を外して手で実行する（サイトごとの結果が表示される）</li>'
            . '<li>「前回の確認がまだ動いています」と出るなら、前の実行が終わっていない（<code>timeout</code> の設定を確認）</li>'
            . '<li>コマンドの <code>&gt; /dev/null</code> は毎回の結果を捨てるため。エラーだけは cron の実行結果（メール通知を有効にしていればメール）に残る</li>'
            . '</ul></details>';
    }

    /** サイトの詳細: 直近 N 時間（開いた時点で取得）+ 直近 7 日の記録（cron の分）+ 確認の履歴 */
    public static function site(array $site, array $r, array $recent, array $checks, int $hours = 24): string
    {
        $body = '<p><a href="./">← 一覧</a></p><h1>' . h($site['name']) . ' ' . self::badge($r['status'])
            . ' <a class="btn" href="?site=' . h(rawurlencode($site['key'])) . '">今すぐ確認</a></h1>'
            . '<p class="muted">' . h($site['url']) . '/_health ・ ' . h($r['checked_at']) . ' ・ ' . $r['ms'] . 'ms</p>';
        if ($r['status'] === 'down') {
            $body .= '<p class="notice">' . h($r['message']) . '</p>';
        } else {
            $d = $r['data'];
            $body .= '<p>エラー <b>' . $r['errors'] . '</b> / 警告 ' . $r['warnings'] . ' / DB ' . h($d['db']['status'] ?? '-')
                . ' / PHP ' . h($d['php'] ?? '-') . (!empty($d['maintenance']) ? ' / <span class="warn-text">メンテナンス中</span>' : '') . '</p>';
        }

        $body .= '<h2>直近 ' . $hours . ' 時間（' . h(substr($r['since'], 5, 11)) . ' 以降）</h2>'
            . '<p class="muted">開いた時点で取ったもの。まだ記録・通知していない分は次の定期確認で行います。</p>' . self::issueTable($r['findings'], false);
        $body .= '<h2>直近 7 日の記録</h2><p class="muted">定期確認で記録した分（最後に起きた日ごと）。</p>' . self::issueTable($recent, true);

        $body .= '<h2>確認の履歴</h2><table><thead><tr><th>日時</th><th></th><th>状態</th><th>エラー</th><th>警告</th><th></th></tr></thead><tbody>';
        foreach ($checks as $c) {
            $body .= '<tr><td class="nowrap">' . h($c['checked_at']) . '</td><td class="muted nowrap">' . (($c['source'] ?? 'cron') === 'cron' ? '定期' : '画面') . '</td><td>'
                . self::badge($c['status']) . '</td><td>' . (int)$c['errors'] . '</td><td>' . (int)$c['warnings'] . '</td><td class="muted">' . h($c['message']) . '</td></tr>';
        }
        return self::page($site['name'], $body . '</tbody></table>');
    }

    private static function issueTable(array $issues, bool $withDay): string
    {
        if (!$issues) return '<p class="muted">ありません。</p>';
        $html = '<table><thead><tr>' . ($withDay ? '<th>日付</th>' : '') . '<th>種類</th><th>内容</th><th>件数</th><th>最初</th><th>最後</th><th>通知</th></tr></thead><tbody>';
        foreach ($issues as $i) {
            $html .= '<tr>' . ($withDay ? '<td class="nowrap">' . h($i['day']) . '</td>' : '')
                . '<td>' . ($i['level'] === 'error' ? '<span class="badge error">エラー</span>' : '<span class="badge warn">警告</span>') . '</td>'
                . '<td>' . (!empty($i['is_new']) ? '<span class="new">NEW</span> ' : '') . h($i['message']) . '</td>'
                . '<td>' . (int)$i['count'] . '</td><td class="nowrap">' . h(substr($i['first'], 5, 11)) . '</td><td class="nowrap">' . h(substr($i['last'], 5, 11)) . '</td>'
                . '<td class="muted nowrap">' . (!empty($i['notified_at']) ? h(substr($i['notified_at'], 5, 11)) : '') . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }
}
