<?php
/**
 * 画面。開いた時点で各サイトの /_health を前回の確認の続きから取って記録し（cron と同じ）、件数は直近 24 時間の記録の合計を見せる。メールは cron だけ。
 *   /              一覧
 *   /?site=キー    サイトの詳細（直近 N 時間・直近 7 日の記録・確認の履歴）
 *   /?page=logs&site=キー[&file=名前[&before=バイト][&q=文字]]  サイトのログ（/_health/logs をその場で取る。保存しない）
 *   /?page=mails     通知の履歴
 *   /?page=settings  設定（config.php の内容を見るだけ）
 *   /?page=access    ログインと IP（ユーザー名・パスワード・開ける IP。storage/access.json に書く）
 * 入口は IP 制限 + ベーシック認証。storage/access.json がまだ無ければ、最初に開いた人が設定する（初回の設定）。
 * 書き込みは入口の設定だけ（同じサイトからの送信か・フォームの確認用の値・今のパスワードを確かめる）。通知はしない（bin/check.php = cron）。
 */
declare(strict_types=1);

use Mimamori\{Access, Config, Fetcher, Gate, Mailer, Monitor, Store, View};

require dirname(__DIR__) . '/src/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');   // 外へのリンクには URL を渡さない。no-referrer だとフォームの Origin が null になり送信元を確かめられない
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$fail = function (int $status, string $text, array $headers = []): void {
    http_response_code($status);
    foreach ($headers as $k => $v) header("$k: $v");
    echo View::message($status, $text);
};

try {
    $config = Config::load();
    $access = Access::load($config);
} catch (RuntimeException $e) {
    $fail(500, $e->getMessage());
    return;
}
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$field = fn(string $name) => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';

// ── 初回の設定（storage/access.json がまだ無い） ──
if ($access === null) {
    $errors = [];
    if ($post) {
        if (!Access::sameOrigin($_SERVER)) { $fail(403, 'この画面からの送信ではありません。'); return; }
        [$user, $ips, $errors] = Access::validate($field('user'), $field('password'), $field('password_confirm'), $field('allow_ips'), $ip, true);
        if (!$errors) {
            try {
                Access::save($config, $user, password_hash($field('password'), PASSWORD_DEFAULT), $ips);
            } catch (RuntimeException $e) {
                $fail(500, $e->getMessage());
                return;
            }
            echo View::accessSaved(true);
            return;
        }
    }
    echo View::setup($ip, $errors, $post ? $_POST : []);
    return;
}

if ($deny = Gate::deny($access, $_SERVER)) {
    $fail(...$deny);
    return;
}

// ── 入口の設定 ──
if (($_GET['page'] ?? null) === 'access') {
    $errors = [];
    if ($post) {
        if (!Access::sameOrigin($_SERVER) || !hash_equals(Access::token($access), $field('token'))) {
            $fail(403, '送信を確かめられませんでした。画面を開き直してから、もう一度保存してください。');
            return;
        }
        if (!password_verify($field('current_password'), $access['password_hash'])) {
            $errors[] = '今のパスワードが違います。';
        }
        [$user, $ips, $more] = Access::validate($field('user'), $field('password'), $field('password_confirm'), $field('allow_ips'), $ip, false);
        $errors = array_merge($errors, $more);
        if (!$errors) {
            $hash = $field('password') !== '' ? password_hash($field('password'), PASSWORD_DEFAULT) : $access['password_hash'];
            try {
                Access::save($config, $user, $hash, $ips, $access['secret']);
            } catch (RuntimeException $e) {
                $fail(500, $e->getMessage());
                return;
            }
            echo View::accessSaved($user !== $access['user'] || $field('password') !== '');
            return;
        }
    }
    echo View::access($access, $ip, Access::token($access), $errors, $post ? $_POST : []);
    return;
}

$store = new Store($config['storage'] . '/mimamori.db');
$monitor = new Monitor($config, $store, new Mailer($config, $store));
$now = time();

$page = $_GET['page'] ?? null;
if ($page === 'mails') {
    echo View::mails($store->mails(200), (int)$config['keep_days']);
    return;
}
if ($page === 'settings') {
    echo View::settings($config, $access, $store->meta('last_cron'), $store->meta('heartbeat'), $now);
    return;
}

$key = isset($_GET['site']) && is_string($_GET['site']) ? $_GET['site'] : null;
if ($key !== null) {
    $site = $config['sites'][$key] ?? null;
    if ($site === null) {
        $fail(404, 'そのサイトは登録されていません。');
        return;
    }
    if ($page === 'logs') {
        $file = is_string($_GET['file'] ?? null) && $_GET['file'] !== '' ? $_GET['file'] : null;
        $timeout = (int)$config['timeout'];
        if ($file === null) {
            echo View::logFiles($site, Fetcher::logs($site, null, 0, $timeout));
        } else {
            $before = is_string($_GET['before'] ?? null) && ctype_digit($_GET['before']) ? (int)$_GET['before'] : null;
            $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
            echo View::logLines($site, $file, Fetcher::tail($site, $file, $before, $timeout), $q);
        }
        return;
    }
    $result = $monitor->summarize([$key], $now)[$key];
    echo View::site($site, $result, $store->recentIssues($key, date('Y-m-d', $now), 7), $store->checks($key, 48));
    return;
}

echo View::index($monitor->summarize(null, $now), $store->meta('last_cron'), $store->mails(5), $now, $config,
    $store->daily(date('Y-m-d', $now - 6 * 86400)), $store->meta('heartbeat'));
