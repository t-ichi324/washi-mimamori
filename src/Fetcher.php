<?php
declare(strict_types=1);

namespace Mimamori;

/**
 * 各サイトの /_health を同時に取りに行く（curl_multi。サイトが増えても待ち時間はほぼ 1 サイト分）。
 * トークンはヘッダ X-Health-Token で送る（URL に載せない）。リダイレクトは追わない（ログイン画面などへの転送は設定ミス）。
 * 期間は ?since=（その時刻より後）。since を知らない古い Washi のために、同じ期間を覆う ?hours= も付ける（多めに返るので受け側で絞る）。
 * https のサイトは、ついでに SSL 証明書の期限（cert_expires。UNIX 時刻）も取る。
 */
final class Fetcher
{
    public const VERSION = 1;

    /**
     * @param array<string, array> $sites Config の sites
     * @param array<string, string> $since サイトごとの開始（Y-m-d H:i:s。これより後を取る）
     * @return array<string, array{ok: bool, code: int, data: ?array, error: string, ms: int, cert_expires: ?int}>
     */
    public static function fetchAll(array $sites, array $since, int $timeout, ?int $now = null): array
    {
        $now ??= time();
        $multi = curl_multi_init();
        $handles = [];
        foreach ($sites as $key => $site) {
            $from = $since[$key] ?? date('Y-m-d H:i:s', $now - 86400);
            $hours = max(1, min(168, (int)ceil(($now - (int)strtotime($from)) / 3600)));
            $ch = curl_init($site['url'] . '/_health?' . http_build_query(['since' => $from, 'hours' => $hours], '', '&', PHP_QUERY_RFC3986));
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => ['X-Health-Token: ' . $site['token'], 'Accept: application/json'],
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_USERAGENT      => 'washi-mimamori',
                CURLOPT_CERTINFO       => str_starts_with($site['url'], 'https:'),
            ]);
            curl_multi_add_handle($multi, $ch);
            $handles[$key] = $ch;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) curl_multi_select($multi, 1.0);
        } while ($running && $status === CURLM_OK);
        // 接続の失敗の理由（curl_multi では curl_error() が空のことがあるので、終わった知らせから読む）
        $codes = [];
        while ($info = curl_multi_info_read($multi)) $codes[spl_object_id($info['handle'])] = $info['result'];

        $results = [];
        foreach ($handles as $key => $ch) {
            $body = (string)curl_multi_getcontent($ch);
            $results[$key] = self::interpret(
                (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                $body,
                curl_error($ch) ?: (($code = $codes[spl_object_id($ch)] ?? CURLE_OK) !== CURLE_OK ? curl_strerror($code) : ''),
                (int)round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000),
            ) + ['cert_expires' => self::certExpires(curl_getinfo($ch, CURLINFO_CERTINFO))];
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);
        return $results;
    }

    /** curl の CERTINFO から、サイトの証明書（先頭）の期限。取れなければ null */
    public static function certExpires(mixed $certinfo): ?int
    {
        $expire = is_array($certinfo) ? ($certinfo[0]['Expire date'] ?? null) : null;
        $t = is_string($expire) ? strtotime($expire) : false;
        return $t === false ? null : $t;
    }

    /** 外部の死活監視に「動いた」と知らせる（GET）。失敗は理由を返す（監視は止めない） */
    public static function ping(string $url, int $timeout): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(5, $timeout), CURLOPT_USERAGENT => 'washi-mimamori']);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($error !== '') return "接続できません（{$error}）";
        return $code >= 200 && $code < 300 ? null : "HTTP $code";
    }

    /** 応答を確かめる。使えない応答は ok: false と理由 */
    public static function interpret(int $code, string $body, string $curlError, int $ms): array
    {
        $fail = fn(string $error) => ['ok' => false, 'code' => $code, 'data' => null, 'error' => $error, 'ms' => $ms];
        if ($curlError !== '') return $fail("接続できません（{$curlError}）");
        if ($code === 404) return $fail('HTTP 404（URL・トークン・HEALTH_IPS を確認してください）');
        if ($code !== 200) return $fail("HTTP $code");
        $data = json_decode($body, true);
        if (!is_array($data)) return $fail('JSON ではない応答です');
        if (($data['v'] ?? null) !== self::VERSION) return $fail('形式の版が違います（v=' . json_encode($data['v'] ?? null) . '）');
        if (!in_array($data['status'] ?? null, ['ok', 'warn', 'error'], true)) return $fail('status が読めません');
        return ['ok' => true, 'code' => $code, 'data' => $data, 'error' => '', 'ms' => $ms];
    }
}
