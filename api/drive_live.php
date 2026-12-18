<?php
declare(strict_types=1);

const DRIVE_FOLDER_MIME = 'application/vnd.google-apps.folder';
const DEFAULT_DRIVE_FOLDER_ID = '1UpE5wK7oqFoUahACyeK4oy0WTMeCa-p8';
const MEMBERS_SHEET_CSV_URL = 'https://docs.google.com/spreadsheets/d/1SQl80dggK9bG4fnfzfxFel5_k56zCO28-Zp3evK5TsY/export?format=csv&gid=0';
const LIVE_CACHE_FILE = '/tmp/rekap_live_cache_v2.json';
const MEMBERS_CACHE_FILE = '/tmp/rekap_members_cache_v5.json';
const LIVE_CACHE_TTL_SECONDS = 15;
const MEMBERS_CACHE_TTL_SECONDS = 60;
const DEFAULT_DEADLINE_ISO = '2026-12-19T10:00:00+07:00';
const DEADLINE_DISPLAY = '19 Des 2026, 10:00:00 WIB';

function driveNaturalSort(array &$items, string $key = 'name'): void
{
    usort($items, static fn(array $a, array $b): int => strnatcasecmp((string) ($a[$key] ?? ''), (string) ($b[$key] ?? '')));
}

function driveExtractWeek(string $name): ?int
{
    if (preg_match('/minggu(?:\s+ke)?\s*(\d+)/i', $name, $m)) {
        return (int) $m[1];
    }
    return null;
}

function driveExtractGroup(string $name): ?int
{
    if (preg_match('/kelompok\s*(\d+)/i', $name, $m)) {
        return (int) $m[1];
    }
    return null;
}

function driveFormatSize($bytes): string
{
    if ($bytes === null || $bytes === '' || (int) $bytes <= 0) {
        return '-';
    }
    $num = (float) $bytes;
    foreach (['B', 'KB', 'MB', 'GB'] as $unit) {
        if ($num < 1024) {
            return $unit === 'B' ? sprintf('%.0f %s', $num, $unit) : sprintf('%.1f %s', $num, $unit);
        }
        $num /= 1024;
    }
    return sprintf('%.1f TB', $num);
}

function driveHttpGetJson(string $url): ?array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $code < 200 || $code >= 300) {
        return null;
    }
    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}

function driveMultiGetChildren(array $folderIds, string $apiKey): array
{
    $results = [];
    if (empty($folderIds)) {
        return $results;
    }

    $chunks = array_chunk($folderIds, 40);
    foreach ($chunks as $chunk) {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($chunk as $fid) {
            $q = urlencode("'{$fid}' in parents and trashed = false");
            $fields = urlencode('files(id,name,mimeType,size,modifiedTime,webViewLink)');
            $url = "https://www.googleapis.com/drive/v3/files?q={$q}&fields={$fields}&pageSize=1000&supportsAllDrives=true&includeItemsFromAllDrives=true&key=" . urlencode($apiKey);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$fid] = $ch;
        }

        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 0.2);
            }
        } while ($active && $status === CURLM_OK);

        foreach ($handles as $fid => $ch) {
            $body = curl_multi_getcontent($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);

            if ($body !== false && $code >= 200 && $code < 300) {
                $decoded = json_decode($body, true);
                $results[$fid] = is_array($decoded['files'] ?? null) ? $decoded['files'] : [];
            } else {
                $results[$fid] = [];
            }
        }
        curl_multi_close($mh);
    }

    return $results;
}

function scanDriveLive(string $folderId, string $apiKey, int $minFiles = 1): ?array
{
    $rootUrl = "https://www.googleapis.com/drive/v3/files/" . urlencode($folderId)
        . "?fields=" . urlencode('id,name,webViewLink')
        . "&supportsAllDrives=true&key=" . urlencode($apiKey);
    $rootMeta = driveHttpGetJson($rootUrl);
    if ($rootMeta === null) {
        return null;
    }

    $rootChildrenMap = driveMultiGetChildren([$folderId], $apiKey);
    $groupFolders = array_values(array_filter(
        $rootChildrenMap[$folderId] ?? [],
        static fn(array $c): bool => ($c['mimeType'] ?? '') === DRIVE_FOLDER_MIME
    ));
    driveNaturalSort($groupFolders);

    $groupIds = array_map(static fn(array $g): string => (string) $g['id'], $groupFolders);
    $groupChildrenMap = driveMultiGetChildren($groupIds, $apiKey);

    $allTaskFolderIds = [];
    $groupTaskFolders = [];
    foreach ($groupFolders as $g) {
        $gId = (string) $g['id'];
        $tFolders = array_values(array_filter(
            $groupChildrenMap[$gId] ?? [],
            static fn(array $c): bool => ($c['mimeType'] ?? '') === DRIVE_FOLDER_MIME
        ));
        driveNaturalSort($tFolders);
        $groupTaskFolders[$gId] = $tFolders;
        foreach ($tFolders as $tf) {
            $allTaskFolderIds[] = (string) $tf['id'];
        }
    }

    $taskChildrenMap = driveMultiGetChildren($allTaskFolderIds, $apiKey);

    // Check for nested subfolders inside task folders (depth 1)
    $nestedFolderIds = [];
    foreach ($taskChildrenMap as $children) {
        foreach ($children as $item) {
            if (($item['mimeType'] ?? '') === DRIVE_FOLDER_MIME) {
                $nestedFolderIds[] = (string) $item['id'];
            }
        }
    }
    $nestedChildrenMap = driveMultiGetChildren($nestedFolderIds, $apiKey);

    $discoveredTasksByWeek = [];
    $rawGroups = [];

    foreach ($groupFolders as $g) {
        $gId = (string) $g['id'];
        $gName = (string) $g['name'];
        $tasksMap = [];
        $paperFolder = null;

        foreach ($groupTaskFolders[$gId] ?? [] as $tf) {
            $tId = (string) $tf['id'];
            $tName = (string) $tf['name'];
            $files = [];

            foreach ($taskChildrenMap[$tId] ?? [] as $item) {
                if (($item['mimeType'] ?? '') === DRIVE_FOLDER_MIME) {
                    $subPrefix = (string) $item['name'];
                    foreach ($nestedChildrenMap[(string) $item['id']] ?? [] as $subItem) {
                        if (($subItem['mimeType'] ?? '') !== DRIVE_FOLDER_MIME) {
                            $subItem['name'] = $subPrefix . '/' . ($subItem['name'] ?? '');
                            $files[] = $subItem;
                        }
                    }
                } else {
                    $files[] = $item;
                }
            }

            driveNaturalSort($files);
            $formattedFiles = array_map(static fn(array $f): array => [
                'id' => $f['id'] ?? null,
                'name' => $f['name'] ?? '',
                'mimeType' => $f['mimeType'] ?? '',
                'size' => isset($f['size']) ? (int) $f['size'] : 0,
                'sizeHuman' => driveFormatSize($f['size'] ?? null),
                'modifiedTime' => $f['modifiedTime'] ?? null,
                'webViewLink' => $f['webViewLink'] ?? null,
            ], $files);

            $isPaperSubfolder = (bool) preg_match('/upload\s*paper|link\s*paper|minggu(?:\s+ke)?\s*17/i', $tName)
                || (stripos($tName, 'paper') !== false && stripos($tName, 'jurnal') === false && !preg_match('/minggu(?:\s+ke)?\s*9\b/i', $tName));

            if ($isPaperSubfolder) {
                $paperFolder = [
                    'folderId' => $tId,
                    'name' => $tName,
                    'webViewLink' => $tf['webViewLink'] ?? "https://drive.google.com/drive/folders/{$tId}",
                    'fileCount' => count($formattedFiles),
                    'files' => $formattedFiles,
                ];
                continue;
            }

            $week = driveExtractWeek($tName);
            if ($week !== null) {
                if (!isset($discoveredTasksByWeek[$week])) {
                    $discoveredTasksByWeek[$week] = $tName;
                }
                $tasksMap[$week] = [
                    'week' => $week,
                    'name' => $tName,
                    'folderId' => $tId,
                    'webViewLink' => $tf['webViewLink'] ?? "https://drive.google.com/drive/folders/{$tId}",
                    'fileCount' => count($formattedFiles),
                    'done' => count($formattedFiles) >= $minFiles,
                    'files' => $formattedFiles,
                ];
            }
        }

        $rawGroups[] = [
            'name' => $gName,
            'number' => driveExtractGroup($gName),
            'folderId' => $gId,
            'webViewLink' => $g['webViewLink'] ?? "https://drive.google.com/drive/folders/{$gId}",
            'tasksMap' => $tasksMap,
            'paperFolder' => $paperFolder,
        ];
    }

    ksort($discoveredTasksByWeek);
    $taskCatalog = [];
    foreach ($discoveredTasksByWeek as $w => $tName) {
        $taskCatalog[] = [
            'week' => $w,
            'shortLabel' => 'M' . $w,
            'name' => $tName,
        ];
    }

    $groupsOutput = [];
    $lengkapCount = 0;
    $sebagianCount = 0;
    $belumCount = 0;
    $grandTotalFiles = 0;

    foreach ($rawGroups as $g) {
        $orderedTasks = [];
        $completed = 0;
        $totalFiles = 0;
        foreach ($taskCatalog as $cat) {
            $w = $cat['week'];
            if (isset($g['tasksMap'][$w])) {
                $t = $g['tasksMap'][$w];
            } else {
                $t = [
                    'week' => $w,
                    'name' => $cat['name'],
                    'folderId' => null,
                    'webViewLink' => $g['webViewLink'],
                    'fileCount' => 0,
                    'done' => false,
                    'files' => [],
                ];
            }
            if ($t['done']) {
                $completed++;
            }
            $totalFiles += $t['fileCount'];
            $orderedTasks[] = $t;
        }

        $totalTasks = count($taskCatalog);
        $pct = $totalTasks > 0 ? round(($completed / $totalTasks) * 100, 1) : 0.0;
        $status = ($totalTasks > 0 && $completed >= $totalTasks) ? 'Lengkap' : ($completed > 0 ? 'Sebagian' : 'Belum');
        if ($status === 'Lengkap') {
            $lengkapCount++;
        } elseif ($status === 'Sebagian') {
            $sebagianCount++;
        } else {
            $belumCount++;
        }
        $grandTotalFiles += $totalFiles;

        $groupsOutput[] = [
            'name' => $g['name'],
            'number' => $g['number'],
            'folderId' => $g['folderId'],
            'webViewLink' => $g['webViewLink'],
            'completedTasks' => $completed,
            'totalTasks' => $totalTasks,
            'completionPct' => $pct,
            'totalFiles' => $totalFiles,
            'status' => $status,
            'tasks' => $orderedTasks,
            'paperFolder' => $g['paperFolder'] ?? null,
        ];
    }

    $tz = new DateTimeZone('Asia/Jakarta');
    $now = new DateTimeImmutable('now', $tz);

    return [
        'meta' => [
            'folderId' => $folderId,
            'folderName' => $rootMeta['name'] ?? 'PENGUMPULAN SELURUH TUGAS',
            'folderUrl' => $rootMeta['webViewLink'] ?? "https://drive.google.com/drive/folders/{$folderId}",
            'lastCheckedIso' => $now->format(DATE_ATOM),
            'lastCheckedDisplay' => $now->format('d M Y, H:i:s') . ' WIB',
            'minFilesPerTask' => $minFiles,
            'isDemo' => false,
            'source' => 'live-drive-api',
        ],
        'summary' => [
            'totalGroups' => count($groupsOutput),
            'totalTasks' => count($taskCatalog),
            'lengkapCount' => $lengkapCount,
            'sebagianCount' => $sebagianCount,
            'belumCount' => $belumCount,
            'totalFiles' => $grandTotalFiles,
        ],
        'taskCatalog' => $taskCatalog,
        'groups' => $groupsOutput,
    ];
}

function cleanScholarUrl(string $raw): array
{
    $url = trim($raw);
    if ($url === '') {
        return ['url' => '', 'valid' => false, 'note' => 'Kosong'];
    }
    // Fix broken markdown link like url](url)
    if (preg_match('/^(https?:\/\/[^\s\]]+)/i', $url, $m)) {
        $url = $m[1];
    }
    // Fix common typo cholar.google -> scholar.google
    $url = preg_replace('/^https?:\/\/cholar\.google\./i', 'https://scholar.google.', $url);
    $valid = (bool) preg_match('/[?&]user=[^&\s]+/i', $url);
    $note = $valid ? 'Valid' : (stripos($url, 'new_profile') !== false ? 'Belum buat profil' : 'Bukan link profil');
    return ['url' => $url, 'valid' => $valid, 'note' => $note];
}

function getMembersList(): array
{
    if (file_exists(MEMBERS_CACHE_FILE) && (time() - (int) filemtime(MEMBERS_CACHE_FILE)) < MEMBERS_CACHE_TTL_SECONDS) {
        $cached = json_decode((string) file_get_contents(MEMBERS_CACHE_FILE), true);
        if (is_array($cached)) {
            return $cached;
        }
    }

    if (function_exists('curl_init')) {
        $ch = curl_init(MEMBERS_SHEET_CSV_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $csv = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($csv !== false && $code >= 200 && $code < 300 && stripos($csv, 'KELOMPOK') !== false) {
            $lines = preg_split('/\r\n|\r|\n/', trim($csv));
            $headerRowIdx = 0;
            $colMap = [];
            foreach ($lines as $rIdx => $rLine) {
                if ($rIdx > 10) {
                    break;
                }
                $candidate = str_getcsv($rLine);
                $tempMap = [];
                foreach ($candidate as $i => $hName) {
                    $norm = strtoupper(trim((string) $hName));
                    if ($norm !== '' && !isset($tempMap[$norm])) {
                        $tempMap[$norm] = $i;
                    }
                }
                if (isset($tempMap['KELOMPOK']) && isset($tempMap['NAMA'])) {
                    $headerRowIdx = $rIdx;
                    $colMap = $tempMap;
                    break;
                }
            }
            $idxNo = $colMap['NO.'] ?? ($colMap['NO'] ?? 1);
            $idxKel = $colMap['KELOMPOK'] ?? 2;
            $idxNama = $colMap['NAMA'] ?? 3;
            $idxNpm = $colMap['NPM'] ?? 4;
            $idxScholar = $colMap['GOOGLE SCHOLAR'] ?? 7;

            // Load local members.json as lookup for embedded hyperlinks (CSV export strips cell hyperlinks)
            $scholarByNpm = [];
            $scholarByName = [];
            $fallbackPath = __DIR__ . '/../data/members.json';
            if (file_exists($fallbackPath)) {
                $fb = json_decode((string) file_get_contents($fallbackPath), true);
                if (is_array($fb)) {
                    foreach ($fb as $fm) {
                        if (!empty($fm['npm']) && !empty($fm['scholar'])) {
                            $scholarByNpm[trim((string) $fm['npm'])] = (string) $fm['scholar'];
                        }
                        if (!empty($fm['nama']) && !empty($fm['scholar'])) {
                            $scholarByName[strtolower(trim((string) $fm['nama']))] = (string) $fm['scholar'];
                        }
                    }
                }
            }

            $members = [];
            foreach ($lines as $idx => $line) {
                if ($idx <= $headerRowIdx || trim($line) === '') {
                    continue;
                }
                $cols = str_getcsv($line);
                $nama = function_exists('mb_strtoupper')
                    ? mb_strtoupper(trim((string) ($cols[$idxNama] ?? '')), 'UTF-8')
                    : strtoupper(trim((string) ($cols[$idxNama] ?? '')));
                if ($nama === '') {
                    continue;
                }
                $npm = trim((string) ($cols[$idxNpm] ?? ''));
                $kelRaw = trim((string) ($cols[$idxKel] ?? ''));
                $kelNum = is_numeric($kelRaw) ? (int) $kelRaw : null;
                $rawScholar = trim((string) ($cols[$idxScholar] ?? ''));
                if (!preg_match('/^https?:\/\//i', $rawScholar)) {
                    $rawScholar = $scholarByNpm[$npm] ?? ($scholarByName[strtolower($nama)] ?? '');
                }
                $scholarInfo = cleanScholarUrl($rawScholar);
                $members[] = [
                    'no' => is_numeric($cols[$idxNo] ?? '') ? (int) $cols[$idxNo] : count($members) + 1,
                    'kelompok' => $kelNum,
                    'nama' => $nama,
                    'npm' => $npm,
                    'scholar' => $scholarInfo['url'],
                    'scholarValid' => $scholarInfo['valid'],
                    'scholarNote' => $scholarInfo['note'],
                ];
            }
            if (!empty($members)) {
                @file_put_contents(MEMBERS_CACHE_FILE, json_encode($members, JSON_UNESCAPED_UNICODE));
                return $members;
            }
        }
    }

    $fallbackPath = __DIR__ . '/../data/members.json';
    if (file_exists($fallbackPath)) {
        $decoded = json_decode((string) file_get_contents($fallbackPath), true);
        if (is_array($decoded)) {
            return array_map(static function (array $m): array {
                $rawName = (string) ($m['nama'] ?? '');
                $m['nama'] = function_exists('mb_strtoupper') ? mb_strtoupper($rawName, 'UTF-8') : strtoupper($rawName);
                $scholarInfo = cleanScholarUrl((string) ($m['scholar'] ?? ''));
                $m['scholar'] = $scholarInfo['url'];
                $m['scholarValid'] = $scholarInfo['valid'];
                $m['scholarNote'] = $scholarInfo['note'];
                return $m;
            }, $decoded);
        }
    }

    return [];
}

function matchMemberInFiles(array $member, array $files): array
{
    $npm = trim((string) ($member['npm'] ?? ''));
    $nama = strtolower(trim((string) ($member['nama'] ?? '')));
    $tokens = preg_split('/[\s._,\-\']+/', $nama, -1, PREG_SPLIT_NO_EMPTY);
    $commonWords = [
        'muhammad', 'mohammad', 'mochamad', 'muhamad', 'putra', 'putri',
        'maulana', 'aditya', 'andika', 'pratama', 'firdaus', 'wahyu',
        'akbar', 'syahputra', 'ramadani', 'rizky', 'tugas', 'minggu', 'kelompok',
    ];
    $distinctiveTokens = array_values(array_filter(
        $tokens,
        static fn(string $t): bool => strlen($t) >= 4 && !in_array($t, $commonWords, true)
    ));

    $matchedFiles = [];
    foreach ($files as $f) {
        $fname = strtolower((string) ($f['name'] ?? ''));
        if ($fname === '') {
            continue;
        }
        $matched = false;
        if ($npm !== '' && strpos($fname, $npm) !== false) {
            $matched = true;
        } else {
            $hitCount = 0;
            foreach ($tokens as $tok) {
                if (strlen($tok) >= 3 && strpos($fname, $tok) !== false) {
                    $hitCount++;
                }
            }
            if ($hitCount >= 2 || (count($tokens) === 1 && $hitCount === 1)) {
                $matched = true;
            } elseif (!empty($distinctiveTokens)) {
                foreach ($distinctiveTokens as $dt) {
                    if (strpos($fname, $dt) !== false) {
                        $matched = true;
                        break;
                    }
                }
            }
        }

        if ($matched) {
            $matchedFiles[] = $f['name'] ?? '';
        }
    }

    return $matchedFiles;
}

function attachMembersToPayload(array $payload): array
{
    $members = getMembersList();
    $byGroup = [];
    $unassigned = [];

    foreach ($members as $m) {
        if ($m['kelompok'] !== null) {
            $byGroup[$m['kelompok']][] = $m;
        } else {
            $unassigned[] = $m;
        }
    }

    $deadlineIso = trim((string) (getenv('DEADLINE_ISO') ?: DEFAULT_DEADLINE_ISO));
    $deadlineTs = strtotime($deadlineIso) ?: strtotime(DEFAULT_DEADLINE_ISO);
    $tzWib = new DateTimeZone('Asia/Jakarta');

    $lengkapCount = 0;
    $sebagianCount = 0;
    $belumCount = 0;
    $lateGroupsCount = 0;
    $updatedMembersByNo = [];

    foreach ($payload['groups'] as &$g) {
        $num = $g['number'] ?? null;
        $gMembers = ($num !== null && isset($byGroup[$num])) ? $byGroup[$num] : [];

        // Evaluate per-file lateness against deadline
        $lateFilesByName = [];
        foreach ($g['tasks'] as &$t) {
            $tLateCount = 0;
            if (!empty($t['files']) && is_array($t['files'])) {
                foreach ($t['files'] as &$f) {
                    $modRaw = (string) ($f['modifiedTime'] ?? '');
                    $modTs = $modRaw !== '' ? strtotime($modRaw) : false;
                    $isLate = ($modTs !== false && $modTs > $deadlineTs);
                    $f['isLate'] = $isLate;
                    if ($modTs !== false) {
                        $dt = (new DateTimeImmutable('@' . $modTs))->setTimezone($tzWib);
                        $f['modifiedDisplay'] = $dt->format('d M Y, H:i') . ' WIB';
                    } else {
                        $f['modifiedDisplay'] = '-';
                    }
                    if ($isLate) {
                        $tLateCount++;
                        $lateFilesByName[(string) ($f['name'] ?? '')] = true;
                    }
                }
                unset($f);
            }
            $t['lateCount'] = $tLateCount;
            $t['hasLate'] = $tLateCount > 0;
        }
        unset($t);

        // M1 is individual: check each member against files in Tugas Minggu 1
        $m1Files = [];
        foreach ($g['tasks'] as $t) {
            if ((int) ($t['week'] ?? 0) === 1) {
                $m1Files = $t['files'] ?? [];
                break;
            }
        }

        $m1DoneMembers = 0;
        foreach ($gMembers as &$m) {
            $matchedM1 = matchMemberInFiles($m, $m1Files);
            $m['m1Done'] = !empty($matchedM1);
            $m['m1Files'] = $matchedM1;
            $m1Late = false;
            foreach ($matchedM1 as $mfName) {
                if (!empty($lateFilesByName[$mfName])) {
                    $m1Late = true;
                    break;
                }
            }
            $m['m1Late'] = $m1Late;
            if ($m['m1Done']) {
                $m1DoneMembers++;
            }

            // Build per-member checklist for M1..M16 (M1 = individual, M2..M16 = group)
            $tasksDone = [];
            $mCompleted = 0;
            $mHasLate = $m1Late;
            foreach ($g['tasks'] as $t) {
                $w = (int) ($t['week'] ?? 0);
                $isDone = ($w === 1) ? $m['m1Done'] : !empty($t['done']);
                $tasksDone[$w] = $isDone;
                if ($isDone) {
                    $mCompleted++;
                    if ($w > 1 && !empty($t['hasLate'])) {
                        $mHasLate = true;
                    }
                }
            }
            $totalT = count($g['tasks']);
            $m['tasksDone'] = $tasksDone;
            $m['completedTasks'] = $mCompleted;
            $m['totalTasks'] = $totalT;
            $m['hasLate'] = $mHasLate;
            $m['status'] = ($totalT > 0 && $mCompleted >= $totalT) ? 'Lengkap' : ($mCompleted > 0 ? 'Sebagian' : 'Belum');
            $updatedMembersByNo[$m['no'] . '|' . $m['nama']] = $m;
        }
        unset($m);

        // Update M1 task status on the group based on individual member completion
        $completedGroupTasks = 0;
        $lateTasks = 0;
        $membersTotal = count($gMembers);
        foreach ($g['tasks'] as &$t) {
            if ((int) ($t['week'] ?? 0) === 1) {
                $t['isIndividual'] = true;
                $t['membersDone'] = $m1DoneMembers;
                $t['membersTotal'] = $membersTotal;
                if ($membersTotal > 0) {
                    $t['done'] = ($m1DoneMembers >= $membersTotal);
                    $t['partial'] = ($m1DoneMembers > 0 && $m1DoneMembers < $membersTotal);
                } else {
                    $t['partial'] = false;
                }
            } else {
                $t['isIndividual'] = false;
                $t['partial'] = false;
            }
            if (!empty($t['done'])) {
                $completedGroupTasks++;
            }
            if (!empty($t['hasLate'])) {
                $lateTasks++;
            }
        }
        unset($t);

        $totalTasks = count($g['tasks']);
        $g['members'] = $gMembers;
        $g['completedTasks'] = $completedGroupTasks;
        $g['totalTasks'] = $totalTasks;
        $g['completionPct'] = $totalTasks > 0 ? round(($completedGroupTasks / $totalTasks) * 100, 1) : 0.0;
        $g['lateTasks'] = $lateTasks;
        $g['hasLate'] = $lateTasks > 0;
        if ($g['hasLate']) {
            $lateGroupsCount++;
        }
        $g['status'] = ($totalTasks > 0 && $completedGroupTasks >= $totalTasks)
            ? 'Lengkap'
            : ($completedGroupTasks > 0 || $m1DoneMembers > 0 ? 'Sebagian' : 'Belum');

        if ($g['status'] === 'Lengkap') {
            $lengkapCount++;
        } elseif ($g['status'] === 'Sebagian') {
            $sebagianCount++;
        } else {
            $belumCount++;
        }
    }
    unset($g);

    // Sync updated per-member task flags back into top-level members list
    $totalCatalog = count($payload['taskCatalog'] ?? []);
    foreach ($members as &$m) {
        $key = $m['no'] . '|' . $m['nama'];
        if (isset($updatedMembersByNo[$key])) {
            $m = $updatedMembersByNo[$key];
        } else {
            $m['m1Done'] = false;
            $m['m1Late'] = false;
            $m['m1Files'] = [];
            $m['tasksDone'] = [];
            $m['completedTasks'] = 0;
            $m['totalTasks'] = $totalCatalog;
            $m['hasLate'] = false;
            $m['status'] = 'Belum';
        }
    }
    unset($m);

    $paperLengkapCount = 0;
    $paperSebagianCount = 0;
    $paperBelumCount = 0;

    foreach ($payload['groups'] as &$g) {
        $pf = $g['paperFolder'] ?? null;
        $pFiles = is_array($pf['files'] ?? null) ? $pf['files'] : [];
        $pLateCount = 0;
        $hasLinkUpload = false;
        $hasLinkDocs = false;
        $hasFilePaper = false;

        foreach ($pFiles as &$pfItem) {
            $modRaw = (string) ($pfItem['modifiedTime'] ?? '');
            $modTs = $modRaw !== '' ? strtotime($modRaw) : false;
            $isLate = ($modTs !== false && $modTs > $deadlineTs);
            $pfItem['isLate'] = $isLate;
            if ($modTs !== false) {
                $dt = (new DateTimeImmutable('@' . $modTs))->setTimezone($tzWib);
                $pfItem['modifiedDisplay'] = $dt->format('d M Y, H:i') . ' WIB';
            } else {
                $pfItem['modifiedDisplay'] = '-';
            }
            if ($isLate) {
                $pLateCount++;
            }

            $fn = strtolower((string) ($pfItem['name'] ?? ''));
            if (preg_match('/link|upload|web|url|ojs|submit/i', $fn)) {
                $hasLinkUpload = true;
            }
            if (preg_match('/dok|bukti|ss|screen|foto|gambar|capture/i', $fn)) {
                $hasLinkDocs = true;
            }
            if (preg_match('/paper|artikel|manuscript|naskah/i', $fn) || preg_match('/\.(pdf|docx?)$/i', $fn)) {
                $hasFilePaper = true;
            }
        }
        unset($pfItem);

        $pCount = count($pFiles);
        if ($pCount >= 3) {
            $hasLinkUpload = true;
            $hasLinkDocs = true;
            $hasFilePaper = true;
        }
        $itemsDone = ($hasLinkUpload ? 1 : 0) + ($hasLinkDocs ? 1 : 0) + ($hasFilePaper ? 1 : 0);
        $pStatus = $itemsDone >= 3 ? 'Lengkap' : ($itemsDone > 0 || $pCount > 0 ? 'Sebagian' : 'Belum');
        if ($pStatus === 'Lengkap') {
            $paperLengkapCount++;
        } elseif ($pStatus === 'Sebagian') {
            $paperSebagianCount++;
        } else {
            $paperBelumCount++;
        }

        $g['paperSubmission'] = [
            'folderExists' => $pf !== null,
            'folderName' => $pf['name'] ?? 'Upload Paper',
            'webViewLink' => $pf['webViewLink'] ?? ($g['webViewLink'] ?? ''),
            'fileCount' => $pCount,
            'files' => $pFiles,
            'hasLinkUpload' => $hasLinkUpload,
            'hasLinkDocs' => $hasLinkDocs,
            'hasFilePaper' => $hasFilePaper,
            'itemsDone' => $itemsDone,
            'itemsTotal' => 3,
            'done' => ($itemsDone >= 3),
            'hasLate' => ($pLateCount > 0),
            'lateCount' => $pLateCount,
            'status' => $pStatus,
        ];
        unset($g['paperFolder']);
    }
    unset($g);

    $payload['meta']['deadlineIso'] = $deadlineIso;
    $payload['meta']['deadlineDisplay'] = DEADLINE_DISPLAY;
    $payload['meta']['isPastDeadline'] = (time() > $deadlineTs);
    $payload['members'] = $members;
    $payload['unassignedMembers'] = $unassigned;
    $payload['summary']['totalMembers'] = count($members);
    $payload['summary']['lengkapCount'] = $lengkapCount;
    $payload['summary']['sebagianCount'] = $sebagianCount;
    $payload['summary']['belumCount'] = $belumCount;
    $payload['summary']['lateGroupsCount'] = $lateGroupsCount;
    $payload['summary']['paperLengkapCount'] = $paperLengkapCount;
    $payload['summary']['paperSebagianCount'] = $paperSebagianCount;
    $payload['summary']['paperBelumCount'] = $paperBelumCount;
    return $payload;
}

function getRekapPayload(bool $forceRefresh = false): ?array
{
    $apiKey = trim((string) (getenv('GOOGLE_API_KEY') ?: ''));
    $folderId = trim((string) (getenv('DRIVE_FOLDER_ID') ?: DEFAULT_DRIVE_FOLDER_ID));
    $minFiles = max(1, (int) (getenv('MIN_FILES_PER_TASK') ?: 1));

    if ($apiKey !== '' && function_exists('curl_multi_init')) {
        if (!$forceRefresh && file_exists(LIVE_CACHE_FILE)) {
            $age = time() - (int) filemtime(LIVE_CACHE_FILE);
            if ($age < LIVE_CACHE_TTL_SECONDS) {
                $cached = json_decode((string) file_get_contents(LIVE_CACHE_FILE), true);
                if (is_array($cached)) {
                    return attachMembersToPayload($cached);
                }
            }
        }

        $live = scanDriveLive($folderId, $apiKey, $minFiles);
        if ($live !== null) {
            @file_put_contents(LIVE_CACHE_FILE, json_encode($live, JSON_UNESCAPED_UNICODE));
            return attachMembersToPayload($live);
        }
    }

    $jsonPath = __DIR__ . '/../data/rekap.json';
    if (file_exists($jsonPath)) {
        $decoded = json_decode((string) file_get_contents($jsonPath), true);
        if (is_array($decoded)) {
            return attachMembersToPayload($decoded);
        }
    }

    return null;
}
