<?php
/**
 * 画面（閲覧のみ）。開いた時点で各サイトの /_health を「前回の定期確認以降」で取りに行って表示する（種類ごとの記録は cron だけが残す）。
 *   /            一覧
 *   /?site=キー  サイトの詳細（今回の取得・直近 7 日の記録・確認の履歴）
 * 入口は IP 制限 + ベーシック認証（config.php）。ここでは通知しない（通知は bin/check.php = cron）。
 */
declare(strict_types=1);

use Mimamori\{Config, Gate, Mailer, Monitor, Store, View};

require dirname(__DIR__) . '/src/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'");

try {
    $config = Config::load();
} catch (RuntimeException $e) {
    http_response_code(500);
    echo View::message(500, $e->getMessage());
    return;
}

if ($deny = Gate::deny($config, $_SERVER)) {
    [$status, $text, $headers] = $deny;
    http_response_code($status);
    foreach ($headers as $k => $v) header("$k: $v");
    echo View::message($status, $text);
    return;
}

$store = new Store($config['storage'] . '/mimamori.db');
$monitor = new Monitor($config, $store, new Mailer($config, $store));
$now = time();

$key = isset($_GET['site']) && is_string($_GET['site']) ? $_GET['site'] : null;
if ($key !== null) {
    $site = $config['sites'][$key] ?? null;
    if ($site === null) {
        http_response_code(404);
        echo View::message(404, 'そのサイトは登録されていません。');
        return;
    }
    $result = $monitor->run([$key], false, $now)[$key];
    echo View::site($site, $result, $store->recentIssues($key, date('Y-m-d', $now), 7), $store->checks($key, 48));
    return;
}

echo View::index($monitor->run(null, false, $now), $store->meta('last_cron'), $store->mails(10), $now, $config);
