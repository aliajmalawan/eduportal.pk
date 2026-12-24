<?php
/**
 * Tiny webhook receiver for tests/api/run.php (started with `php -S`).
 * Appends each request as one JSON line to $RECV_LOG and answers with the
 * HTTP status found in the $RECV_MODE file (default 200).
 */
$log = getenv('RECV_LOG');
$modeFile = getenv('RECV_MODE');
$mode = trim((string) @file_get_contents($modeFile));
if (strpos($mode, 'sleep:') === 0) {
    sleep((int) substr($mode, 6));   // simulate a hung endpoint
    $mode = '200';
}
$status = (int) $mode;
$status = $status >= 100 ? $status : 200;
$headers = [];
foreach ($_SERVER as $k => $v) {
    if (strpos($k, 'HTTP_X_EDUPORTAL') === 0 || $k === 'HTTP_USER_AGENT') {
        $headers[$k] = $v;
    }
}
file_put_contents($log, json_encode([
    'status_sent' => $status,
    'headers' => $headers,
    'body' => (string) file_get_contents('php://input'),
]) . "\n", FILE_APPEND | LOCK_EX);
if ($status >= 300 && $status < 400) {
    header('Location: http://127.0.0.1:' . ($_SERVER['SERVER_PORT'] ?? '80') . '/redirected-here');
}
http_response_code($status);
echo 'ok';
