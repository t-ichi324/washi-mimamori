<?php
/**
 * テスト用の偽 /_health（php -S のルータ）。/<site>/_health に、$FAKE_DIR/<site>.json の中身を返す。
 * ファイルの "token" とヘッダ X-Health-Token が合わなければ 404。"http" があればそのステータス、"raw" があればその本文を返す。
 * ファイルが無ければ 500。受け取った since を $FAKE_DIR/<site>.since に書く。
 * Washi と同じく、上位一覧は最終発生が since より後のものだけにし、error・warning の件数はそこから数え直す。
 * "ignore_since": true なら絞らず、件数も書いたまま返す。/ping は呼ばれた回数を $FAKE_DIR/ping に書く。
 * /<site>/_health/logs は $FAKE_DIR/<site>.logs/ を Washi と同じ決まりで返す（フォルダが無ければ HEALTH_LOGS 無効として 404）。
 */
$dir = getenv('FAKE_DIR');
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/ping') { file_put_contents("$dir/ping", (string)((int)@file_get_contents("$dir/ping") + 1)); echo 'OK'; return; }   // 外部の死活監視のまね
if (preg_match('#^/([A-Za-z0-9_-]+)/_health/logs$#', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $m)) {
    $spec = json_decode((string)@file_get_contents("$dir/{$m[1]}.json"), true);
    $logs = "$dir/{$m[1]}.logs";
    if (!is_dir($logs) || ($_SERVER['HTTP_X_HEALTH_TOKEN'] ?? '') !== ($spec['token'] ?? null)) { http_response_code(404); return; }
    if (!isset($_GET['file'])) {
        $files = [];
        foreach (array_diff(scandir($logs), ['.', '..']) as $n) $files[] = ['name' => $n, 'size' => filesize("$logs/$n"), 'mtime' => date('Y-m-d H:i:s', filemtime("$logs/$n"))];
        header('Content-Type: application/json');
        echo json_encode(['files' => $files]);
        return;
    }
    $path = "$logs/" . basename($_GET['file']);
    if (!is_file($path) || !ctype_digit($_GET['offset'] ?? '0')) { http_response_code(404); return; }
    $size = filesize($path);
    $offset = min((int)($_GET['offset'] ?? 0), $size);
    $data = (string)file_get_contents($path, false, null, $offset, 262144);
    $cut = strrpos($data, "\n");
    $data = $cut !== false ? substr($data, 0, $cut + 1) : (strlen($data) < 262144 ? '' : $data);
    header("X-Log-Size: $size");
    header('X-Log-Next: ' . ($offset + strlen($data)));
    echo $data;
    return;
}
if (!preg_match('#^/([A-Za-z0-9_-]+)/_health$#', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $m)) { http_response_code(404); return; }
$file = "$dir/{$m[1]}.json";
if (!is_file($file)) { http_response_code(500); return; }
$spec = json_decode(file_get_contents($file), true);
file_put_contents("$dir/{$m[1]}.since", $_GET['since'] ?? '');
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
