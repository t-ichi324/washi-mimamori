<?php
/**
 * 定期確認（cron 用）。全サイトの /_health を取り、記録して、必要ならメールする。
 *   php bin/check.php            1 時間ごと、または 1 日 1 回（さくら: コントロールパネルの「CRON 設定」）。
 *                                毎回「前回の確認より後」を取るので、間隔を変えても取りこぼさない
 * 前の実行が終わっていなければ何もしない。結果の要約を標準出力に出す（cron のメールに載る）。
 */
declare(strict_types=1);

use Mimamori\{Config, Mailer, Monitor, Store};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require dirname(__DIR__) . '/src/bootstrap.php';

try {
    $config = Config::load();
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

$lock = fopen($config['storage'] . '/cron.lock', 'c');   // check.lock は Monitor が取得・記録の間だけ使う（画面と共用）
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "前回の確認がまだ動いています。\n");
    exit(0);
}

$store = new Store($config['storage'] . '/mimamori.db');
$results = (new Monitor($config, $store, new Mailer($config, $store)))->run(null, true);
foreach ($results as $r) {
    echo str_pad($r['status'], 6), $r['key'], $r['status'] === 'down' ? "  {$r['message']}" : "  error {$r['errors']} / warning {$r['warnings']}", "\n";
}
flock($lock, LOCK_UN);
