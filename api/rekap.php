<?php
declare(strict_types=1);

require_once __DIR__ . '/drive_live.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$force = isset($_GET['force']) && $_GET['force'] === '1';
$payload = getRekapPayload($force);

if ($payload === null) {
    http_response_code(404);
    echo json_encode([
        'error' => 'Data rekap belum tersedia.',
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

echo json_encode($payload, JSON_UNESCAPED_UNICODE);
