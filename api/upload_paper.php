<?php
declare(strict_types=1);

require_once __DIR__ . '/drive_live.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Metode harus POST.']);
    exit;
}

function base64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function getServiceAccountAccessToken(array $sa): ?string
{
    $now = time();
    $header = base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claims = base64UrlEncode(json_encode([
        'iss' => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/drive',
        'aud' => 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600,
    ]));
    $signingInput = $header . '.' . $claims;

    $signature = '';
    if (!openssl_sign($signingInput, $signature, $sa['private_key'], OPENSSL_ALGO_SHA256)) {
        return null;
    }
    $jwt = $signingInput . '.' . base64UrlEncode($signature);

    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]),
        CURLOPT_TIMEOUT => 15,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $code < 200 || $code >= 300) {
        return null;
    }
    $decoded = json_decode($resp, true);
    return $decoded['access_token'] ?? null;
}

function driveApiRequest(string $method, string $url, string $token, ?string $body = null, array $headers = []): ?array
{
    $ch = curl_init($url);
    $allHeaders = array_merge(['Authorization: Bearer ' . $token], $headers);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $allHeaders,
        CURLOPT_TIMEOUT => 25,
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $code < 200 || $code >= 300) {
        return ['_error' => true, '_code' => $code, '_body' => $resp];
    }
    $decoded = json_decode($resp, true);
    return is_array($decoded) ? $decoded : [];
}

function driveUploadMultipart(string $token, string $parentId, string $fileName, string $mimeType, string $content): ?array
{
    $boundary = 'fernova_' . bin2hex(random_bytes(8));
    $metaJson = json_encode([
        'name' => $fileName,
        'parents' => [$parentId],
    ], JSON_UNESCAPED_UNICODE);

    $body = "--{$boundary}\r\n"
        . "Content-Type: application/json; charset=UTF-8\r\n\r\n"
        . $metaJson . "\r\n"
        . "--{$boundary}\r\n"
        . "Content-Type: {$mimeType}\r\n\r\n"
        . $content . "\r\n"
        . "--{$boundary}--";

    $url = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&supportsAllDrives=true&fields=id,name,webViewLink';
    return driveApiRequest('POST', $url, $token, $body, [
        "Content-Type: multipart/related; boundary={$boundary}",
        'Content-Length: ' . strlen($body),
    ]);
}

$saJsonRaw = trim((string) (getenv('GOOGLE_SERVICE_ACCOUNT_JSON') ?: ''));
if ($saJsonRaw === '') {
    http_response_code(503);
    echo json_encode([
        'ok' => false,
        'error' => 'Upload langsung belum dikonfigurasi (GOOGLE_SERVICE_ACCOUNT_JSON belum diset di server).',
    ]);
    exit;
}

$sa = json_decode($saJsonRaw, true);
if (!is_array($sa) || empty($sa['client_email']) || empty($sa['private_key'])) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Format GOOGLE_SERVICE_ACCOUNT_JSON tidak valid.']);
    exit;
}

$kelompok = (int) ($_POST['kelompok'] ?? 0);
$linkUpload = trim((string) ($_POST['link_upload'] ?? ''));
$linkDocs = trim((string) ($_POST['link_docs'] ?? ''));

if ($kelompok < 1 || $kelompok > 12) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Pilih Kelompok 1 sampai 12.']);
    exit;
}
if (!filter_var($linkUpload, FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i', $linkUpload)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Link Upload Website tidak valid (harus diawali http:// atau https://).']);
    exit;
}
if (!filter_var($linkDocs, FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i', $linkDocs)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Link Dokumentasi tidak valid (harus diawali http:// atau https://).']);
    exit;
}

if (!isset($_FILES['paper_file']) || ($_FILES['paper_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'File Paper wajib dipilih dan berhasil diunggah.']);
    exit;
}

$fileTmp = $_FILES['paper_file']['tmp_name'];
$fileName = basename((string) $_FILES['paper_file']['name']);
$fileSize = (int) ($_FILES['paper_file']['size'] ?? 0);
$ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

if (!in_array($ext, ['pdf', 'doc', 'docx'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Format File Paper harus PDF, DOC, atau DOCX.']);
    exit;
}
if ($fileSize <= 0 || $fileSize > 4 * 1024 * 1024) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Ukuran File Paper maksimal 4 MB.']);
    exit;
}

$token = getServiceAccountAccessToken($sa);
if ($token === null) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Gagal autentikasi ke Google Drive API.']);
    exit;
}

$rootFolderId = trim((string) (getenv('DRIVE_FOLDER_ID') ?: DEFAULT_DRIVE_FOLDER_ID));
$groupNameTarget = 'Kelompok ' . $kelompok;

// 1. Find Kelompok folder
$qGroup = urlencode("'{$rootFolderId}' in parents and mimeType = '" . DRIVE_FOLDER_MIME . "' and name = '{$groupNameTarget}' and trashed = false");
$groupRes = driveApiRequest('GET', "https://www.googleapis.com/drive/v3/files?q={$qGroup}&fields=files(id,name)&supportsAllDrives=true&includeItemsFromAllDrives=true", $token);
$groupFolderId = $groupRes['files'][0]['id'] ?? null;

if (!$groupFolderId) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => "Folder '{$groupNameTarget}' tidak ditemukan di Google Drive."]);
    exit;
}

// 2. Find or create 'Upload Paper' subfolder inside Kelompok folder
$qSub = urlencode("'{$groupFolderId}' in parents and mimeType = '" . DRIVE_FOLDER_MIME . "' and trashed = false");
$subRes = driveApiRequest('GET', "https://www.googleapis.com/drive/v3/files?q={$qSub}&fields=files(id,name)&supportsAllDrives=true&includeItemsFromAllDrives=true", $token);
$paperFolderId = null;

foreach ($subRes['files'] ?? [] as $sf) {
    $sName = (string) ($sf['name'] ?? '');
    if (preg_match('/upload\s*paper|link\s*paper|minggu(?:\s+ke)?\s*17/i', $sName)
        || (stripos($sName, 'paper') !== false && stripos($sName, 'jurnal') === false && !preg_match('/minggu(?:\s+ke)?\s*9\b/i', $sName))) {
        $paperFolderId = $sf['id'];
        break;
    }
}

if (!$paperFolderId) {
    $createBody = json_encode([
        'name' => 'Upload Paper',
        'mimeType' => DRIVE_FOLDER_MIME,
        'parents' => [$groupFolderId],
    ]);
    $created = driveApiRequest('POST', 'https://www.googleapis.com/drive/v3/files?supportsAllDrives=true&fields=id,name', $token, $createBody, [
        'Content-Type: application/json; charset=UTF-8',
    ]);
    if (!empty($created['_error']) || empty($created['id'])) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Gagal membuat folder Upload Paper di Drive. Pastikan Service Account sudah diberi akses Editor.']);
        exit;
    }
    $paperFolderId = $created['id'];
}

$tz = new DateTimeZone('Asia/Jakarta');
$nowStr = (new DateTimeImmutable('now', $tz))->format('d M Y, H:i:s') . ' WIB';

// 3. Upload 3 items to Drive
$safePaperName = preg_replace('/[^a-zA-Z0-9._\- ]+/', '_', $fileName);
$paperContent = (string) file_get_contents($fileTmp);
$paperMime = $ext === 'pdf' ? 'application/pdf' : 'application/octet-stream';

$u1 = driveUploadMultipart(
    $token,
    $paperFolderId,
    "1_Link_Upload_Paper_Kelompok_{$kelompok}.txt",
    'text/plain; charset=UTF-8',
    "Kelompok: {$groupNameTarget}\nWaktu Upload: {$nowStr}\nLink Website Tempat Upload Paper:\n{$linkUpload}\n"
);
$u2 = driveUploadMultipart(
    $token,
    $paperFolderId,
    "2_Link_Dokumentasi_Upload_Kelompok_{$kelompok}.txt",
    'text/plain; charset=UTF-8',
    "Kelompok: {$groupNameTarget}\nWaktu Upload: {$nowStr}\nLink Dokumentasi Sudah Upload:\n{$linkDocs}\n"
);
$u3 = driveUploadMultipart(
    $token,
    $paperFolderId,
    "3_File_Paper_Kelompok_{$kelompok}_{$safePaperName}",
    $paperMime,
    $paperContent
);

if (!empty($u1['_error']) || !empty($u2['_error']) || !empty($u3['_error'])) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => 'Sebagian file gagal diunggah ke Google Drive. Pastikan Service Account memiliki akses Editor pada folder Drive.',
    ]);
    exit;
}

// Clear live cache so dashboard updates immediately
@unlink(LIVE_CACHE_FILE);

echo json_encode([
    'ok' => true,
    'message' => "Berhasil mengunggah 3 item Upload Paper untuk {$groupNameTarget} ke Google Drive!",
    'group' => $groupNameTarget,
    'uploadedAt' => $nowStr,
    'files' => [
        $u1['name'] ?? '',
        $u2['name'] ?? '',
        $u3['name'] ?? '',
    ],
], JSON_UNESCAPED_UNICODE);
