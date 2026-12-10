<?php
/**
 * テスト用の偽 /_health（php -S のルータ）。/<site>/_health に、$FAKE_DIR/<site>.json の中身を返す。
 * ファイルの "token" とヘッダ X-Health-Token が合わなければ 404。"http" があればそのステータス、"raw" があればその本文を返す。
 * ファイルが無ければ 500。受け取った since・hours を $FAKE_DIR/<site>.since・.hours に書く。
 * Washi と同じく、上位一覧は最終発生が since より後のものだけにし、error・warning の件数はそこから数え直す。
 * "ignore_since": true なら絞らない（since を知らない古い Washi のまね）。/ping は呼ばれた回数を $FAKE_DIR/ping に書く。
 */
$dir = getenv('FAKE_DIR');
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/ping') { file_put_contents("$dir/ping", (string)((int)@file_get_contents("$dir/ping") + 1)); echo 'OK'; return; }   // 外部の死活監視のまね
if (!preg_match('#^/([A-Za-z0-9_-]+)/_health$#', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $m)) { http_response_code(404); return; }
$file = "$dir/{$m[1]}.json";
if (!is_file($file)) { http_response_code(500); return; }
$spec = json_decode(file_get_contents($file), true);
file_put_contents("$dir/{$m[1]}.since", $_GET['since'] ?? '');
file_put_contents("$dir/{$m[1]}.hours", $_GET['hours'] ?? '');
if (($_SERVER['HTTP_X_HEALTH_TOKEN'] ?? '') !== $spec['token']) { http_response_code(404); echo 'Not Found'; return; }
http_response_code($spec['http'] ?? 200);
header('Content-Type: application/json');
$body = $spec['body'] ?? [];
if (isset($body['log']['top']) && empty($spec['ignore_since']) && isset($_GET['since'])) {
    $body['log']['top'] = array_values(array_filter($body['log']['top'], fn($g) => $g['last'] > $_GET['since']));
    foreach (['error', 'warning'] as $level) {
        $body['log'][$level] = array_sum(array_map(fn($g) => $g['level'] === $level ? $g['count'] : 0, $body['log']['top']));
    }
}
echo $spec['raw'] ?? json_encode($body, JSON_UNESCAPED_UNICODE);
