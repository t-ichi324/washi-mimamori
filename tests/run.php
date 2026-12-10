<?php
/**
 * `php tests/run.php`。最後に "failed: 0" が出れば成功。
 * 偽の /_health（tests/fake_health.php）を php -S で立て、取得・記録・通知のルールと入口の確認を通しで確かめる。
 */
declare(strict_types=1);

use Mimamori\{Config, Fetcher, Gate, Mailer, Monitor, Store};

require dirname(__DIR__) . '/src/bootstrap.php';

$pass = $fail = 0;
$check = function (string $desc, bool $cond) use (&$pass, &$fail): void {
    $cond ? $pass++ : $fail++;
    echo ($cond ? '  ok   ' : '  FAIL '), $desc, "\n";
};

// ── 偽サーバーと作業フォルダ ──
$tmp = sys_get_temp_dir() . '/mimamori-test-' . bin2hex(random_bytes(4));
mkdir("$tmp/fake", 0777, true);
mkdir("$tmp/storage");
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/fake_health.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['FAKE_DIR' => "$tmp/fake"] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
register_shutdown_function(function () use ($server, $tmp) {
    proc_terminate($server);
    exec('rm -rf ' . escapeshellarg($tmp));
});

$base = "http://127.0.0.1:$port";
file_put_contents("$tmp/config.php", '<?php return ' . var_export([
    'sites' => [
        'alpha' => ['name' => 'アルファ', 'url' => "$base/alpha", 'token' => 'tok-a'],
        'beta'  => ['name' => 'ベータ',   'url' => "$base/beta/", 'token' => 'tok-b', 'warn_limit' => 3],
        'quiet' => ['name' => '通知なし', 'url' => "$base/quiet", 'token' => 'tok-q', 'notify' => false],
    ],
    'mail_to' => ['you@example.jp'], 'mail_driver' => 'log', 'down_after' => 2, 'daily_report_hour' => 8,
    'site_url' => 'https://mimamori.example.jp/', 'storage' => "$tmp/storage", 'timeout' => 3,
    'allow_ips' => ['192.0.2.0/24', '2001:db8::1'], 'user' => 'admin', 'password_hash' => password_hash('secret', PASSWORD_DEFAULT),
], true) . ';');
$config = Config::load("$tmp/config.php");
$store = new Store("$tmp/storage/mimamori.db");
$monitor = new Monitor($config, $store, new Mailer($config, $store));

/** 偽サーバーの応答を決める */
$serve = function (string $site, string $token, array $body = [], array $extra = []) use ($tmp): void {
    $body += ['v' => 1, 'status' => 'ok', 'php' => '8.3.0', 'maintenance' => false, 'db' => ['status' => 'ok'],
        'log' => ['error' => 0, 'warning' => 0, 'unparsed' => 0, 'top' => []], 'checks' => new stdClass()];
    file_put_contents("$tmp/fake/$site.json", json_encode(['token' => $token, 'body' => $body] + $extra, JSON_UNESCAPED_UNICODE));
};
$group = fn(string $level, string $msg, int $count, string $last, ?string $fp = null)
    => ['level' => $level, 'message' => $msg, 'count' => $count, 'first' => $last, 'last' => $last, 'fp' => $fp ?? substr(sha1($msg), 0, 12)];
$mailCount = fn() => count($store->mails(1000));
$lastMail = fn() => array_values(array_filter($store->mails(1000), fn($x) => !str_contains($x['subject'], '日次')))[0] ?? null;   // 日次の報告を除く
$mentions = fn(string $text) => count(array_filter($store->mails(1000), fn($x) => str_contains($x['body'], $text)));
$t = fn(string $s) => strtotime("2026-12-10 $s");

// ── 取得 ──
$serve('alpha', 'tok-a');
$serve('beta', 'tok-b');
$serve('quiet', 'tok-q');
$r = $monitor->run(null, false, $t('07:30'));
$check('fetch: all ok',                    array_column($r, 'status') === ['ok', 'ok', 'ok']);
$check('fetch: first time 24h (since)',    file_get_contents("$tmp/fake/alpha.since") === '2026-12-09 07:30:00' && file_get_contents("$tmp/fake/alpha.hours") === '24');
$check('fetch: trailing / in url ok',      $r['beta']['status'] === 'ok');
$check('screen: no mail, no cron mark',    $mailCount() === 0 && $store->meta('last_cron') === null);

$serve('alpha', 'other');
$check('fetch: wrong token → down + hint', str_contains($monitor->run(['alpha'], false, $t('07:31'))['alpha']['message'], 'HEALTH_IPS'));
$serve('alpha', 'tok-a', [], ['raw' => '<html>login</html>']);
$check('fetch: not JSON → down',           $monitor->run(['alpha'], false, $t('07:32'))['alpha']['message'] === 'JSON ではない応答です');
$serve('alpha', 'tok-a', ['v' => 2]);
$check('fetch: other version → down',      str_contains($monitor->run(['alpha'], false, $t('07:33'))['alpha']['message'], 'v=2'));
$check('fetch: no server → down',          Fetcher::fetchAll(['x' => ['url' => 'http://127.0.0.1:1', 'token' => 't']], [], 2)['x']['ok'] === false);
$serve('alpha', 'tok-a');

// ── エラー: 1 種類 1 日 1 通 ──
$err = $group('error', '送信失敗 <email> #', 2, '2026-12-10 07:35:00', 'e1');
$serve('alpha', 'tok-a', ['status' => 'error', 'log' => ['error' => 2, 'warning' => 0, 'unparsed' => 0, 'top' => [$err]]]);
$monitor->run(null, true, $t('07:40'));
$m = $lastMail();
$check('error: mailed',                    $mailCount() === 1 && $m['subject'] === '[mimamori] エラー: アルファ' && str_contains($m['body'], '■ アルファ（alpha）'));
$check('error: NEW + line + link',         str_contains($m['body'], '[NEW] 送信失敗 <email> # ×2') && str_contains($m['body'], 'https://mimamori.example.jp/?site=alpha'));
$check('error: cron marked',               $store->meta('last_cron') === '2026-12-10 07:40:00');
$monitor->run(null, true, $t('08:40'));
$check('since: from last cron',            file_get_contents("$tmp/fake/alpha.since") === '2026-12-10 07:40:00');
$check('since: old group not counted',     $store->issues('alpha', '2026-12-10')[0]['count'] === 2);
$serve('alpha', 'tok-a', ['status' => 'error', 'log' => ['top' => [$group('error', '送信失敗 <email> #', 1, '2026-12-10 08:50:00', 'e1')]]]);
$monitor->run(null, true, $t('09:00'));
$check('error: same kind not again',       $mentions('送信失敗') === 1);
$check('error: count added up',            $store->issues('alpha', '2026-12-10')[0]['count'] === 3);
$err2 = $group('error', 'PDOException: locked', 1, '2026-12-10 09:20:00', 'e2');
$serve('alpha', 'tok-a', ['status' => 'error', 'log' => ['top' => [$group('error', '送信失敗 <email> #', 1, '2026-12-10 09:30:00', 'e1'), $err2]]]);
$before = $mailCount();
$monitor->run(null, true, $t('09:40'));
$body = $lastMail()['body'];
$check('error: new kind mailed (only it)', $mailCount() === $before + 1 && str_contains($body, 'PDOException: locked') && !str_contains($body, '送信失敗'));
$check('error: header shows window',       str_contains($body, 'エラー（12-10 09:00 以降 2 件）'));
$serve('quiet', 'tok-q', ['status' => 'error', 'log' => ['top' => [$group('error', '画面で見た', 1, '2026-12-10 09:50:00', 'q1')]]]);
$r = $monitor->run(['quiet'], false, $t('09:55'))['quiet'];
$check('screen: sees, NEW, not recorded',  $r['errors'] === 1 && $r['new'] === 1 && count($r['findings']) === 1 && $store->issues('quiet', '2026-12-10') === []);
$r = $monitor->run(['alpha'], false, $t('09:56'))['alpha'];
$check('screen: past 24h (not since cron)', file_get_contents("$tmp/fake/alpha.since") === '2026-12-09 09:56:00' && $r['errors'] === 2);   // 前回の cron（09:40）以降なら 0
$c6 = ['screen_hours' => 6] + $config;
(new Monitor($c6, $store, new Mailer($c6, $store)))->run(['alpha'], false, $t('09:57'));
$check('screen: screen_hours changes range', file_get_contents("$tmp/fake/alpha.since") === '2026-12-10 03:57:00');
$serve('quiet', 'tok-q');

// ── 日次の報告（8 時以降の最初の cron = 08:40） ──
$dailies = fn() => array_values(array_filter($store->mails(100), fn($x) => str_contains($x['subject'], '日次')));
$check('daily: sent once after 8:00',      count($dailies()) === 1);
$daily = $dailies()[0];
$check('daily: lists every site',          str_contains($daily['body'], 'アルファ') && str_contains($daily['body'], 'ベータ') && str_contains($daily['body'], '通知なし'));
$check('daily: subject counts problems',   str_contains($daily['subject'], '要確認 1'));
$check('daily: period + totals',           str_starts_with($daily['body'], '期間: 2026-12-09 08:40 〜 2026-12-10 08:40') && str_contains($daily['body'], 'エラー 2 / 警告 0 / NEW 1'));

// ── 警告が多い: 1 日 1 通 ──
$warn = $group('warning', 'HTTP 403: Forbidden', 4, '2026-12-10 10:00:00', 'w1');
$serve('beta', 'tok-b', ['status' => 'ok', 'log' => ['top' => [$warn]]]);
$before = $mailCount();
$monitor->run(['beta'], true, $t('10:40'));
$check('warn: over limit → mail',          $mailCount() === $before + 1 && str_contains($lastMail()['body'], '警告が多くなっています（今日の定期確認で計 4 件、上限 3 件）'));
$check('warn: subject',                    $lastMail()['subject'] === '[mimamori] 警告多数: ベータ');
$check('warn: lists top warnings',         str_contains($lastMail()['body'], 'HTTP 403: Forbidden ×4'));
$monitor->run(['beta'], true, $t('11:40'));
$check('warn: once a day',                 $mailCount() === $before + 1);
$serve('beta', 'tok-b', ['status' => 'ok', 'log' => ['top' => [$group('warning', 'HTTP 404', 2, '2026-12-10 12:00:00')]]]);
$serve('alpha', 'tok-a');
$before = $mailCount();
$monitor->run(null, true, $t('12:40'));
$check('warn: under limit → stock only',   $mailCount() === $before && count($store->issues('beta', '2026-12-10')) === 2);
$check('warn: summed over cron runs',      $store->totals('beta', '2026-12-09 23:59:59')['warnings'] === 6);

// ── 応答なし → 復旧 ──
unlink("$tmp/fake/alpha.json");
$before = $mailCount();
$monitor->run(['alpha'], true, $t('13:40'));
$check('down: 1st time no mail',           $mailCount() === $before);
$monitor->run(['alpha'], true, $t('14:40'));
$check('down: 2nd time mail',              $mailCount() === $before + 1 && str_contains($lastMail()['body'], '応答なし（2 回続けて）: HTTP 500'));
$monitor->run(['alpha'], true, $t('15:40'));
$check('down: not repeated',               $mailCount() === $before + 1);
$monitor->run(['alpha'], false, $t('15:50'));
$check('down: screen does not count',      $store->state('alpha')['fail_count'] === 3);
$serve('alpha', 'tok-a');
$monitor->run(['alpha'], true, $t('16:40'));
$check('down: recovered mail',             $mailCount() === $before + 2 && str_contains($lastMail()['body'], '復旧しました') && $lastMail()['subject'] === '[mimamori] 復旧: アルファ');
$check('down: since from last answer',     file_get_contents("$tmp/fake/alpha.since") === '2026-12-10 12:40:00');

// ── 通知しないサイト・DB・アプリの確認 ──
$serve('quiet', 'tok-q', ['status' => 'error', 'log' => ['top' => [$group('error', 'quiet err', 1, '2026-12-10 17:00:00')]]]);
$before = $mailCount();
$monitor->run(['quiet'], true, $t('17:40'));
$check('notify false: recorded, no mail',  $mailCount() === $before && count($store->issues('quiet', '2026-12-10')) === 1);
$serve('alpha', 'tok-a', ['status' => 'error', 'db' => ['status' => 'error', 'message' => 'unable to open'],
    'checks' => ['backup' => ['status' => 'warn', 'hours' => 50]], 'log' => ['error' => 0, 'warning' => 0, 'unparsed' => 3, 'top' => []], 'maintenance' => true]);
$monitor->run(['alpha'], true, $t('18:40'));
$fps = array_column($store->issues('alpha', '2026-12-10'), 'fp');
$check('extra: db / check / unparsed / maintenance', !array_diff(['db', 'check:backup', 'unparsed', 'maintenance'], $fps));
$check('extra: db error mailed',           str_contains($lastMail()['body'], 'DB に接続できません: unable to open'));

// ── 次の日: NEW と件数 ──
$serve('alpha', 'tok-a', ['status' => 'error', 'log' => ['top' => [$group('error', '送信失敗 <email> #', 1, '2026-12-11 09:00:00', 'e1')]]]);
$monitor->run(['alpha'], true, strtotime('2026-12-11 09:40'));
$check('next day: mailed again, not NEW',  str_contains($lastMail()['body'], '送信失敗') && !str_contains($lastMail()['body'], '[NEW] 送信失敗'));
$check('next day: recent issues kept',     in_array('2026-12-10', array_column($store->recentIssues('alpha', '2026-12-11', 7), 'day'), true));
$check('next day: daily since last one',   str_starts_with($dailies()[0]['body'], '期間: 2026-12-10 08:40 〜 2026-12-11 09:40'));
$check('footer: default signature + url',  str_ends_with($lastMail()['body'], "\n\n--\nwashi-mimamori\nhttps://mimamori.example.jp/"));

// ── 1 日 1 回の cron（別の記録で）: 実行時刻より後の分も次の日に拾う ──
mkdir("$tmp/storage3");
file_put_contents("$tmp/config3.php", '<?php return ' . var_export([
    'sites' => ['gamma' => ['name' => 'ガンマ', 'url' => "$base/gamma", 'token' => 'tok-g']],
    'mail_to' => ['you@example.jp'], 'mail_driver' => 'log', 'down_after' => 1, 'daily_report_hour' => 8, 'storage' => "$tmp/storage3", 'timeout' => 3,
], true) . ';');
$c3 = Config::load("$tmp/config3.php");
$store3 = new Store("$tmp/storage3/mimamori.db");
$daily3 = new Monitor($c3, $store3, new Mailer($c3, $store3));
$mail3 = fn() => array_values(array_filter($store3->mails(100), fn($x) => !str_contains($x['subject'], '日次')))[0] ?? null;
$d = fn(int $n, string $hm) => strtotime(sprintf('2026-12-%02d %s', 19 + $n, $hm));
$serve('gamma', 'tok-g', ['status' => 'error', 'log' => ['top' => [$group('error', '朝のエラー', 1, '2026-12-20 09:00:00', 'g1')]]]);
$daily3->run(null, true, $d(1, '10:00'));
$check('daily cron: day 1 mailed',         str_contains($mail3()['body'], '朝のエラー'));
$serve('gamma', 'tok-g', ['status' => 'error', 'log' => ['top' => [
    $group('error', '午後のエラー', 1, '2026-12-20 15:00:00', 'g2'),
    $group('error', '朝のエラー', 1, '2026-12-20 16:00:00', 'g1'),
    $group('error', '前回までの分', 5, '2026-12-20 08:00:00', 'g0'),
]]], ['ignore_since' => true]);
$daily3->run(null, true, $d(2, '10:00'));
$body = $mail3()['body'];
$check('daily cron: since = last run',     file_get_contents("$tmp/fake/gamma.since") === '2026-12-20 10:00:00');
$check('daily cron: after-run error mailed', str_contains($body, '午後のエラー') && !str_contains($body, '朝のエラー'));
$check('daily cron: old Washi overlap cut', !str_contains($body, '前回までの分') && !in_array('g0', array_column($store3->issues('gamma', '2026-12-20'), 'fp'), true));
$check('daily cron: count added to its day', array_column($store3->issues('gamma', '2026-12-20'), 'count', 'fp')['g1'] === 2);
$check('daily cron: report covers 24h',    str_starts_with(array_values(array_filter($store3->mails(100), fn($x) => str_contains($x['subject'], '日次')))[0]['body'], '期間: 2026-12-20 10:00 〜 2026-12-21 10:00'));
unlink("$tmp/fake/gamma.json");
$daily3->run(null, true, $d(3, '10:00'));
$check('daily cron: down_after 1 → mail',  str_contains($mail3()['body'], '応答なし（1 回続けて）'));

// ── 古い記録ファイルに列を足す ──
$old = new PDO("sqlite:$tmp/storage3/old.db");
$old->exec('CREATE TABLE checks (id INTEGER PRIMARY KEY, site TEXT NOT NULL, checked_at TEXT NOT NULL, status TEXT NOT NULL, errors INTEGER NOT NULL DEFAULT 0, warnings INTEGER NOT NULL DEFAULT 0, http_code INTEGER NOT NULL DEFAULT 0, message TEXT NOT NULL DEFAULT \'\', payload TEXT)');
$old = null;
new Store("$tmp/storage3/old.db");
$cols = array_column((new PDO("sqlite:$tmp/storage3/old.db"))->query('PRAGMA table_info(checks)')->fetchAll(PDO::FETCH_ASSOC), 'name');
$check('store: old db migrated',           in_array('source', $cols, true) && in_array('upto', $cols, true));

// ── 件名の頭・署名を変える（別の記録で） ──
mkdir("$tmp/storage2");
$store2 = new Store("$tmp/storage2/mimamori.db");
$custom = function (array $over, string $hm) use ($config, $store2, $t): array {
    $c = $over + $config;
    (new Monitor($c, $store2, new Mailer($c, $store2)))->run(['alpha'], true, $t($hm));
    return $store2->mails(1)[0];
};
$serve('alpha', 'tok-a', ['status' => 'error', 'log' => ['top' => [$group('error', '署名の確認', 1, '2026-12-10 06:50:00', 'c1')]]]);
$m = $custom(['mail_subject_prefix' => '[Washi監視]', 'mail_signature' => "Washi 運用\n担当: 情報システム"], '07:00');
$check('custom: subject prefix',           $m['subject'] === '[Washi監視] エラー: アルファ');
$check('custom: signature lines + url',    str_ends_with($m['body'], "\n\n--\nWashi 運用\n担当: 情報システム\nhttps://mimamori.example.jp/"));
$serve('alpha', 'tok-a', ['status' => 'error', 'log' => ['top' => [$group('error', '署名なし', 1, '2026-12-10 07:05:00', 'c2')]]]);
$m = $custom(['mail_subject_prefix' => '', 'mail_signature' => '', 'site_url' => ''], '07:10');
$check('custom: empty → no prefix/footer', $m['subject'] === 'エラー: アルファ' && !str_contains($m['body'], "\n--\n"));

// ── 実際の送信（sendmail の代わりにファイルへ。washi/mail と同じヘッダー） ──
$raw = "$tmp/sendmail.txt";
file_put_contents("$tmp/sendmail.sh", "#!/bin/sh\necho \"$@\" > '$tmp/sendmail.args'\ncat > '$raw'\n");   // -f などの引数を記録して捨てる
chmod("$tmp/sendmail.sh", 0755);
$code = <<<'PHP'
require $argv[1] . '/src/bootstrap.php';
$c = ['mail_to' => ['you@example.jp', 'ops@example.jp'], 'mail_from' => 'mimamori@example.jp', 'mail_from_name' => '見守り',
      'mail_driver' => 'mail', 'storage' => $argv[2]];
$store = new Mimamori\Store($argv[2] . '/send.db');
$ok = (new Mimamori\Mailer($c, $store))->send("[mimamori] エラー 1（1 サイト）\r\nBcc: x@evil", "本文 1 行目\n2 行目", time());
$bad = (new Mimamori\Mailer(['mail_from' => 'a@b.jp, c@d.jp'] + $c, $store))->send('x', 'y', time());
echo json_encode([$ok, $bad]);
PHP;
$out = shell_exec(escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg("sendmail_path=$tmp/sendmail.sh") . ' -r ' . escapeshellarg($code) . ' '
    . escapeshellarg(dirname(__DIR__)) . ' ' . escapeshellarg("$tmp/storage") . ' 2>/dev/null');
$msg = (string)@file_get_contents($raw);
[$head, $payload] = array_pad(explode("\r\n\r\n", $msg, 2), 2, '');
$check('send: ok / bad from refused',      $out === '[true,false]');
$check('send: envelope from (-f)',         str_contains((string)@file_get_contents("$tmp/sendmail.args"), '-fmimamori@example.jp'));
$check('send: MIME + base64 headers',      str_contains($head, 'Content-Type: text/plain; charset=UTF-8') && str_contains($head, 'Content-Transfer-Encoding: base64'));
$check('send: From name encoded',          str_contains($head, 'From: =?UTF-8?B?' . base64_encode('見守り') . '?= <mimamori@example.jp>'));
$check('send: subject encoded, no inject', str_contains($head, 'Subject: =?UTF-8?B?') && !preg_match('/^Bcc:/mi', $head)
                                           && str_contains(mb_decode_mimeheader((string)preg_replace('/\r\n /', '', explode("\r\n", substr($head, strpos($head, 'Subject:')))[0] . ' ' . (explode("\r\n", substr($head, strpos($head, 'Subject:')))[1] ?? ''))), 'Bcc: x@evil'));
$check('send: body base64, 76 cols, CRLF', base64_decode(str_replace("\r\n", '', $payload)) === "本文 1 行目\r\n2 行目" && max(array_map('strlen', explode("\r\n", $payload))) <= 76);

// ── 入口 ──
$cfg = $config;
$auth = fn(string $u, string $p) => ['REMOTE_ADDR' => '192.0.2.5', 'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode("$u:$p")];
$check('gate: ok',                         Gate::deny($cfg, $auth('admin', 'secret')) === null);
$check('gate: PHP_AUTH_USER',              Gate::deny($cfg, ['REMOTE_ADDR' => '192.0.2.5', 'PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'secret']) === null);
$check('gate: REDIRECT_ header (sakura)',  Gate::deny($cfg, ['REMOTE_ADDR' => '192.0.2.5', 'REDIRECT_HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('admin:secret')]) === null);
$check('gate: wrong password → 401',       Gate::deny($cfg, $auth('admin', 'nope'))[0] === 401);
$check('gate: no credentials → 401',       (Gate::deny($cfg, ['REMOTE_ADDR' => '192.0.2.5'])[2]['WWW-Authenticate'] ?? '') !== '');
$check('gate: other IP → 403',             Gate::deny($cfg, ['REMOTE_ADDR' => '198.51.100.1'] + $auth('admin', 'secret'))[0] === 403);
$check('gate: IPv6 listed',                Gate::deny($cfg, ['REMOTE_ADDR' => '2001:db8::1'] + array_slice($auth('admin', 'secret'), 1)) === null);
$check('gate: empty IPs → any IP',         Gate::deny(['allow_ips' => []] + $cfg, ['REMOTE_ADDR' => '198.51.100.1'] + $auth('admin', 'secret')) === null);
$check('gate: no password set → nobody',   Gate::deny(['password_hash' => ''] + $cfg, $auth('admin', ''))[0] === 401);

// ── 画面（HTTP 越し。トークンを出さない） ──
$wport = $port + 1;
$web = proc_open([PHP_BINARY, '-S', "127.0.0.1:$wport", '-t', dirname(__DIR__) . '/public'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes2, null, ['MIMAMORI_CONFIG' => "$tmp/config.php"] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $wport); $i++) usleep(100000);
$get = function (string $path, ?string $user = 'admin:secret') use ($wport): array {
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'header' => $user ? 'Authorization: Basic ' . base64_encode($user) : '']]);
    $body = (string)@file_get_contents("http://127.0.0.1:$wport$path", false, $ctx);
    return [(int)substr($http_response_header[0] ?? '', 9, 3), $body];
};
$cfg2 = file_get_contents("$tmp/config.php");
file_put_contents("$tmp/config.php", str_replace("'192.0.2.0/24'", "'127.0.0.1'", $cfg2));
[$code, $html] = $get('/');
$check('web: list 200',                    $code === 200 && str_contains($html, 'アルファ') && str_contains($html, '最近の通知'));
$check('web: tokens not shown',            !str_contains($html, 'tok-a') && !str_contains($html, 'tok-b'));
[$code, $html] = $get('/?site=alpha');
$check('web: site detail',                 $code === 200 && str_contains($html, '直近 24 時間') && str_contains($html, '直近 7 日の記録') && str_contains($html, '確認の履歴'));
$check('web: unknown site 404',            $get('/?site=nope')[0] === 404);
$check('web: no auth 401',                 $get('/', null)[0] === 401);
$check('web: html escaped',                (function () use ($serve, $group, $get) {
    $serve('alpha', 'tok-a', ['status' => 'error', 'log' => ['error' => 1, 'warning' => 0, 'unparsed' => 0, 'top' => [$group('error', '<script>x</script>', 1, '2099-12-31 00:00:00')]]]);
    $html = $get('/?site=alpha')[1];
    return str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>x');
})());
proc_terminate($web);

echo "\npassed: $pass  failed: $fail\n";
exit($fail ? 1 : 0);
