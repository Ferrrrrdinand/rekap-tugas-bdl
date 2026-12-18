<?php
declare(strict_types=1);

/**
 * Export rekap tugas to Excel (.xlsx).
 * - Serves pre-generated data/rekap.xlsx when no filter is active and file exists.
 * - Falls back to a pure-PHP ZipArchive OpenXML (.xlsx) generator when filtered or when rekap.xlsx is absent.
 */

require_once __DIR__ . '/drive_live.php';

$xlsxPath = __DIR__ . '/../data/rekap.xlsx';
$statusFilter = isset($_GET['status']) ? trim((string) $_GET['status']) : '';

// If live Drive API key is configured, generate fresh Excel from live data;
// otherwise serve pre-generated rekap.xlsx when unfiltered.
$hasLiveKey = trim((string) (getenv('GOOGLE_API_KEY') ?: '')) !== '';
if (!$hasLiveKey && $statusFilter === '' && file_exists($xlsxPath)) {
    $filename = 'rekap_tugas_bdl_' . date('Ymd_His') . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($xlsxPath));
    header('Cache-Control: no-store, max-age=0');
    readfile($xlsxPath);
    exit;
}

$data = getRekapPayload(false);
if ($data === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Data rekap belum tersedia.';
    exit;
}

$groups = $data['groups'] ?? [];
if ($statusFilter !== '' && in_array($statusFilter, ['Lengkap', 'Sebagian', 'Belum'], true)) {
    $groups = array_values(array_filter(
        $groups,
        static fn(array $g): bool => ($g['status'] ?? '') === $statusFilter
    ));
}

$catalog = $data['taskCatalog'] ?? [];

function xmlEscape(string $value): string
{
    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function colLetter(int $index): string
{
    $letter = '';
    while ($index > 0) {
        $mod = ($index - 1) % 26;
        $letter = chr(65 + $mod) . $letter;
        $index = intdiv($index - 1, 26);
    }
    return $letter;
}

function buildSheetXml(array $rows): string
{
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetData>';

    foreach ($rows as $rIdx => $row) {
        $rNum = $rIdx + 1;
        $xml .= '<row r="' . $rNum . '">';
        foreach ($row as $cIdx => $val) {
            $ref = colLetter($cIdx + 1) . $rNum;
            if (is_int($val) || is_float($val)) {
                $xml .= '<c r="' . $ref . '"><v>' . $val . '</v></c>';
            } else {
                $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . xmlEscape((string) $val) . '</t></is></c>';
            }
        }
        $xml .= '</row>';
    }

    $xml .= '</sheetData></worksheet>';
    return $xml;
}

// Sheet 1: Ringkasan
$summaryRows = [
    ['Rekap Pengumpulan Tugas - ' . ($data['meta']['folderName'] ?? 'Google Drive')],
    ['Terakhir dicek: ' . ($data['meta']['lastCheckedDisplay'] ?? '-') . ' | Deadline: ' . ($data['meta']['deadlineDisplay'] ?? '19 Des 2026, 15:00:00 WIB')],
    [],
    ['No', 'Kelompok', 'Tugas Selesai', 'Total Tugas', 'Persentase (%)', 'Total File', 'Status', 'Keterlambatan', 'Link Folder'],
];
foreach ($groups as $i => $g) {
    $lateNote = !empty($g['hasLate']) ? 'Terlambat (' . (int) ($g['lateTasks'] ?? 0) . ' tugas)' : 'Tepat Waktu';
    $summaryRows[] = [
        $i + 1,
        $g['name'] ?? '',
        (int) ($g['completedTasks'] ?? 0),
        (int) ($g['totalTasks'] ?? 0),
        (float) ($g['completionPct'] ?? 0),
        (int) ($g['totalFiles'] ?? 0),
        $g['status'] ?? '',
        $lateNote,
        $g['webViewLink'] ?? '',
    ];
}

// Sheet 2: Matriks
$matHeader = ['Kelompok'];
foreach ($catalog as $cat) {
    $matHeader[] = $cat['shortLabel'] ?? ('M' . ($cat['week'] ?? ''));
}
$matHeader[] = 'Selesai';
$matHeader[] = 'Status';

$matrixRows = [$matHeader];
foreach ($groups as $g) {
    $row = [$g['name'] ?? ''];
    foreach ($g['tasks'] ?? [] as $t) {
        $lateSuffix = !empty($t['hasLate']) ? ' [TERLAMBAT]' : '';
        if (!empty($t['isIndividual']) && isset($t['membersTotal']) && (int) $t['membersTotal'] > 0) {
            $base = !empty($t['done'])
                ? 'SUDAH (' . (int) ($t['membersDone'] ?? 0) . '/' . (int) $t['membersTotal'] . ')'
                : (!empty($t['partial'])
                    ? 'SEBAGIAN (' . (int) ($t['membersDone'] ?? 0) . '/' . (int) $t['membersTotal'] . ')'
                    : 'BELUM (0/' . (int) $t['membersTotal'] . ')');
            $row[] = $base . $lateSuffix;
        } else {
            $row[] = (!empty($t['done']) ? 'SUDAH' : 'BELUM') . $lateSuffix;
        }
    }
    $row[] = ($g['completedTasks'] ?? 0) . '/' . ($g['totalTasks'] ?? 0);
    $row[] = $g['status'] ?? '';
    $matrixRows[] = $row;
}

// Sheet 3: Checklist Per Mahasiswa (M1 Individu + M2-M16 Kelompok) & Google Scholar
$memberHeader = ['No', 'Kelompok', 'Nama Anggota', 'NPM', 'Google Scholar'];
foreach ($catalog as $cat) {
    $w = (int) ($cat['week'] ?? 0);
    $memberHeader[] = $w === 1 ? 'M1 (Individu)' : ('M' . $w);
}
$memberHeader[] = 'Selesai';
$memberHeader[] = 'Status';
$memberHeader[] = 'Keterlambatan';

$memberRows = [$memberHeader];
foreach ($data['members'] ?? [] as $m) {
    $mRow = [
        (int) ($m['no'] ?? 0),
        $m['kelompok'] !== null ? 'Kelompok ' . $m['kelompok'] : 'Belum Ada Kelompok',
        $m['nama'] ?? '',
        $m['npm'] ?? '',
        $m['scholar'] ?? '',
    ];
    $tasksDone = $m['tasksDone'] ?? [];
    foreach ($catalog as $cat) {
        $w = (int) ($cat['week'] ?? 0);
        $mRow[] = !empty($tasksDone[$w]) ? 'SUDAH' : 'BELUM';
    }
    $mRow[] = ($m['completedTasks'] ?? 0) . '/' . ($m['totalTasks'] ?? count($catalog));
    $mRow[] = $m['status'] ?? 'Belum';
    $mRow[] = !empty($m['hasLate']) ? 'Terlambat' : 'Tepat Waktu';
    $memberRows[] = $mRow;
}

// Sheet 4: Upload Paper (Link Upload, Link Dokumentasi, File Paper)
$paperRows = [
    ['No', 'Kelompok', '1. Link Upload Website', '2. Link Dokumentasi Upload', '3. File Paper', 'Item Terpenuhi', 'Status', 'Keterlambatan', 'Link Folder'],
];
foreach ($groups as $i => $g) {
    $ps = $g['paperSubmission'] ?? [];
    $paperRows[] = [
        $i + 1,
        $g['name'] ?? '',
        !empty($ps['hasLinkUpload']) ? 'SUDAH' : 'BELUM',
        !empty($ps['hasLinkDocs']) ? 'SUDAH' : 'BELUM',
        !empty($ps['hasFilePaper']) ? 'SUDAH' : 'BELUM',
        ((int) ($ps['itemsDone'] ?? 0)) . '/3',
        $ps['status'] ?? 'Belum',
        !empty($ps['hasLate']) ? 'Terlambat' : 'Tepat Waktu',
        $ps['webViewLink'] ?? ($g['webViewLink'] ?? ''),
    ];
}

$tmpFile = tempnam(sys_get_temp_dir(), 'rekap_xlsx_');
$zip = new ZipArchive();
if ($zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
    http_response_code(500);
    echo 'Gagal membuat file Excel.';
    exit;
}

$zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
    . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
    . '<Default Extension="xml" ContentType="application/xml"/>'
    . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
    . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
    . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
    . '<Override PartName="/xl/worksheets/sheet3.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
    . '<Override PartName="/xl/worksheets/sheet4.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
    . '</Types>');

$zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
    . '</Relationships>');

$zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
    . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
    . '<sheets>'
    . '<sheet name="Ringkasan Kelompok" sheetId="1" r:id="rId1"/>'
    . '<sheet name="Matriks Tugas" sheetId="2" r:id="rId2"/>'
    . '<sheet name="Anggota &amp; Scholar" sheetId="3" r:id="rId3"/>'
    . '<sheet name="Upload Paper" sheetId="4" r:id="rId4"/>'
    . '</sheets></workbook>');

$zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
    . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
    . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet3.xml"/>'
    . '<Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet4.xml"/>'
    . '</Relationships>');

$zip->addFromString('xl/worksheets/sheet1.xml', buildSheetXml($summaryRows));
$zip->addFromString('xl/worksheets/sheet2.xml', buildSheetXml($matrixRows));
$zip->addFromString('xl/worksheets/sheet3.xml', buildSheetXml($memberRows));
$zip->addFromString('xl/worksheets/sheet4.xml', buildSheetXml($paperRows));
$zip->close();

$suffix = $statusFilter !== '' ? '_' . strtolower($statusFilter) : '';
$filename = 'rekap_tugas_bdl' . $suffix . '_' . date('Ymd_His') . '.xlsx';

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . filesize($tmpFile));
header('Cache-Control: no-store, max-age=0');
readfile($tmpFile);
@unlink($tmpFile);
