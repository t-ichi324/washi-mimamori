<?php
declare(strict_types=1);

namespace Mimamori;

use function h;

/**
 * 画面の HTML。JavaScript は使わない（CSP で止めている）。フォームは「ログインと IP」と最初の設定だけ。
 *
 * ページ: サイト一覧（index）/ サイトの詳細（site）/ ログ（logFiles・logLines）/ 通知の履歴（mails）/ 設定（settings。config.php の内容を見せるだけ）/
 *         ログインと IP（access）/ 最初の設定（setup）
 * 言葉: 状態は 正常・注意・エラー・応答なし（Monitor::LABELS）。ログの「警告」は件数の名前で、状態の「注意」とは分ける。
 *       fp は「識別コード」、config の ignore は「通知しない種類」と呼ぶ
 */
final class View
{
    private const NAV = ['' => 'サイト一覧', 'mails' => '通知の履歴', 'settings' => '設定', 'access' => 'ログインと IP'];

    // ── 枠 ──────────────────────────────────────────────

    /** @param string|null $active 今のページ（NAV のキー）。null ならナビを出さない（ログイン前の画面） */
    public static function page(string $title, string $body, ?string $active = ''): string
    {
        $nav = '';
        if ($active !== null) {
            foreach (self::NAV as $key => $label) {
                $nav .= '<a href="' . ($key === '' ? './' : '?page=' . $key) . '"' . ($key === $active ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
            }
            $nav = '<nav>' . $nav . '</nav>';
        }
        return '<!DOCTYPE html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . h($title) . ' | mimamori</title><link rel="stylesheet" href="style.css?v=' . (int)@filemtime(dirname(__DIR__) . '/public/style.css') . '"></head>'
            . '<body><header class="top"><div class="top-in"><a href="./" class="brand"><span class="logo" aria-hidden="true"></span>mimamori</a>' . $nav . '</div></header>'
            . '<main>' . str_replace(['<table', '</table>'], ['<div class="table-wrap"><table', '</table></div>'], $body) . '</main></body></html>';   // 狭い画面では表だけ横に動かす
    }

    /** エラーなどの 1 文だけの画面 */
    public static function message(int $status, string $text): string
    {
        $title = [401 => 'ログインが必要です', 403 => '開けません', 404 => '見つかりません'][$status] ?? 'うまく動いていません';
        return self::page($title, '<div class="card narrow center"><p class="code">' . $status . '</p><h1>' . h($title) . '</h1><p>' . h($text) . '</p>'
            . ($status === 404 ? '<p><a class="button" href="./">サイト一覧へ</a></p>' : '') . '</div>', null);
    }

    // ── 小さな部品 ──────────────────────────────────────

    public static function badge(string $status): string
    {
        return '<span class="pill ' . h($status) . '">' . h(Monitor::LABELS[$status] ?? $status) . '</span>';
    }

    /** 「3 時間前」など */
    public static function ago(int $seconds): string
    {
        return match (true) {
            $seconds < 60    => 'たった今',
            $seconds < 3600  => intdiv($seconds, 60) . ' 分前',
            $seconds < 86400 => intdiv($seconds, 3600) . ' 時間前',
            default          => intdiv($seconds, 86400) . ' 日前',
        };
    }

    /** 日時を短く（12/11 09:30）。秒と年は出さない */
    private static function when(string $datetime): string
    {
        $t = strtotime($datetime);
        return $t === false ? h($datetime) : date('n/j H:i', $t);
    }

    /** サイトそのものを別タブで開くリンク */
    private static function outLink(string $url, string $label = 'サイトを開く'): string
    {
        return $url !== '' ? '<a class="out" href="' . h($url . '/') . '" target="_blank" rel="noopener noreferrer">' . h($label) . ' ↗</a>' : '';
    }

    /** 直近 7 日を 1 日 1 マスで（左が 6 日前、右が今日）。色はその日の定期確認でいちばん悪かった状態。マスに載せると件数 */
    private static function week(array $days, int $now): string
    {
        $svg = '<svg class="week" width="103" height="16" viewBox="0 0 103 16" role="img" aria-label="直近 7 日の状態">';
        for ($i = 6; $i >= 0; $i--) {
            $day = date('Y-m-d', $now - $i * 86400);
            $d = $days[$day] ?? null;
            [$class, $text] = match (true) {
                $d === null                        => ['none', '記録なし'],
                $d['down'] > 0                     => ['down', "応答なし {$d['down']} 回・"],
                $d['bad'] > 0 || $d['errors'] > 0  => ['error', ''],
                $d['warn'] > 0                     => ['warn', ''],
                default                            => ['ok', ''],
            };
            if ($d !== null) $text .= "エラー {$d['errors']} 件・警告 {$d['warnings']} 件（定期確認 {$d['checks']} 回）";
            $svg .= '<rect class="' . $class . '" x="' . ((6 - $i) * 15) . '" y="1" width="13" height="14" rx="3"><title>' . h(date('n/j', strtotime($day)) . '  ' . $text) . '</title></rect>';
        }
        return $svg . '</svg>';
    }

    /** 名前と値の 2 列（設定・詳細の事実） */
    private static function facts(array $rows): string
    {
        $html = '<dl class="facts">';
        foreach ($rows as [$k, $v]) $html .= '<dt>' . h($k) . '</dt><dd>' . $v . '</dd>';
        return $html . '</dl>';
    }

    private static function cronStale(?string $lastCron, int $now): bool
    {
        return $lastCron === null || $now - (int)strtotime($lastCron) > 25 * 3600;
    }

    // ── サイト一覧 ──────────────────────────────────────

    /**
     * 開いた時点の各サイト（重い順）+ 全体のまとめ + 定期確認の様子 + 最近の通知
     * @param array $daily Store::daily() の結果
     */
    public static function index(array $results, ?string $lastCron, array $mails, int $now, array $config = [], array $daily = [], ?string $heartbeat = null): string
    {
        $hours = Monitor::SCREEN_HOURS;
        $sites = $config['sites'] ?? [];
        $warnDays = (int)($config['cert_warn_days'] ?? 14);
        // 応答なし → エラー → 注意 → 正常（同じなら config の順）
        uasort($results, fn($a, $b) => (Monitor::RANK[$b['status']] ?? 0) <=> (Monitor::RANK[$a['status']] ?? 0));

        $count = array_count_values(array_column($results, 'status'));
        $bad = count($results) - ($count['ok'] ?? 0);
        $parts = [];
        foreach (['down', 'error', 'warn', 'ok'] as $s) if (!empty($count[$s])) $parts[] = Monitor::LABELS[$s] . ' ' . $count[$s];

        $body = '<div class="head"><div><h1>サイトの状態</h1><p class="sub">' . date('n/j H:i', $now) . ' 時点 ・ 直近 ' . $hours . ' 時間のログ</p></div>'
            . '<a class="button" href="./">もう一度確認</a></div>';

        if (!$results) {
            return self::page('サイト一覧', $body . '<div class="card empty"><h2>見守るサイトがまだありません</h2>'
                . '<p>config.php の <code>sites</code> にサイトを書くと、ここに並びます。</p></div>');
        }

        $body .= '<section class="summary ' . ($bad ? (($count['down'] ?? 0) + ($count['error'] ?? 0) ? 'is-bad' : 'is-warn') : 'is-ok') . '">'
            . '<p class="summary-main">' . ($bad ? h("{$bad} サイトで確認が必要です") : 'すべて正常です') . '</p>'
            . '<p class="summary-sub">' . h(implode(' ・ ', $parts)) . '</p></section>';

        // 定期確認が止まっていると通知も来ないので、ここで目立たせる
        if (self::cronStale($lastCron, $now)) {
            $body .= '<p class="alert warn">' . ($lastCron === null ? '定期確認がまだ一度も動いていません。通知を受け取るには cron の登録が必要です。'
                : '定期確認が ' . self::ago($now - (int)strtotime($lastCron)) . 'から動いていません。止まっている間は通知が届きません。')
                . ' <a href="?page=settings#cron">登録のしかた</a></p>';
        }
        if ($heartbeat !== null && !str_ends_with($heartbeat, ' ok')) {
            $body .= '<p class="alert warn">外部の死活監視に知らせられませんでした（' . h($heartbeat) . '）。heartbeat_url を確認してください。</p>';
        }

        $body .= '<ul class="sites">';
        foreach ($results as $r) {
            $url = $sites[$r['key']]['url'] ?? '';
            if ($r['status'] === 'down') {
                $stats = '<p class="site-msg">' . h($r['message']) . '</p>';
            } else {
                $chips = '';
                if ($r['new']) $chips .= '<span class="chip new">初めて ' . $r['new'] . '</span>';
                if (($r['cert_days'] ?? null) !== null && $r['cert_days'] <= $warnDays) $chips .= '<span class="chip error">SSL 残り ' . (int)$r['cert_days'] . ' 日</span>';
                if (!empty($r['ignored'])) $chips .= '<span class="chip muted">通知しない種類 ' . $r['ignored'] . '</span>';
                $stats = '<p class="site-stats"><span class="num' . ($r['errors'] ? ' is-error' : '') . '">エラー <b>' . $r['errors'] . '</b> 件</span>'
                    . '<span class="num">警告 <b>' . $r['warnings'] . '</b> 件</span>' . $chips . '</p>';
            }
            $body .= '<li class="site s-' . h($r['status']) . '">'
                . '<div class="site-id"><a class="site-name" href="?site=' . h(rawurlencode($r['key'])) . '">' . h($r['name']) . '</a>'
                . '<span class="site-key">' . h($r['key']) . '</span></div>'
                . '<div class="site-state">' . self::badge($r['status']) . $stats . '</div>'
                . '<div class="site-week">' . self::week($daily[$r['key']] ?? [], $now) . '<span>7 日間</span></div>'
                . '<div class="site-meta"><span class="' . ($r['ms'] >= 3000 ? 'is-slow' : '') . '">' . number_format($r['ms']) . ' ms</span>' . self::outLink($url) . '</div>'
                . '</li>';
        }
        $body .= '</ul><p class="note">件数は直近 ' . $hours . ' 時間の記録の合計です（開くたびに、前回の確認の続きを各サイトから取っています）。7 日間のマスは定期確認の結果で、マウスを載せると件数が出ます。</p>';

        // 定期確認と最近の通知
        $body .= '<div class="cols"><section class="card"><h2>定期確認</h2>'
            . ($lastCron === null ? '<p class="muted">まだ動いていません。</p>'
                : '<p class="big">' . self::ago($now - (int)strtotime($lastCron)) . '</p><p class="muted">' . self::when($lastCron) . ' に全サイトを確認しました</p>')
            . '<p><a href="?page=settings#cron">設定と登録のしかた</a></p></section>'
            . '<section class="card"><h2>最近の通知</h2>' . self::mailList(array_slice($mails, 0, 5), false)
            . ($mails ? '<p><a href="?page=mails">すべて見る</a></p>' : '') . '</section></div>';

        return self::page('サイト一覧', $body);
    }

    // ── サイトの詳細 ────────────────────────────────────

    /** 今の状態（開いた時点で取得）+ 直近 7 日の記録 + 確認の履歴 */
    public static function site(array $site, array $r, array $recent, array $checks): string
    {
        $hours = Monitor::SCREEN_HOURS;
        $body = '<p class="back"><a href="./">← サイト一覧</a></p>'
            . '<div class="head"><div><h1>' . h($site['name']) . ' ' . self::badge($r['status']) . '</h1>'
            . '<p class="sub">' . h($site['key']) . ' ・ ' . date('n/j H:i', (int)strtotime($r['checked_at'])) . ' 時点</p></div>'
            . '<div class="actions">' . self::outLink($site['url']) . '<a href="?page=logs&amp;site=' . h(rawurlencode($site['key'])) . '">ログを見る</a>'
            . '<a class="button" href="?site=' . h(rawurlencode($site['key'])) . '">もう一度確認</a></div></div>';

        if ($r['status'] === 'down') {
            $body .= '<p class="alert error"><b>応答がありません。</b>' . h($r['message']) . '</p>';
            $facts = [['状態確認の URL', '<code>' . h($site['url']) . '/_health</code>']];
        } else {
            $d = $r['data'];
            $db = ['ok' => '接続できます', 'error' => '<span class="is-error">接続できません</span>', 'none' => '使っていません'][$d['db']['status'] ?? ''] ?? '-';
            $facts = [
                ['ログ（直近 ' . $hours . ' 時間）', '<b class="' . ($r['errors'] ? 'is-error' : '') . '">エラー ' . $r['errors'] . ' 件</b> ・ 警告 ' . $r['warnings'] . ' 件'
                    . (!empty($r['ignored']) ? ' <span class="muted">（通知しない種類 ' . $r['ignored'] . ' を除く）</span>' : '')],
                ['データベース', $db],
                ['SSL 証明書', $r['cert_days'] !== null ? 'あと ' . (int)$r['cert_days'] . ' 日' : '<span class="muted">-（http のため確認なし）</span>'],
                ['メンテナンス', !empty($d['maintenance']) ? '<span class="is-warn">メンテナンス中</span>' : 'していません'],
                ['PHP', h($d['php'] ?? '-')],
                ['応答時間', number_format($r['ms']) . ' ms'],
                ['状態確認の URL', '<code>' . h($site['url']) . '/_health</code>'],
            ];
        }
        $body .= '<section class="card">' . self::facts($facts) . '</section>';

        $body .= '<section><h2>直近 7 日の記録</h2><p class="muted">日付は最後に起きた日です。メールは定期確認のときに送ります。</p>'
            . self::issueTable($recent, true, $site['ignore']) . '</section>';

        $key = var_export($site['key'], true);
        $body .= '<details class="card help"><summary>知らせなくてよい種類があるとき</summary>'
            . '<p>直せない外部のエラーや、数えなくてよい警告は「通知しない種類」にできます。表の内容の下にある識別コードを、'
            . 'config.php のこのサイトに次のように書いてください。一覧・件数・通知のどれからも外れます。</p>'
            . '<pre>' . h("'sites' => [\n    $key => [\n        …\n        'ignore' => ['識別コード', '識別コード'],\n    ],\n],") . '</pre></details>';

        $body .= '<section><h2>確認の履歴</h2>';
        if (!$checks) {
            $body .= '<p class="muted">まだありません。</p>';
        } else {
            $body .= '<table><thead><tr><th>日時</th><th>状態</th><th class="r">エラー</th><th class="r">警告</th><th>メモ</th></tr></thead><tbody>';
            foreach ($checks as $c) {
                $body .= '<tr><td class="nowrap">' . self::when($c['checked_at']) . '</td><td>' . self::badge($c['status']) . '</td>'
                    . '<td class="r">' . (int)$c['errors'] . '</td><td class="r">' . (int)$c['warnings'] . '</td><td class="muted">' . h($c['message']) . '</td></tr>';
            }
            $body .= '</tbody></table>';
        }
        return self::page($site['name'], $body . '</section>');
    }

    // ── ログ（サイトの /_health/logs をその場で取って見せる。保存しない） ──

    private static function logsUrl(array $site, array $more = []): string
    {
        return '?' . h(http_build_query(['page' => 'logs', 'site' => $site['key']] + $more, '', '&', PHP_QUERY_RFC3986));
    }

    /** @param array $r Fetcher::logs の結果（一覧） */
    public static function logFiles(array $site, array $r): string
    {
        $body = '<p class="back"><a href="?site=' . h(rawurlencode($site['key'])) . '">← ' . h($site['name']) . '</a></p>'
            . '<div class="head"><div><h1>ログ</h1><p class="sub">' . h($site['name']) . ' のログ置き場にあるファイル</p></div></div>';
        if (!$r['ok']) return self::page('ログ', $body . '<p class="alert error">' . h($r['error']) . '</p>');
        $files = $r['files'];
        usort($files, fn($a, $b) => [$b['mtime'] ?? '', $b['name'] ?? ''] <=> [$a['mtime'] ?? '', $a['name'] ?? '']);
        if (!$files) return self::page('ログ', $body . '<p class="empty-line">ファイルがありません</p>');
        $body .= '<table><thead><tr><th>ファイル</th><th class="r">大きさ</th><th>更新</th></tr></thead><tbody>';
        foreach ($files as $f) {
            $body .= '<tr><td><a href="' . self::logsUrl($site, ['file' => (string)$f['name']]) . '">' . h($f['name']) . '</a></td>'
                . '<td class="r nowrap">' . h(self::bytes((int)$f['size'])) . '</td><td class="nowrap">' . h($f['mtime']) . '</td></tr>';
        }
        return self::page('ログ', $body . '</tbody></table>');
    }

    /** @param array $r Fetcher::tail の結果。新しい行を上に。$q があれば含む行だけ（大文字小文字は区別しない） */
    public static function logLines(array $site, string $file, array $r, string $q): string
    {
        $body = '<p class="back"><a href="' . self::logsUrl($site) . '">← ' . h($site['name']) . ' のログ</a></p>'
            . '<div class="head"><div><h1>' . h($file) . '</h1><p class="sub">' . h($site['name']) . ' ・ 新しい行が上</p></div>'
            . '<div class="actions"><a class="button" href="' . self::logsUrl($site, ['file' => $file]) . '">最新を読み直す</a></div></div>';
        if (!$r['ok']) return self::page($file, $body . '<p class="alert error">' . h($r['error']) . '</p>');

        $body .= '<form class="search" method="get"><input type="hidden" name="page" value="logs"><input type="hidden" name="site" value="' . h($site['key']) . '">'
            . '<input type="hidden" name="file" value="' . h($file) . '">'
            . '<input type="search" name="q" value="' . h($q) . '" placeholder="この範囲から探す"><button>絞り込む</button></form>';

        $lines = array_reverse($r['lines']);
        if ($q !== '') $lines = array_values(array_filter($lines, fn($l) => mb_stripos($l, $q) !== false));
        $total = count($r['lines']);
        $body .= '<p class="muted">' . h(self::bytes($r['size'])) . ' のうち ' . ($r['from'] > 0 ? h(self::bytes($r['size'] - $r['from'])) . ' より後ろの範囲 ・ ' : '') . $total . ' 行'
            . ($q !== '' ? ' ・ 「' . h($q) . '」を含む ' . count($lines) . ' 行' : '') . '</p>';
        $body .= $lines ? '<pre class="log">' . h(implode("\n", $lines)) . '</pre>' : '<p class="empty-line">ありません</p>';
        if ($r['from'] > 0) {
            $body .= '<p><a class="button" href="' . self::logsUrl($site, ['file' => $file, 'before' => $r['from']] + ($q !== '' ? ['q' => $q] : [])) . '">さらに古い行</a></p>';
        }
        return self::page($file, $body);
    }

    private static function bytes(int $n): string
    {
        return $n >= 1048576 ? number_format($n / 1048576, 1) . ' MB' : ($n >= 1024 ? number_format($n / 1024, 1) . ' KB' : $n . ' B');
    }

    private static function issueTable(array $issues, bool $withDay, array $ignore = []): string
    {
        if (!$issues) return '<p class="empty-line">ありません</p>';
        $html = '<table><thead><tr>' . ($withDay ? '<th>日付</th>' : '') . '<th>種類</th><th>内容</th><th class="r">件数</th><th>起きた時間</th>'
            . ($withDay ? '<th>通知</th>' : '') . '</tr></thead><tbody>';
        foreach ($issues as $i) {
            $ignored = in_array($i['fp'], $ignore, true);
            $period = self::when($i['first']) . ($i['first'] !== $i['last'] ? ' 〜 ' . date('H:i', (int)strtotime($i['last'])) : '');
            $html .= '<tr' . ($ignored ? ' class="ignored"' : '') . '>'
                . ($withDay ? '<td class="nowrap">' . h(date('n/j', (int)strtotime($i['day']))) . '</td>' : '')
                . '<td>' . ($i['level'] === 'error' ? '<span class="tag error">エラー</span>' : '<span class="tag warn">警告</span>') . '</td>'
                . '<td><span class="msg">' . (!empty($i['is_new']) ? '<span class="chip new">初めて</span> ' : '') . h($i['message']) . '</span>'
                . '<span class="fp">識別コード <code>' . h($i['fp']) . '</code>' . ($ignored ? ' ・ 通知しない種類' : '') . '</span></td>'
                . '<td class="r">' . (int)$i['count'] . '</td><td class="nowrap">' . $period . '</td>'
                . ($withDay ? '<td class="nowrap">' . (!empty($i['notified_at']) ? '送信 ' . self::when($i['notified_at']) : '<span class="muted">-</span>') . '</td>' : '')
                . '</tr>';
        }
        return $html . '</tbody></table>';
    }

    // ── 通知の履歴 ──────────────────────────────────────

    public static function mails(array $mails, int $keepDays): string
    {
        $body = '<div class="head"><div><h1>通知の履歴</h1><p class="sub">送ったメールの控え（新しい順・' . $keepDays . ' 日分まで）</p></div></div>'
            . '<section class="card">' . self::mailList($mails, true) . '</section>';
        return self::page('通知の履歴', $body, 'mails');
    }

    private static function mailList(array $mails, bool $withBody): string
    {
        if (!$mails) return '<p class="empty-line">まだありません</p>';
        $html = '<ul class="mails">';
        foreach ($mails as $m) {
            $line = '<span class="mail-at">' . self::when($m['sent_at']) . '</span><span class="mail-subject">' . h($m['subject']) . '</span>'
                . ($m['ok'] ? '' : '<span class="chip error">送れませんでした</span>');
            $html .= '<li>' . ($withBody ? '<details><summary>' . $line . '</summary><pre>' . h($m['body']) . '</pre></details>' : $line) . '</li>';
        }
        return $html . '</ul>';
    }

    // ── 設定（見るだけ） ────────────────────────────────

    /** config.php の内容を文章で見せる。トークンは出さない */
    public static function settings(array $c, array $access, ?string $lastCron, ?string $heartbeat, int $now): string
    {
        $file = dirname(__DIR__) . '/config.php';
        $body = '<div class="head"><div><h1>設定</h1><p class="sub">今の設定の確認です。変えるときは <code>' . h($file) . '</code> を書き換えて保存します（次の表示から反映）。</p></div></div>';

        // 見守るサイト
        $rows = '';
        foreach ($c['sites'] as $s) {
            $notes = [];
            if (!$s['notify']) $notes[] = 'メールしない';
            if ($s['warn_limit'] !== (int)$c['warn_limit']) $notes[] = $s['warn_limit'] > 0 ? "警告 {$s['warn_limit']} 件でメール" : '警告ではメールしない';
            if ($s['ignore']) $notes[] = '通知しない種類 ' . count($s['ignore']);
            $rows .= '<tr><td><a href="?site=' . h(rawurlencode($s['key'])) . '">' . h($s['name']) . '</a><span class="fp">' . h($s['key']) . '</span></td>'
                . '<td><code>' . h($s['url']) . '</code></td><td>' . ($notes ? h(implode('、', $notes)) : '<span class="muted">標準</span>') . '</td></tr>';
        }
        $body .= '<section><h2>見守るサイト（' . count($c['sites']) . '）</h2>'
            . ($rows ? '<table><thead><tr><th>名前</th><th>URL</th><th>このサイトだけの設定</th></tr></thead><tbody>' . $rows . '</tbody></table>'
                     : '<p class="empty-line">まだありません（config.php の sites に書きます）</p>') . '</section>';

        // 通知
        $to = $c['mail_to'] ? h(implode('、', $c['mail_to'])) : '<span class="is-error">未設定（mail_to）</span>';
        $from = $c['mail_from'] !== '' ? h($c['mail_from_name']) . ' &lt;' . h($c['mail_from']) . '&gt;' : '<span class="is-error">未設定（mail_from）。このままでは送れません</span>';
        $how = $c['mail_driver'] === 'log' ? '<span class="is-warn">送らずに storage/mail.log に書くだけ（確認用。mail_driver を mail にすると送ります）</span>' : 'メールで送る';
        $body .= '<section class="card"><h2>通知の送り先</h2>' . self::facts([
            ['宛先', $to], ['差出人', $from], ['送り方', $how],
            ['件名の頭', $c['mail_subject_prefix'] !== '' ? '<code>' . h($c['mail_subject_prefix']) . '</code>' : '<span class="muted">なし</span>'],
        ]) . '</section>';

        $limit = (int)$c['warn_limit'];
        $daily = $c['daily_report_hour'] === null ? '送らない' : '毎日 ' . (int)$c['daily_report_hour'] . ' 時以降の最初の定期確認で、全サイトのまとめを 1 通（異常が無くても送ります。届かなければ監視が止まっています）';
        $body .= '<section class="card"><h2>いつ知らせるか</h2>' . self::facts([
            ['エラー', '見つけたらメール。同じ種類は 1 日 1 通まで'],
            ['警告', $limit > 0 ? "1 日の合計が {$limit} 件以上になったらメール（1 日 1 通）。それまでは記録だけ" : 'メールしない（記録だけ）'],
            ['応答なし', (int)$c['down_after'] . ' 回続いたらメール。戻ったら「復旧」を 1 通'],
            ['SSL 証明書', (int)$c['cert_warn_days'] > 0 ? '残り ' . (int)$c['cert_warn_days'] . ' 日以下でエラーとして知らせる（https のサイト）' : '確認しない'],
            ['毎日のまとめ', h($daily)],
        ]) . '<p class="muted">メールを送れなかったときは、次の定期確認でもう一度送ります。</p></section>';

        // 定期確認
        $stale = self::cronStale($lastCron, $now);
        $state = $lastCron === null ? '<span class="is-warn">まだ一度も動いていません</span>'
            : self::when($lastCron) . '（' . self::ago($now - (int)strtotime($lastCron)) . '）' . ($stale ? ' <span class="is-warn">止まっている可能性があります</span>' : '');
        $hb = $c['heartbeat_url'] === '' ? '<span class="muted">使っていません。healthchecks.io などの URL を heartbeat_url に書くと、この監視自体が止まったときに外から知らせてもらえます</span>'
            : ($heartbeat === null ? '設定済み（まだ知らせていません）' : (str_ends_with($heartbeat, ' ok') ? '設定済み・最後に知らせた ' . self::when(substr($heartbeat, 0, 19))
                : '<span class="is-error">知らせられませんでした（' . h($heartbeat) . '）</span>'));
        $body .= '<section class="card" id="cron"><h2>定期確認（cron）</h2>' . self::facts([
            ['最後に動いた', $state],
            ['取る範囲', '前回の確認（画面を開いたときを含む）から今まで（重なりも取りこぼしもありません）'],
            ['外部の死活監視', $hb],
        ]) . self::cronHelp($stale) . '</section>';

        // その他
        $body .= '<section class="card"><h2>そのほか</h2>' . self::facts([
            ['1 サイトを待つ時間', (int)$c['timeout'] . ' 秒（timeout）'],
            ['記録を残す期間', (int)$c['keep_days'] . ' 日（keep_days）'],
            ['ログインと IP', 'ユーザー名 ' . h($access['user']) . ' ・ 開ける IP ' . ($access['allow_ips'] ? h(implode('、', $access['allow_ips'])) : '<span class="is-warn">制限なし</span>')
                . ' <a href="?page=access">変更</a>'],
        ]) . '</section>';

        return self::page('設定', $body, 'settings');
    }

    /**
     * cron の登録方法。コマンドはこのサーバーでの実際のパス。
     * 標準出力（毎回の要約）は捨て、エラー（標準エラー）だけ残す: さくらの「実行結果をメールで通知」で毎回メールが来ないように
     */
    private static function cronHelp(bool $open): string
    {
        $script = realpath(dirname(__DIR__) . '/bin/check.php') ?: dirname(__DIR__) . '/bin/check.php';
        $php = 'php';
        foreach (['/usr/local/bin/php', '/usr/bin/php'] as $candidate) {
            if (@is_executable($candidate)) { $php = $candidate; break; }
        }
        $command = "$php $script > /dev/null";
        return '<details class="help"' . ($open ? ' open' : '') . '><summary>cron の登録のしかた</summary>'
            . '<p>次のコマンドを定期的に動かします（このサーバーでのパスです）。間隔はどちらでも取りこぼしはありません。</p>'
            . '<pre>' . h($command) . '</pre>'
            . '<ul><li><b>1 時間ごと</b>: エラーに早く気づけます。</li>'
            . '<li><b>1 日 1 回</b>（例: 毎日 10 時）: メールはその時刻にまとめて届きます。config.php の <code>down_after</code> を 1 に、'
            . '<code>daily_report_hour</code> を動かす時刻以下にしてください。</li></ul>'
            . '<h3>さくらのレンタルサーバー</h3><ol>'
            . '<li>コントロールパネル →「スクリプト設定」→「CRON 設定」→「新規追加」</li>'
            . '<li>「実行コマンド」に上のコマンドを貼る（PHP の版を決めるなら <code>/usr/local/php/8.3/bin/php</code> のように）</li>'
            . '<li>1 時間ごとなら 分 <code>0</code>、ほかは <code>*</code>。1 日 1 回なら 分 <code>0</code>・時 <code>10</code>、ほかは <code>*</code></li>'
            . '<li>時刻を過ぎて、この画面の「最後に動いた」が新しくなれば完了です</li></ol>'
            . '<h3>crontab が使えるサーバー</h3>'
            . '<pre>' . h("0 * * * * $command") . '    ← 1 時間ごと' . "\n" . h("0 10 * * * $command") . '   ← 毎日 10 時</pre>'
            . '<h3>動かないとき</h3><ul>'
            . '<li>SSH で入り、コマンドから <code>&gt; /dev/null</code> を外して手で実行すると、サイトごとの結果が出ます</li>'
            . '<li>「前回の確認がまだ動いています」と出るなら、前の実行が終わっていません（<code>timeout</code> を確認）</li>'
            . '</ul></details>';
    }

    // ── ログインと IP / 最初の設定 ──────────────────────

    /** 最初の設定（storage/access.json がまだ無いとき。ログイン無しで開ける） */
    public static function setup(string $ip, array $errors, array $old): string
    {
        $body = '<div class="card narrow"><h1>最初の設定</h1>'
            . '<p>この画面を開くときのユーザー名とパスワードを決めてください。保存すると、次からはログインが必要になります。</p>'
            . '<p class="alert warn">設定が終わるまで、この画面は誰でも開けます。サーバーに置いたら、すぐに設定してください。</p>'
            . self::errors($errors)
            . '<form method="post" action="./" class="form">'
            . '<fieldset><legend>ログイン</legend>'
            . self::input('user', 'ユーザー名', $old['user'] ?? 'admin', 'text', 'username', true)
            . self::input('password', 'パスワード', '', 'password', 'new-password', true, Access::MIN_PASSWORD . ' 文字以上')
            . self::input('password_confirm', 'パスワード（もう一度）', '', 'password', 'new-password', true)
            . '</fieldset>'
            . self::ipsField($old['allow_ips'] ?? $ip, $ip)
            . '<div class="form-actions"><button type="submit">保存してはじめる</button></div></form>'
            . '<details class="help"><summary>置いてから設定するまでの間も守りたいとき</summary>'
            . '<p>手元で <code>php bin/setup.php</code> を実行すると、この設定を書いたファイル <code>storage/access.json</code> ができます。'
            . 'プログラムと一緒にサーバーへアップロードすれば、この画面は出ずに最初からログインが必要になります。</p></details></div>';
        return self::page('最初の設定', $body, null);
    }

    /** ログインと IP（ユーザー名・パスワード・開ける IP） */
    public static function access(array $access, string $ip, string $token, array $errors, array $old): string
    {
        $body = '<div class="head"><div><h1>ログインと IP</h1><p class="sub">この画面を開くときのユーザー名・パスワードと、開ける場所（IP）'
            . ($access['updated_at'] ? ' ・ 最後の変更 ' . self::when($access['updated_at']) : '') . '</p></div></div>'
            . self::errors($errors)
            . '<form method="post" action="?page=access" class="form card narrow-left"><input type="hidden" name="token" value="' . h($token) . '">'
            . '<fieldset><legend>ログイン</legend>'
            . self::input('user', 'ユーザー名', $old['user'] ?? $access['user'], 'text', 'username', true)
            . self::input('password', '新しいパスワード', '', 'password', 'new-password', false, '変えないときは空のまま')
            . self::input('password_confirm', '新しいパスワード（もう一度）', '', 'password', 'new-password')
            . '</fieldset>'
            . self::ipsField($old['allow_ips'] ?? implode("\n", $access['allow_ips']), $ip)
            . '<fieldset class="confirm"><legend>確認</legend>'
            . self::input('current_password', '今のパスワード', '', 'password', 'current-password', true, '保存するときに必要です')
            . '</fieldset>'
            . '<div class="form-actions"><button type="submit">保存する</button></div></form>'
            . '<details class="card help narrow-left"><summary>入れなくなったとき</summary>'
            . '<p>パスワードを忘れた・IP が変わって開けないときは、FTP などでサーバーの <code>storage/access.json</code> を消してください。'
            . '次に開いたときに「最初の設定」に戻ります。監視の記録は消えません。</p></details>';
        return self::page('ログインと IP', $body, 'access');
    }

    /** 保存した後。ユーザー名かパスワードを変えたら、ブラウザが覚えている分が合わなくなるので入り直してもらう */
    public static function accessSaved(bool $relogin): string
    {
        $body = '<div class="card narrow center"><p class="done" aria-hidden="true">✓</p><h1>保存しました</h1>'
            . ($relogin ? '<p>次の画面でログインを求められます。新しいユーザー名とパスワードで入ってください。</p>' : '<p>次の表示から反映されます。</p>')
            . '<p><a class="button" href="./">サイト一覧へ</a></p></div>';
        return self::page('保存しました', $body, null);
    }

    private static function errors(array $errors): string
    {
        return $errors ? '<div class="alert error" role="alert"><b>保存できませんでした。</b><ul>'
            . implode('', array_map(fn($e) => '<li>' . h($e) . '</li>', $errors)) . '</ul></div>' : '';
    }

    private static function input(string $name, string $label, string $value, string $type, string $autocomplete, bool $required = false, string $hint = ''): string
    {
        return '<label class="field"><span class="label">' . h($label) . ($hint !== '' ? '<small>' . h($hint) . '</small>' : '') . '</span>'
            . '<input type="' . $type . '" name="' . $name . '" value="' . h($value) . '" autocomplete="' . $autocomplete . '"' . ($required ? ' required' : '') . '></label>';
    }

    private static function ipsField(string $value, string $ip): string
    {
        return '<fieldset><legend>開ける IP</legend>'
            . '<label class="field"><span class="label"><small>1 行に 1 つ。<code>192.0.2.0/24</code> のような範囲も書けます。空にすると、どこからでも開けます</small></span>'
            . '<textarea name="allow_ips" rows="3">' . h($value) . '</textarea></label>'
            . '<p class="hint">今の IP は <code>' . h($ip) . '</code> です。これを外すと保存できません（開けなくなるため）。</p></fieldset>';
    }
}
