<?php
/**
 * 入口の設定（storage/access.json）を手元で作る。置いてから画面で初回の設定をするまでの間も守りたいときに使う。
 *   php bin/setup.php
 * ユーザー名・パスワード・開ける IP を聞いて storage/access.json を書く。できたファイルを、プログラムと一緒にサーバーの storage/ に置く。
 * あとの変更は画面の「入口の設定」から。サーバーで直接実行してもよい（パスワードを忘れたときなど）。
 */
declare(strict_types=1);

use Mimamori\{Access, Config};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require dirname(__DIR__) . '/src/bootstrap.php';

$ask = function (string $label, bool $hidden = false): string {
    echo $label;
    $tty = $hidden && DIRECTORY_SEPARATOR === '/' && stream_isatty(STDIN);
    if ($tty) shell_exec('stty -echo');
    $line = fgets(STDIN);
    if ($tty) { shell_exec('stty echo'); echo "\n"; }
    return $line === false ? '' : rtrim($line, "\r\n");
};

try {
    // config.php がまだ無くても作れるように（storage の場所だけ使う）
    $config = is_file(getenv('MIMAMORI_CONFIG') ?: dirname(__DIR__) . '/config.php') ? Config::load() : ['storage' => dirname(__DIR__) . '/storage'];
    if (!is_dir($config['storage'])) mkdir($config['storage'], 0775, true);
    $path = Access::path($config);
    if (is_file($path) && strtolower($ask("$path はもうあります。作り直しますか？ [y/N]: ")) !== 'y') exit(0);

    for (;;) {
        $user = $ask('ユーザー名 [admin]: ') ?: 'admin';
        $password = $ask('パスワード（' . Access::MIN_PASSWORD . ' 文字以上）: ', true);
        $confirm = $ask('パスワード（確認）: ', true);
        $ips = $ask('画面を開ける IP（カンマ区切り。範囲は 192.0.2.0/24 のように。空なら IP では絞らない）: ');
        $list = array_values(array_filter(array_map('trim', preg_split('/[\s,、]+/u', $ips) ?: []), 'strlen'));
        // 手元では今の IP が分からないので、IP の一覧に今の IP が入っているかは確かめない（最初の要素を使って検査を通す）
        [$user, $list, $errors] = Access::validate($user, $password, $confirm, $ips, $list[0] ?? '127.0.0.1', true);
        if (!$errors) break;
        foreach ($errors as $e) fwrite(STDERR, "  $e\n");
    }
    Access::save($config, $user, password_hash($password, PASSWORD_DEFAULT), $list);
    echo "作りました: $path\nこのファイルをサーバーの storage/ に置いてください（プログラムと一緒にアップロード）。\n";
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
