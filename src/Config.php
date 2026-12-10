<?php
declare(strict_types=1);

namespace Mimamori;

/**
 * config.php を読み、既定値で埋めて形を確かめる。
 * 場所はプロジェクト直下の config.php（環境変数 MIMAMORI_CONFIG で差し替え可。テスト用）。
 */
final class Config
{
    private const DEFAULTS = [
        'sites'             => [],
        'mail_to'           => [],
        'mail_from'         => '',
        'mail_from_name'    => 'washi-mimamori',   // 差出人の名前
        'mail_driver'       => 'mail',     // mail: mail() で送る（washi/mail と同じ送り方） / log: storage/mail.log に書くだけ（確認用）
        'mail_subject_prefix' => '[mimamori]', // 件名の頭。空なら付けない
        'mail_signature'    => 'washi-mimamori', // 本文の末尾（-- の下）。改行で複数行。site_url はその下に付く
        'warn_limit'        => 50,         // その日の定期確認で取れた警告の合計がこれ以上でメール（1 日 1 通）。0 で通知しない
        'down_after'        => 2,          // 応答なしがこの回数続いたらメール
        'daily_report_hour' => 8,          // この時刻以降の最初の定期確認で日次の報告を送る。null で送らない
        'screen_hours'      => 24,         // 画面に出す件数の期間（直近 N 時間。1〜168）
        'timeout'           => 10,         // 1 サイトの取得の上限（秒）
        // 以前の版の画面の入口。今は storage/access.json（Access）。書いてあれば最初に読んだときにそちらへ移す
        'allow_ips'         => [],
        'user'              => '',
        'password_hash'     => '',
        'keep_days'         => 90,         // 確認結果・警告の記録・送信履歴を残す日数
        'site_url'          => '',         // メールに載せる画面の URL
        'cert_warn_days'    => 14,         // https のサイトの SSL 証明書の残りがこの日数以下でエラー（1 日 1 通）。0 で見ない
        'heartbeat_url'     => '',         // 定期確認が終わるたびに GET する URL（外部の死活監視。監視サイト自体が止まったら外から知らせてもらう）
        'timezone'          => 'Asia/Tokyo',
        'storage'           => '',         // 空ならプロジェクト直下の storage/
    ];

    public static function load(?string $path = null): array
    {
        $root = dirname(__DIR__);
        $path ??= getenv('MIMAMORI_CONFIG') ?: "$root/config.php";
        if (!is_file($path)) {
            throw new \RuntimeException('config.php がありません。config.example.php をコピーして作ってください。');
        }
        $raw = require $path;
        if (!is_array($raw)) throw new \RuntimeException('config.php は配列を return してください。');

        $config = $raw + self::DEFAULTS;
        $config['storage'] = $config['storage'] !== '' ? rtrim($config['storage'], '/') : "$root/storage";
        if (!is_dir($config['storage']) && !@mkdir($config['storage'], 0775, true)) {
            throw new \RuntimeException("storage を作れません: {$config['storage']}");
        }
        date_default_timezone_set((string)$config['timezone']);
        $config['screen_hours'] = max(1, min(Monitor::MAX_DAYS * 24, (int)$config['screen_hours']));

        $sites = [];
        foreach ((array)$config['sites'] as $key => $site) {
            if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]+$/', $key)) {
                throw new \RuntimeException("sites のキーは英数字・_・- で書いてください: $key");
            }
            if (empty($site['url']) || empty($site['token'])) {
                throw new \RuntimeException("sites.$key に url と token を書いてください。");
            }
            $sites[$key] = [
                'key'        => $key,
                'name'       => (string)($site['name'] ?? $key),
                'url'        => rtrim((string)$site['url'], '/'),
                'token'      => (string)$site['token'],
                'warn_limit' => (int)($site['warn_limit'] ?? $config['warn_limit']),
                'notify'     => (bool)($site['notify'] ?? true),
                'ignore'     => array_values(array_filter(array_map(fn($fp) => trim((string)$fp), (array)($site['ignore'] ?? [])), 'strlen')),
            ];
        }
        $config['sites'] = $sites;
        $config['mail_to'] = array_values(array_filter(array_map('trim', (array)$config['mail_to']), 'strlen'));
        $config['cert_warn_days'] = max(0, (int)$config['cert_warn_days']);
        $config['heartbeat_url'] = trim((string)$config['heartbeat_url']);
        $config['allow_ips'] = array_values(array_filter(array_map('trim', (array)$config['allow_ips']), 'strlen'));
        return $config;
    }
}
