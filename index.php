<?php
declare(strict_types=1);

require __DIR__ . '/merge.php';

const CACHE_TTL = 30;

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rtrim($path, '/');
if ($path === '') {
    $path = '/';
}

function send_json(int $status, string $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('Access-Control-Allow-Origin: *');
    header('Content-Length: ' . strlen($body));
    echo $body;
}

function cached_result(): string
{
    $cacheFile = sys_get_temp_dir() . '/ooobs_result.json';
    if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < CACHE_TTL) {
        $cached = file_get_contents($cacheFile);
        if ($cached !== false && $cached !== '') {
            return $cached;
        }
    }
    $lock = fopen($cacheFile . '.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < CACHE_TTL) {
            $cached = file_get_contents($cacheFile);
            if ($cached !== false && $cached !== '') {
                return $cached;
            }
        }
        $json = json_encode(
            build_result(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );
        if ($json === false) {
            throw new RuntimeException('json_encode failed');
        }
        file_put_contents($cacheFile, $json);
        return $json;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

if ($path === '/' || $path === '/api/result' || $path === '/result' || $path === '/clients') {
    try {
        send_json(200, cached_result());
    } catch (Throwable $e) {
        send_json(502, json_encode(['error' => 'upstream_failed', 'detail' => $e->getMessage()]));
    }
    return;
}

if ($path === '/health') {
    send_json(200, '{"ok":true}');
    return;
}

if ($path === '/ui') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/ui.html');
    return;
}

if ($path === '/app.js') {
    header('Content-Type: application/javascript; charset=utf-8');
    readfile(__DIR__ . '/app.js');
    return;
}

send_json(404, '{"error":"not_found"}');
