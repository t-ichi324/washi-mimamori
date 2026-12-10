<?php
declare(strict_types=1);

namespace Mimamori;

/**
 * 画面の入口。IP 制限とベーシック認証を、どちらも PHP 側で確かめる（設定は storage/access.json。画面の「入口の設定」で変える。Access）。
 * user / password_hash が空なら誰も入れない（壊れた設定で公開状態にしない）。
 */
final class Gate
{
    /** 通してよければ null。だめなら [ステータス, 画面の文言, 追加ヘッダ] */
    public static function deny(array $config, array $server): ?array
    {
        $ip = (string)($server['REMOTE_ADDR'] ?? '');
        if ($config['allow_ips'] && !self::ipAllowed($ip, $config['allow_ips'])) {
            return [403, "このIP（{$ip}）からは開けません。", []];
        }
        $challenge = ['WWW-Authenticate' => 'Basic realm="washi-mimamori", charset="UTF-8"'];
        if ($config['user'] === '' || $config['password_hash'] === '') {
            return [401, 'ユーザー名とパスワードが設定されていません。サーバーの storage/access.json を消すと初回の設定からやり直せます。', $challenge];
        }
        [$user, $pass] = self::credentials($server);
        if ($user === '' && $pass === '') return [401, 'ユーザー名とパスワードを入力してください。', $challenge];
        if (!hash_equals((string)$config['user'], $user) || !password_verify($pass, (string)$config['password_hash'])) {
            return [401, 'ユーザー名かパスワードが違います。', $challenge];
        }
        return null;
    }

    /** ブラウザが送った ID とパスワード。さくら（CGI 版 PHP）は .htaccess で渡した HTTP_AUTHORIZATION から読む */
    public static function credentials(array $server): array
    {
        if (isset($server['PHP_AUTH_USER'])) return [(string)$server['PHP_AUTH_USER'], (string)($server['PHP_AUTH_PW'] ?? '')];
        $header = (string)($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (stripos($header, 'Basic ') !== 0) return ['', ''];
        $decoded = base64_decode(substr($header, 6), true);
        if ($decoded === false || !str_contains($decoded, ':')) return ['', ''];
        return explode(':', $decoded, 2);
    }

    /** 単一の IP か CIDR として読めるか（IPv4 / IPv6） */
    public static function validEntry(string $entry): bool
    {
        [$net, $bits] = array_pad(explode('/', trim($entry), 2), 2, null);
        $bin = @inet_pton($net);
        if ($bin === false) return false;
        return $bits === null || (ctype_digit($bits) && (int)$bits <= strlen($bin) * 8);
    }

    /** $ip が一覧（単一 IP か CIDR、IPv4 / IPv6）のどれかに含まれるか */
    public static function ipAllowed(string $ip, array $entries): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) return false;
        foreach ($entries as $entry) {
            [$net, $bits] = array_pad(explode('/', $entry, 2), 2, null);
            $net = @inet_pton(trim($net));
            if ($net === false || strlen($net) !== strlen($bin)) continue;
            $bits = $bits === null ? strlen($net) * 8 : (ctype_digit(trim($bits)) ? (int)$bits : -1);
            if ($bits < 0 || $bits > strlen($net) * 8) continue;
            $bytes = intdiv($bits, 8);
            $rest = $bits % 8;
            if (strncmp($bin, $net, $bytes) !== 0) continue;
            if ($rest === 0) return true;
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($bin[$bytes]) & $mask) === (ord($net[$bytes]) & $mask)) return true;
        }
        return false;
    }
}
