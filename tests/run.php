<?php
/**
 * `php tests/run.php`。最後に "failed: 0" が出れば成功。
 * 偽の /_health（tests/fake_health.php）を php -S で立て、取得・記録・通知のルールと入口の確認を通しで確かめる。
 */
declare(strict_types=1);

use Mimamori\{Access, Config, Fetcher, Gate, Mailer, Monitor, Store};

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
], true) . ';');
$config = Config::load("$tmp/config.php");
$access = Access::save($config, 'admin', password_hash('secret', PASSWORD_DEFAULT), ['192.0.2.0/24', '2001:db8::1']);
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
$check('fetch: first time 24h (since)',    file_get_contents("$tmp/fake/alpha.since") === '2026-12-09 07:30:00');
$check('fetch: trailing / in url ok',      $r['beta']['status'] === 'ok');
$check('screen: no mail, no cron mark',    $mailCount() === 0 && $store->meta('last_cron') === null);

$serve('alpha', 'other');
$check('fetch: wrong token → down + hint', str_contains($monitor->run(['alpha'], false, $t('07:31'))['alpha']['message'], 'HEALTH_IPS'));
$serve('alpha', 'tok-a', [], ['raw' => '<html>login</html>']);
$check('fetch: not JSON → down',           $monitor->run(['alpha'], false, $t('07:32'))['alpha']['message'] === 'JSON ではない応答です');
$serve('alpha', 'tok-a', ['v' => 2]);
$check('fetch: other version → down',      str_contains($monitor->run(['alpha'], false, $t('07:33'))['alpha']['message'], 'v=2'));
$res = Fetcher::fetchAll(['x' => ['url' => 'http://127.0.0.1:1', 'token' => 't']], [], 2)['x'];
$check('fetch: no server → down + reason', $res['ok'] === false && preg_match('/^接続できません（.+）$/u', $res['error']) === 1);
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
$check('error: header shows window',       str_contains($body, 'エラー（1 種類・計 1 件）'));
$serve('quiet', 'tok-q', ['status' => 'error', 'log' => ['top' => [$group('error', '画面で見た', 1, '2026-12-10 09:50:00', 'q1')]]]);
$before = $mailCount();
$r = $monitor->summarize(['quiet'], $t('09:55'))['quiet'];
$check('screen: records like cron, no mail', $r['errors'] === 1 && $r['new'] === 1 && count($store->issues('quiet', '2026-12-10')) === 1 && $mailCount() === $before);
$r = $monitor->summarize(['alpha'], $t('09:56'))['alpha'];
$check('screen: continues from last check', file_get_contents("$tmp/fake/alpha.since") === '2026-12-10 09:40:00');
$check('screen: counts = past 24h records', $r['errors'] === 5 && $r['status'] === 'error');   // 07:40・09:00・09:40 の 2 + 1 + 2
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
$check('warn: over limit → mail',          $mailCount() === $before + 1 && str_contains($lastMail()['body'], '警告が多くなっています（今日の計 4 件、上限 3 件）'));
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
$check('notify false: recorded, no mail',  $mailCount() === $before && count($store->issues('quiet', '2026-12-10')) === 2);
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
]]]);
$daily3->run(null, true, $d(2, '10:00'));
$body = $mail3()['body'];
$check('daily cron: since = last run',     file_get_contents("$tmp/fake/gamma.since") === '2026-12-20 10:00:00');
$check('daily cron: after-run error mailed', str_contains($body, '午後のエラー') && !str_contains($body, '朝のエラー'));
$check('daily cron: count added to its day', array_column($store3->issues('gamma', '2026-12-20'), 'count', 'fp')['g1'] === 2);
$check('daily cron: report covers 24h',    str_starts_with(array_values(array_filter($store3->mails(100), fn($x) => str_contains($x['subject'], '日次')))[0]['body'], '期間: 2026-12-20 10:00 〜 2026-12-21 10:00'));
unlink("$tmp/fake/gamma.json");
$daily3->run(null, true, $d(3, '10:00'));
$check('daily cron: down_after 1 → mail',  str_contains($mail3()['body'], '応答なし（1 回続けて）'));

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

// ── 送れなかったら次の実行で送り直す（別の記録で。mail.log をフォルダにして書けなくする） ──
mkdir("$tmp/storage4");
mkdir("$tmp/storage4/mail.log");
$c4 = ['storage' => "$tmp/storage4", 'daily_report_hour' => 8, 'heartbeat_url' => "$base/ping"] + $config;
$store4 = new Store("$tmp/storage4/mimamori.db");
$m4 = new Monitor($c4, $store4, new Mailer($c4, $store4));
$serve('alpha', 'tok-a', ['status' => 'error', 'log' => ['top' => [$group('error', '送れないとき', 1, '2026-12-10 08:50:00', 'f1')]]]);
$m4->run(['alpha'], true, $t('09:00'));
$check('retry: failed mail recorded',      ($store4->mails(1)[0]['ok'] ?? 1) == 0 && $store4->issues('alpha', '2026-12-10')[0]['notified_at'] === null);
$check('retry: daily not marked sent',     $store4->meta('daily_report') === null);
$check('heartbeat: pinged after cron',     @file_get_contents("$tmp/fake/ping") === '1' && str_ends_with((string)$store4->meta('heartbeat'), ' ok'));
rmdir("$tmp/storage4/mail.log");
$serve('alpha', 'tok-a');
$m4->run(['alpha'], true, $t('10:00'));
$okMails = array_values(array_filter($store4->mails(100), fn($x) => $x['ok'] == 1));
$check('retry: sent on next run',          count(array_filter($okMails, fn($x) => str_contains($x['body'], '送れないとき'))) === 1
                                           && $store4->issues('alpha', '2026-12-10')[0]['notified_at'] !== null);
$check('retry: daily sent on next run',    count(array_filter($okMails, fn($x) => str_contains($x['subject'], '日次'))) === 1);
unlink("$tmp/fake/alpha.json");
unlink("$tmp/storage4/mail.log");
mkdir("$tmp/storage4/mail.log");
$m4->run(['alpha'], true, $t('11:00'));
$m4->run(['alpha'], true, $t('12:00'));
$check('retry: down mail failed, not marked', (int)$store4->state('alpha')['down_notified'] === 0 && (int)$store4->state('alpha')['fail_count'] === 2);
rmdir("$tmp/storage4/mail.log");
$m4->run(['alpha'], true, $t('13:00'));
$check('retry: down mailed later',         str_contains($store4->mails(1)[0]['body'], '応答なし（3 回続けて）') && (int)$store4->state('alpha')['down_notified'] === 1);
$serve('alpha', 'tok-a');
$check('heartbeat: unreachable → noted',   (function () use ($c4, $store4, $t) {
    $c = ['heartbeat_url' => 'http://127.0.0.1:1/'] + $c4;
    (new Monitor($c, $store4, new Mailer($c, $store4)))->run(['alpha'], true, $t('14:00'));
    return str_contains((string)$store4->meta('heartbeat'), '接続できません');
})());

// ── ここで確かめるもの: 上位 10 件以外・ログに書けない・時差・無視・証明書 ──
mkdir("$tmp/storage5");
$c5 = ['storage' => "$tmp/storage5", 'daily_report_hour' => null] + $config;
$c5['sites']['beta']['ignore'] = ['w404', 'e-known'];
$store5 = new Store("$tmp/storage5/mimamori.db");
$m5 = new Monitor($c5, $store5, new Mailer($c5, $store5));
$serve('alpha', 'tok-a', ['status' => 'error', 'tz' => '+00:00',
    'log' => ['error' => 5, 'warning' => 0, 'unparsed' => 0, 'writable' => false, 'top' => [$group('error', '上位のエラー', 2, '2026-12-10 08:50:00', 'top1')]]], ['ignore_since' => true]);
$r = $m5->run(['alpha'], true, $t('09:00'))['alpha'];
$fps = array_column($r['findings'], 'count', 'fp');
$check('own: other errors (5 - 2)',        ($fps['error:other'] ?? 0) === 3);
$check('own: log not writable → error',    isset($fps['log:unwritable']) && $r['status'] === 'error');
$check('own: tz differs → warning',        isset($fps['tz']) && str_contains($r['findings'][array_search('tz', array_column($r['findings'], 'fp'))]['message'], '+00:00'));
$check('own: other errors mailed',         (bool)preg_match('/上位 10 件以外のエラー.* ×3/u', $store5->mails(1)[0]['body']));
$serve('beta', 'tok-b', ['status' => 'error', 'log' => ['top' => [
    $group('error', '直せない外部のエラー', 2, '2026-12-10 08:55:00', 'e-known'), $group('warning', 'HTTP 404', 9, '2026-12-10 08:56:00', 'w404'),
    $group('warning', 'HTTP 403', 1, '2026-12-10 08:57:00', 'w403')]]]);
$before = count($store5->mails(100));
$r = $m5->run(['beta'], true, $t('09:10'))['beta'];
$check('ignore: status from the rest',     $r['status'] === 'ok' && $r['errors'] === 0 && $r['warnings'] === 1 && $r['ignored'] === 2);
$check('ignore: not recorded, no mail',    array_column($store5->issues('beta', '2026-12-10'), 'fp') === ['w403'] && count($store5->mails(100)) === $before);
$check('ignore: not in warn limit total',  $store5->totals('beta', '2026-12-09 23:59:59')['warnings'] === 1);
$check('cert: expire date parsed',         Fetcher::certExpires([['Expire date' => 'Feb 22 23:59:59 2027 GMT']]) === gmmktime(23, 59, 59, 2, 22, 2027)
                                           && Fetcher::certExpires(false) === null && Fetcher::certExpires([[]]) === null);
$check('daily: summary by day',            ($store5->daily('2026-12-04')['alpha']['2026-12-10'] ?? [])['errors'] === 5);
$check('screen: history row like cron',    (function () use ($m5, $store5, $t) {
    $n = count($store5->checks('alpha', 100));
    $m5->summarize(['alpha'], $t('09:20'));
    return count($store5->checks('alpha', 100)) === $n + 1;
})());
$serve('alpha', 'tok-a');
$serve('beta', 'tok-b');

// ── 画面で先に記録したエラー（前の日の分）も、次の cron で知らせる（別の記録で） ──
mkdir("$tmp/storage8");
$c8 = ['storage' => "$tmp/storage8", 'daily_report_hour' => null] + $config;
$c8['sites'] = ['alpha' => $config['sites']['alpha']];
$store8 = new Store("$tmp/storage8/mimamori.db");
$m8 = new Monitor($c8, $store8, new Mailer($c8, $store8));
$last8 = fn() => $store8->mails(1)[0] ?? null;
$serve('alpha', 'tok-a', ['status' => 'error', 'log' => ['top' => [$group('error', '夜のエラー', 1, '2026-12-10 23:30:00', 'n1')]]]);
$m8->summarize(['alpha'], strtotime('2026-12-10 23:50'));
$check('screen-found: no mail yet',        $last8() === null);
$serve('alpha', 'tok-a');
$m8->summarize(['alpha'], strtotime('2026-12-11 08:00'));
$m8->run(['alpha'], true, strtotime('2026-12-11 09:00'));
$check('screen-found: next cron mails it', str_contains($last8()['body'], '夜のエラー'));
$serve('alpha', 'tok-a');

// ── 入口 ──
$cfg = $access;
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

// ── 入口の設定の確かめ ──
$v = fn(string $ips, string $pw = 'password1', string $user = 'admin') => Access::validate($user, $pw, $pw, $ips, '192.0.2.5', true)[2];
$check('access: valid',                    $v("192.0.2.0/24\n2001:db8::/32, 203.0.113.1") === []);
$check('access: short password',           count($v('', 'short')) === 1);
$check('access: bad IP / CIDR',            count($v('192.0.2.300')) === 1 && count($v('192.0.2.0/33')) === 1 && count($v("192.0.2.5\n10.0.0.0/99")) === 1);
$check('access: lock-out refused',         str_contains(implode('', $v('198.51.100.1')), '今の IP'));
$check('access: user without : / space',   count($v('', 'password1', 'a:b')) === 1 && count($v('', 'password1', 'a b')) === 1);
$check('access: password optional on edit', Access::validate('admin', '', '', '', '192.0.2.5', false)[2] === []);
$check('access: same origin',              Access::sameOrigin(['HTTP_ORIGIN' => 'https://m.example.jp', 'HTTP_HOST' => 'm.example.jp'])
                                           && !Access::sameOrigin(['HTTP_ORIGIN' => 'https://evil.example', 'HTTP_HOST' => 'm.example.jp'])
                                           && !Access::sameOrigin(['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_HOST' => 'm.example.jp'])
                                           && Access::sameOrigin(['HTTP_HOST' => 'm.example.jp'])
                                           && Access::sameOrigin(['HTTP_ORIGIN' => 'null', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_HOST' => 'm.example.jp'])
                                           && !Access::sameOrigin(['HTTP_ORIGIN' => 'null', 'HTTP_HOST' => 'm.example.jp']));
$check('web: referrer policy keeps Origin', (function () use ($tmp) {
    return str_contains((string)file_get_contents(dirname(__DIR__) . '/public/index.php'), "Referrer-Policy: same-origin");
})());
$a6 = Access::load($config);
$check('access: saved → loaded',           $a6['user'] === 'admin' && password_verify('secret', $a6['password_hash']) && $a6['allow_ips'] === ['192.0.2.0/24', '2001:db8::1']
                                           && (fileperms("$tmp/storage/access.json") & 0777) === 0600 && strlen($a6['secret']) === 64);
$check('access: none → null',              Access::load(['storage' => "$tmp/storage6/none"]) === null);

// ── 画面（HTTP 越し。トークンを出さない） ──
$wport = $port + 1;
$web = proc_open([PHP_BINARY, '-S', "127.0.0.1:$wport", '-t', dirname(__DIR__) . '/public'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes2, null, ['MIMAMORI_CONFIG' => "$tmp/config.php"] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $wport); $i++) usleep(100000);
$request = function (int $port, string $path, ?string $user = 'admin:secret', ?array $form = null, array $headers = []): array {
    if ($user) $headers[] = 'Authorization: Basic ' . base64_encode($user);
    $http = ['ignore_errors' => true, 'header' => $headers];
    if ($form !== null) $http += ['method' => 'POST', 'content' => http_build_query($form)] and $http['header'][] = 'Content-Type: application/x-www-form-urlencoded';
    $body = (string)@file_get_contents("http://127.0.0.1:$port$path", false, stream_context_create(['http' => $http]));
    return [(int)substr($http_response_header[0] ?? '', 9, 3), $body];
};
$get = fn(string $path, ?string $user = 'admin:secret') => $request($wport, $path, $user);
$post = fn(string $path, array $form, string $user = 'admin:secret', array $headers = []) => $request($wport, $path, $user, $form, $headers);
Access::save($config, 'admin', password_hash('secret', PASSWORD_DEFAULT), ['127.0.0.1', '2001:db8::1'], $access['secret']);
[$code, $html] = $get('/');
$check('web: list 200',                    $code === 200 && str_contains($html, 'アルファ') && str_contains($html, '最近の通知'));
$check('web: tokens not shown',            !str_contains($html, 'tok-a') && !str_contains($html, 'tok-b'));
$check('web: 7-day cells + site link',     substr_count($html, '<rect ') === 21 && str_contains($html, 'target="_blank" rel="noopener noreferrer"'));
$serve('beta', 'tok-b', ['status' => 'error', 'log' => ['top' => [$group('error', '並び順', 1, '2099-12-31 00:00:00')]]]);
$html = $get('/')[1];
$check('web: worst first',                 strpos($html, 'ベータ') < strpos($html, 'アルファ'));
$serve('beta', 'tok-b');
[$code, $html] = $get('/?site=alpha');
$check('web: site detail',                 $code === 200 && str_contains($html, '直近 24 時間') && str_contains($html, '直近 7 日の記録') && str_contains($html, '確認の履歴'));
[$code, $html] = $get('/?page=settings');
$check('web: settings page, no secrets',   $code === 200 && str_contains($html, '見守るサイト（3）') && str_contains($html, 'cron の登録のしかた')
                                           && !str_contains($html, 'tok-a') && !str_contains($html, '$2y$'));
[$code, $html] = $get('/?page=mails');
$check('web: mails page',                  $code === 200 && str_contains($html, '通知の履歴') && str_contains($html, '<details>'));
$check('web: unknown site 404',            $get('/?site=nope')[0] === 404);
$check('web: no auth 401',                 $get('/', null)[0] === 401);
$check('web: html escaped',                (function () use ($serve, $group, $get) {
    $serve('alpha', 'tok-a', ['status' => 'error', 'log' => ['error' => 1, 'warning' => 0, 'unparsed' => 0, 'top' => [$group('error', '<script>x</script>', 1, date('Y-m-d H:i:s'))]]], ['ignore_since' => true]);
    $html = $get('/?site=alpha')[1];
    return str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>x');
})());

// ログ（/_health/logs をその場で取る）
$check('logs: off on site → hint',         str_contains($get('/?page=logs&site=beta')[1], 'HEALTH_LOGS=true'));
mkdir("$tmp/fake/alpha.logs");
file_put_contents("$tmp/fake/alpha.logs/2026-12-23-access.log", "2026-12-23 10:00:00\t200\t/old\n2026-12-23 10:05:00\t404\t/<b>new</b>\n");
file_put_contents("$tmp/fake/alpha.logs/access-2026-12.log", '{"time":"10:00","uri":"/a","status":200}' . "\n" . '{"time":"10:01","uri":"/b","status":500}' . "\n");
file_put_contents("$tmp/fake/alpha.logs/app.log", "plain one\nplain two\n");
[$code, $html] = $get('/?page=logs&site=alpha');
$check('logs: file list',                  $code === 200 && str_contains($html, '2026-12-23-access.log') && str_contains($html, 'access-2026-12.log') && !str_contains($html, 'tok-a'));
$check('logs: link from site page',        str_contains($get('/?site=alpha')[1], '?page=logs&amp;site=alpha'));
[$code, $html] = $get('/?page=logs&site=alpha&file=2026-12-23-access.log');
$check('logs: as-is text, newest first',   $code === 200 && str_contains($html, "<pre class=\"log\">2026-12-23 10:05:00\t404\t/&lt;b&gt;new") && strpos($html, 'new') < strpos($html, '/old') && !str_contains($html, '<b>new'));
$check('logs: json line as-is',            str_contains($get('/?page=logs&site=alpha&file=access-2026-12.log')[1], '{&quot;time&quot;:&quot;10:01&quot;'));
$html = $get('/?page=logs&site=alpha&file=2026-12-23-access.log&q=OLD')[1];
$check('logs: search filters',             str_contains($html, '/old') && !str_contains($html, 'new&lt;'));
$check('logs: missing file',               str_contains($get('/?page=logs&site=alpha&file=nope.log')[1], 'ありません'));
$big = '';
for ($i = 1; $i <= 30000; $i++) $big .= sprintf("line-%05d\n", $i);   // 330KB（1 回の上限 256KB を超える）
file_put_contents("$tmp/fake/alpha.logs/big.log", $big);
$alpha = $config['sites']['alpha'];
$t1 = Fetcher::tail($alpha, 'big.log', null, 3);
$t2 = Fetcher::tail($alpha, 'big.log', $t1['from'], 3);
$check('logs: tail = last lines',          $t1['ok'] && end($t1['lines']) === 'line-30000' && $t1['from'] > 0 && $t1['size'] === strlen($big));
$check('logs: older continues exactly',    $t2['from'] === 0 && $t2['lines'][0] === 'line-00001' && count($t1['lines']) + count($t2['lines']) === 30000
                                           && sprintf('line-%05d', (int)substr($t2['lines'][count($t2['lines']) - 1], 5) + 1) === $t1['lines'][0]);
$check('logs: older link',                 str_contains($get('/?page=logs&site=alpha&file=big.log')[1], 'before=' . $t1['from']));

// 入口の設定（config.php から移した分を変える）
[$code, $html] = $get('/?page=access');
preg_match('/name="token" value="([0-9a-f]+)"/', $html, $tm);
$token = $tm[1] ?? '';
$form = ['token' => $token, 'user' => 'admin', 'password' => '', 'password_confirm' => '', 'allow_ips' => '127.0.0.1', 'current_password' => 'secret'];
$check('web: access form + token',         $code === 200 && $token !== '' && str_contains($html, '127.0.0.1') && !str_contains($html, '$2y$'));
$check('web: access bad token → 403',      $post('/?page=access', ['token' => 'x'] + $form)[0] === 403);
$check('web: access other site → 403',     $post('/?page=access', $form, 'admin:secret', ['Origin: https://evil.example'])[0] === 403);
$check('web: access wrong current pw',     str_contains($post('/?page=access', ['current_password' => 'nope'] + $form)[1], '今のパスワードが違います'));
$check('web: access lock-out refused',     str_contains($post('/?page=access', ['allow_ips' => '198.51.100.1'] + $form)[1], '今の IP（127.0.0.1）'));
[$code, $html] = $post('/?page=access', ['password' => 'new-password', 'password_confirm' => 'new-password'] + $form, 'admin:secret', ["Origin: http://127.0.0.1:$wport"]);
$check('web: access saved → relogin',      $code === 200 && str_contains($html, '保存しました') && str_contains($html, '新しいユーザー名とパスワード'));
$check('web: old password 401, new 200',   $get('/')[0] === 401 && $get('/', 'admin:new-password')[0] === 200);
proc_terminate($web);

// 初回の設定（access.json が無い）
mkdir("$tmp/storage7");
file_put_contents("$tmp/config7.php", '<?php return ' . var_export(['sites' => [], 'storage' => "$tmp/storage7"], true) . ';');
$sport = $port + 2;
$web7 = proc_open([PHP_BINARY, '-S', "127.0.0.1:$sport", '-t', dirname(__DIR__) . '/public'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes3, null, ['MIMAMORI_CONFIG' => "$tmp/config7.php"] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $sport); $i++) usleep(100000);
[$code, $html] = $request($sport, '/', null);
$check('setup: shown without login',       $code === 200 && str_contains($html, '最初の設定') && str_contains($html, '127.0.0.1') && !str_contains($html, '<nav'));
$setup = ['user' => 'owner', 'password' => 'first-pass', 'password_confirm' => 'first-pass', 'allow_ips' => '127.0.0.1'];
$check('setup: browser form (Origin null)', $request($sport, '/?probe', null, ['password' => 'x'] + $setup, ['Origin: null', 'Sec-Fetch-Site: same-origin'])[0] === 200);
$check('setup: other site → 403',          $request($sport, '/', null, $setup, ['Origin: https://evil.example'])[0] === 403 && !is_file("$tmp/storage7/access.json"));
$check('setup: mismatch → error',          str_contains($request($sport, '/', null, ['password_confirm' => 'other-pass'] + $setup)[1], '一致しません') && !is_file("$tmp/storage7/access.json"));
[$code, $html] = $request($sport, '/', null, $setup);
$check('setup: saved',                     $code === 200 && str_contains($html, '保存しました') && is_file("$tmp/storage7/access.json"));
$check('setup: then login required',       $request($sport, '/', null)[0] === 401 && $request($sport, '/', 'owner:first-pass')[0] === 200);
$check('setup: not shown again',           $request($sport, '/', null, ['user' => 'evil'] + $setup)[0] === 401);
proc_terminate($web7);

echo "\npassed: $pass  failed: $fail\n";
exit($fail ? 1 : 0);
