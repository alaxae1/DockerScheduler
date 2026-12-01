<?php
/**
 * Jedyny endpoint JSON wtyczki. Uwierzytelnienie: sesja webGUI Unraid (nginx auth_request).
 * CSRF: każdy POST jest weryfikowany globalnie przez local_prepend.php (nagłówek X-CSRF-Token / pole csrf_token),
 * zanim ten plik się wykona.
 */
declare(strict_types=1);
require_once __DIR__ . '/include/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Wymagane POST']);
    exit;
}
$raw = file_get_contents('php://input', false, null, 0, 2097152);
$in = json_decode((string)$raw, true);
if (!is_array($in)) $in = $_POST;
$action = is_string($in['action'] ?? null) ? $in['action'] : '';
set_time_limit(0);
$res = DS\Api::handle($action, $in);
if (isset($res['code']) && $res['code'] >= 400) http_response_code((int)$res['code']);
echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
