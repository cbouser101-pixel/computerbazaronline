<?php
header('Content-Type: application/json');
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/automatic_calls.php';

$is_cli = PHP_SAPI === 'cli';
if (!$is_cli && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(array('success' => false, 'error' => 'POST required.'));
    exit;
}
if (!$db_connected || !$conn) {
    http_response_code(503);
    echo json_encode(array('success' => false, 'error' => 'Database is unavailable.'));
    exit;
}
$result = automatic_call_dispatch($conn, 3);
echo json_encode(array('success' => true, 'sent' => $result['sent'], 'waiting' => $result['waiting'], 'failed' => $result['failed']));
