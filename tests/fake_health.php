<?php
/**
 * テスト用の偽 /_health（php -S のルータ）。/<site>/_health に、$FAKE_DIR/<site>.json の中身を返す。
 * ファイルの "token" とヘッダ X-Health-Token が合わなければ 404。"http" があればそのステータス、"raw" があればその本文を返す。
 * ファイルが無ければ 500。受け取った hours を $FAKE_DIR/<site>.hours に書く。
 */
$dir = getenv('FAKE_DIR');
if (!preg_match('#^/([A-Za-z0-9_-]+)/_health$#', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $m)) { http_response_code(404); return; }
$file = "$dir/{$m[1]}.json";
if (!is_file($file)) { http_response_code(500); return; }
$spec = json_decode(file_get_contents($file), true);
file_put_contents("$dir/{$m[1]}.hours", $_GET['hours'] ?? '');
if (($_SERVER['HTTP_X_HEALTH_TOKEN'] ?? '') !== $spec['token']) { http_response_code(404); echo 'Not Found'; return; }
http_response_code($spec['http'] ?? 200);
header('Content-Type: application/json');
echo $spec['raw'] ?? json_encode($spec['body'], JSON_UNESCAPED_UNICODE);
