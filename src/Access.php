<?php
declare(strict_types=1);

namespace Mimamori;

/**
 * 画面の入口の設定（ユーザー名・パスワードのハッシュ・開ける IP）。config.php ではなく storage/access.json に置き、画面から変える。
 *
 * - ファイルが無ければ、画面を最初に開いた人が設定する（初回の設定画面）。置いてから自分で開くまでの間を守りたいなら、
 *   手元で `php bin/setup.php` を実行して storage/access.json を作り、プログラムと一緒にアップロードする
 * - 以前の版で config.php に user / password_hash / allow_ips を書いていたら、最初に読んだときにここへ移す
 * - パスワードを忘れた・IP が変わって入れないときは、サーバーの storage/access.json を消すと初回の設定画面に戻る
 * - secret はフォームの確認用（CSRF）。ファイルを作るときに決める
 */
final class Access
{
    public const FILE = 'access.json';
    public const MIN_PASSWORD = 8;

    public static function path(array $config): string
    {
        return $config['storage'] . '/' . self::FILE;
    }

    /** @return array{user: string, password_hash: string, allow_ips: list<string>, secret: string, updated_at: string}|null まだ無ければ null */
    public static function load(array $config): ?array
    {
        $path = self::path($config);
        if (!is_file($path)) {
            // 以前の版（config.php に書いていた）から移す
            if (($config['user'] ?? '') !== '' && ($config['password_hash'] ?? '') !== '') {
                return self::save($config, (string)$config['user'], (string)$config['password_hash'], (array)($config['allow_ips'] ?? []));
            }
            return null;
        }
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data) || !is_string($data['user'] ?? null) || !is_string($data['password_hash'] ?? null)) {
            throw new \RuntimeException(self::FILE . ' が読めません。サーバーの storage/' . self::FILE . ' を消すと、初回の設定からやり直せます。');
        }
        return [
            'user'          => $data['user'],
            'password_hash' => $data['password_hash'],
            'allow_ips'     => array_values(array_filter(array_map('trim', (array)($data['allow_ips'] ?? [])), 'strlen')),
            'secret'        => (string)($data['secret'] ?? ''),
            'updated_at'    => (string)($data['updated_at'] ?? ''),
        ];
    }

    /** 書く（一時ファイルに書いて置き換える。自分だけが読める権限） */
    public static function save(array $config, string $user, string $passwordHash, array $allowIps, ?string $secret = null): array
    {
        $data = [
            'user'          => $user,
            'password_hash' => $passwordHash,
            'allow_ips'     => array_values($allowIps),
            'secret'        => $secret ?: bin2hex(random_bytes(32)),
            'updated_at'    => date('Y-m-d H:i:s'),
        ];
        $path = self::path($config);
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        if (file_put_contents($tmp, $json, LOCK_EX) === false || !@chmod($tmp, 0600) || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('storage/' . self::FILE . ' に書けません。storage の書き込み権限を確認してください。');
        }
        return $data;
    }

    /**
     * フォームの値を確かめる。問題が無ければ [ユーザー名, 開ける IP の一覧] と空のエラー
     * @return array{0: string, 1: list<string>, 2: list<string>} [user, allow_ips, errors]
     */
    public static function validate(string $user, string $password, string $confirm, string $ips, string $currentIp, bool $passwordRequired): array
    {
        $errors = [];
        $user = trim($user);
        if ($user === '' || !preg_match('/^[\x21-\x7E]+$/', $user) || str_contains($user, ':')) {
            $errors[] = 'ユーザー名は半角の英数字・記号で書いてください（: と空白は使えません）。';
        }
        if ($password !== '' || $passwordRequired) {
            if (mb_strlen($password) < self::MIN_PASSWORD) $errors[] = 'パスワードは ' . self::MIN_PASSWORD . ' 文字以上にしてください。';
            elseif ($password !== $confirm) $errors[] = 'パスワードが確認用と一致しません。';
        }
        $list = [];
        foreach (preg_split('/[\s,、]+/u', $ips) ?: [] as $entry) {
            if ($entry === '') continue;
            if (!Gate::validEntry($entry)) { $errors[] = "IP の書き方が正しくありません: $entry"; continue; }
            $list[] = $entry;
        }
        $list = array_values(array_unique($list));
        if ($list && !Gate::ipAllowed($currentIp, $list)) {
            $errors[] = "今の IP（{$currentIp}）が含まれていません。このままだと保存した直後から開けなくなります。";
        }
        return [$user, $list, $errors];
    }

    /** フォームの確認用の値（設定ごと・パスワードを変えると変わる） */
    public static function token(array $access): string
    {
        return hash_hmac('sha256', 'settings|' . $access['password_hash'], $access['secret']);
    }

    /**
     * 同じサイトのフォームから送られたか（ほかのサイトに仕込まれた送信を断る）。
     * 今のブラウザが付ける Sec-Fetch-Site を先に見る。無ければ（古いブラウザ）Origin とホストを比べる。どちらも無ければ（ブラウザ以外）見ない。
     * Origin は Referrer-Policy が no-referrer だと "null" になる（フォームの送信でも）。index.php は same-origin にしている
     */
    public static function sameOrigin(array $server): bool
    {
        $site = (string)($server['HTTP_SEC_FETCH_SITE'] ?? '');
        if ($site !== '') return in_array($site, ['same-origin', 'none'], true);
        $origin = (string)($server['HTTP_ORIGIN'] ?? '');
        if ($origin === '') return true;
        $p = parse_url($origin);
        if (!is_array($p) || !isset($p['host'])) return false;
        $host = $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        return strcasecmp($host, (string)($server['HTTP_HOST'] ?? '')) === 0;
    }
}
