<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$jsonPath = __DIR__ . '/../data/rekap.json';
if (!file_exists($jsonPath)) {
    http_response_code(404);
    echo json_encode([
        'error' => 'Data rekap belum tersedia. Jalankan checker/check_drive.py terlebih dahulu.',
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

echo file_get_contents($jsonPath);
