<?php
declare(strict_types=1);

require_once __DIR__ . '/drive_live.php';

$data = getRekapPayload(false);
$loadError = $data === null ? 'Data rekap belum tersedia. Jalankan `python checker/check_drive.py` terlebih dahulu.' : null;

function e(string $str): string
{
    return htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
}

$meta = $data['meta'] ?? [];
$summary = $data['summary'] ?? [];
$catalog = $data['taskCatalog'] ?? [];
$groups = $data['groups'] ?? [];

$lengkapGroups = array_values(array_filter($groups, static fn(array $g): bool => ($g['status'] ?? '') === 'Lengkap'));
$incompleteGroups = array_values(array_filter($groups, static fn(array $g): bool => ($g['status'] ?? '') !== 'Lengkap'));
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Rekap Pengumpulan Tugas — <?= e($meta['folderName'] ?? 'Basis Data Lanjut') ?></title>
  <style>
    :root {
      --bg: #f8fafc;
      --surface: #ffffff;
      --surface-alt: #f1f5f9;
      --border: #e2e8f0;
      --text: #0f172a;
      --muted: #64748b;
      --primary: #1d4ed8;
      --primary-hover: #1e40af;
      --green-bg: #dcfce7;
      --green-text: #166534;
      --amber-bg: #fef9c3;
      --amber-text: #854d0e;
      --red-bg: #fee2e2;
      --red-text: #991b1b;
    }
    body.dark {
      --bg: #07142e;
      --surface: #0B1F44;
      --surface-alt: #132d5e;
      --border: #1e3a6d;
      --text: #f1f5f9;
      --muted: #93c5fd;
      --primary: #3B82F6;
      --primary-hover: #60a5fa;
      --green-bg: rgba(22, 163, 74, 0.22);
      --green-text: #86efac;
      --amber-bg: rgba(245, 158, 11, 0.22);
      --amber-text: #fde047;
      --red-bg: rgba(220, 38, 38, 0.24);
      --red-text: #fca5a5;
    }
    body.dark .btn:hover { background: #132d5e; }
    body.dark th { background: var(--surface-alt); color: #e2e8f0; }
    body.dark th:first-child { background: var(--surface-alt); }
    body.dark tr:hover td, body.dark tr:hover td:first-child { background: #102956; }
    body.dark .search-input { color: var(--text); }
    body.dark .deadline-card {
      background: #0f2957;
      border-color: #2563eb;
      color: #dbeafe;
    }
    body.dark .deadline-card.past {
      background: rgba(153, 27, 27, 0.28);
      border-color: #dc2626;
      color: #fecaca;
    }
    body.dark .progress-bar { background: #1e3a6d; }
    body.dark #toggleRefreshBtn { background: var(--surface-alt) !important; color: var(--text); }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, sans-serif;
      background: var(--bg);
      color: var(--text);
      line-height: 1.5;
    }
    .container {
      max-width: 1320px;
      margin: 0 auto;
      padding: 24px 20px 48px;
    }
    .header {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      margin-bottom: 20px;
    }
    .title {
      margin: 0;
      font-size: 1.5rem;
      font-weight: 700;
    }
    .subtitle {
      margin: 4px 0 0;
      font-size: 0.9rem;
      color: var(--muted);
    }
    .actions {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
    }
    .btn {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 10px 16px;
      border-radius: 8px;
      font-size: 0.9rem;
      font-weight: 600;
      text-decoration: none;
      cursor: pointer;
      border: 1px solid var(--border);
      background: var(--surface);
      color: var(--text);
      transition: background 0.15s, border-color 0.15s;
    }
    .btn:hover { background: #f1f5f9; }
    .btn-primary {
      background: var(--primary);
      border-color: var(--primary);
      color: #fff;
    }
    .btn-primary:hover { background: var(--primary-hover); }
    .btn-excel {
      background: #15803d;
      border-color: #15803d;
      color: #fff;
    }
    .btn-excel:hover { background: #166534; }
    .banner {
      padding: 12px 16px;
      border-radius: 8px;
      margin-bottom: 20px;
      font-size: 0.9rem;
      border: 1px solid #fde047;
      background: #fefce8;
      color: #713f12;
    }
    .banner-error {
      border-color: #fca5a5;
      background: #fef2f2;
      color: #991b1b;
    }
    .kpi-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
      gap: 14px;
      margin-bottom: 20px;
    }
    .kpi-card {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 10px;
      padding: 16px 18px;
    }
    .kpi-label {
      font-size: 0.82rem;
      color: var(--muted);
      font-weight: 600;
      text-transform: uppercase;
      letter-spacing: 0.03em;
    }
    .kpi-value {
      font-size: 1.8rem;
      font-weight: 700;
      margin-top: 6px;
    }
    .kpi-green .kpi-value { color: var(--green-text); }
    .kpi-amber .kpi-value { color: var(--amber-text); }
    .kpi-red .kpi-value { color: var(--red-text); }

    .quick-summary {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
      gap: 14px;
      margin-bottom: 20px;
    }
    .card {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 10px;
      padding: 16px 18px;
    }
    .card h3 {
      margin: 0 0 10px;
      font-size: 0.95rem;
    }
    .chip-list {
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
    }
    .chip {
      font-size: 0.82rem;
      font-weight: 600;
      padding: 4px 10px;
      border-radius: 999px;
      cursor: pointer;
      border: none;
    }
    .chip-green { background: var(--green-bg); color: var(--green-text); }
    .chip-amber { background: var(--amber-bg); color: var(--amber-text); }
    .chip-red { background: var(--red-bg); color: var(--red-text); }

    .toolbar {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      margin-bottom: 14px;
    }
    .filter-group {
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
    }
    .filter-btn {
      padding: 7px 14px;
      border-radius: 999px;
      border: 1px solid var(--border);
      background: var(--surface);
      font-size: 0.85rem;
      font-weight: 600;
      cursor: pointer;
      color: var(--text);
    }
    .filter-btn.active {
      background: var(--primary);
      border-color: var(--primary);
      color: #fff;
    }
    .search-input {
      padding: 8px 12px;
      border: 1px solid var(--border);
      border-radius: 8px;
      font-size: 0.9rem;
      min-width: 220px;
      background: var(--surface);
    }
    .table-wrap {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 10px;
      overflow-x: auto;
    }
    table {
      width: 100%;
      border-collapse: collapse;
      font-size: 0.86rem;
    }
    th, td {
      padding: 10px 8px;
      border-bottom: 1px solid var(--border);
      text-align: center;
      white-space: nowrap;
    }
    th {
      background: #f1f5f9;
      font-weight: 700;
      color: #334155;
      position: sticky;
      top: 0;
    }
    th:first-child, td:first-child {
      text-align: left;
      padding-left: 14px;
      position: sticky;
      left: 0;
      background: var(--surface);
      z-index: 1;
      border-right: 1px solid var(--border);
    }
    th:first-child { background: #f1f5f9; z-index: 2; }
    tr:hover td { background: #f8fafc; }
    tr:hover td:first-child { background: #f8fafc; }

    .group-link {
      font-weight: 600;
      color: var(--primary);
      text-decoration: none;
      cursor: pointer;
    }
    .group-link:hover { text-decoration: underline; }
    .cell-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      min-width: 32px;
      height: 26px;
      padding: 0 6px;
      border-radius: 6px;
      border: none;
      font-size: 0.78rem;
      font-weight: 700;
      cursor: pointer;
    }
    .cell-done { background: var(--green-bg); color: var(--green-text); }
    .cell-partial { background: var(--amber-bg); color: var(--amber-text); }
    .cell-todo { background: var(--red-bg); color: var(--red-text); }
    .cell-late { box-shadow: inset 0 0 0 2px #dc2626; }
    .badge {
      display: inline-block;
      padding: 3px 10px;
      border-radius: 999px;
      font-size: 0.78rem;
      font-weight: 700;
    }
    .badge-Lengkap { background: var(--green-bg); color: var(--green-text); }
    .badge-Sebagian { background: var(--amber-bg); color: var(--amber-text); }
    .badge-Belum { background: var(--red-bg); color: var(--red-text); }
    .badge-Late { background: #dc2626; color: #ffffff; }
    .deadline-card {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      padding: 14px 18px;
      border-radius: 10px;
      margin-bottom: 18px;
      border: 1px solid #bfdbfe;
      background: #eff6ff;
      color: #1e3a8a;
    }
    .deadline-card.past {
      border-color: #fca5a5;
      background: #fef2f2;
      color: #991b1b;
    }
    .countdown-timer {
      font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
      font-size: 1.15rem;
      font-weight: 800;
      letter-spacing: 0.03em;
    }

    .progress-wrap {
      display: flex;
      align-items: center;
      gap: 8px;
      justify-content: center;
    }
    .progress-bar {
      width: 64px;
      height: 8px;
      background: #e2e8f0;
      border-radius: 999px;
      overflow: hidden;
    }
    .progress-fill {
      height: 100%;
      background: #16a34a;
    }

    /* Modal */
    .modal-backdrop {
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.5);
      display: none;
      align-items: center;
      justify-content: center;
      padding: 16px;
      z-index: 50;
    }
    .modal-backdrop.open { display: flex; }
    .modal {
      background: var(--surface);
      border-radius: 12px;
      max-width: 600px;
      width: 100%;
      max-height: 85vh;
      overflow-y: auto;
      padding: 20px 22px;
      box-shadow: 0 20px 40px rgba(0, 0, 0, 0.18);
    }
    .modal-header {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      gap: 12px;
      margin-bottom: 14px;
    }
    .modal-title { margin: 0; font-size: 1.1rem; }
    .close-btn {
      background: none;
      border: none;
      font-size: 1.4rem;
      cursor: pointer;
      color: var(--muted);
      line-height: 1;
    }
    .file-list {
      list-style: none;
      padding: 0;
      margin: 10px 0 0;
    }
    .file-item {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 10px;
      padding: 9px 10px;
      border: 1px solid var(--border);
      border-radius: 8px;
      margin-bottom: 8px;
      font-size: 0.88rem;
    }
    .file-item a {
      color: var(--primary);
      text-decoration: none;
      font-weight: 600;
      word-break: break-word;
    }
    .file-item a:hover { text-decoration: underline; }
    .file-size { color: var(--muted); font-size: 0.8rem; flex-shrink: 0; }

    /* FERNOVA Loading Screen */
    #fernovaLoader {
      position: fixed;
      inset: 0;
      z-index: 9999;
      background: radial-gradient(circle at 30% 25%, #163775 0%, #0B1F44 65%, #07142e 100%);
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      gap: 16px;
      color: #ffffff;
      transition: opacity 0.45s ease, visibility 0.45s ease;
    }
    #fernovaLoader.hidden {
      opacity: 0;
      visibility: hidden;
      pointer-events: none;
    }
    .fernova-loader-ring {
      position: relative;
      width: 112px;
      height: 112px;
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .fernova-loader-ring::before {
      content: "";
      position: absolute;
      inset: 0;
      border-radius: 50%;
      border: 3px solid rgba(59, 130, 246, 0.2);
      border-top-color: #3B82F6;
      border-right-color: #FF8A3D;
      animation: fernovaSpin 1s linear infinite;
    }
    @keyframes fernovaSpin {
      to { transform: rotate(360deg); }
    }
    .fernova-wordmark {
      font-size: 1.55rem;
      font-weight: 700;
      letter-spacing: 0.42em;
      padding-left: 0.42em;
      color: #ffffff;
    }
    .fernova-tagline {
      font-size: 0.72rem;
      letter-spacing: 0.26em;
      color: #E5E7EB;
      text-transform: uppercase;
    }
    .fernova-tagline span { color: #FF8A3D; margin: 0 6px; }
    .fernova-accent-bar {
      width: 48px;
      height: 2px;
      background: #FF8A3D;
      border-radius: 2px;
    }
    .fernova-motto {
      font-size: 0.78rem;
      font-style: italic;
      color: #93c5fd;
    }

    /* FERNOVA Watermark */
    .fernova-watermark {
      position: fixed;
      right: 18px;
      bottom: 16px;
      z-index: 40;
      pointer-events: none;
      user-select: none;
      display: inline-flex;
      align-items: center;
      gap: 9px;
      padding: 7px 13px;
      border-radius: 999px;
      background: rgba(11, 31, 68, 0.88);
      border: 1px solid rgba(59, 130, 246, 0.35);
      box-shadow: 0 6px 20px rgba(11, 31, 68, 0.2);
      backdrop-filter: blur(6px);
      color: #ffffff;
      opacity: 0.86;
    }
    .fernova-watermark-text {
      font-size: 0.72rem;
      font-weight: 700;
      letter-spacing: 0.16em;
    }
    .fernova-watermark-sub {
      font-size: 0.62rem;
      color: #FF8A3D;
      letter-spacing: 0.08em;
      font-weight: 600;
    }
    .fernova-footer {
      margin-top: 32px;
      padding-top: 16px;
      border-top: 1px solid var(--border);
      display: flex;
      flex-wrap: wrap;
      justify-content: space-between;
      align-items: center;
      gap: 10px;
      font-size: 0.8rem;
      color: var(--muted);
    }
  </style>
</head>
<body>
  <div id="fernovaLoader" aria-label="Memuat FERNOVA">
    <div class="fernova-loader-ring">
      <svg width="60" height="60" viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
        <defs>
          <linearGradient id="fnBlueTop" x1="20" y1="45" x2="88" y2="10" gradientUnits="userSpaceOnUse">
            <stop offset="0%" stop-color="#1E3A8A"/>
            <stop offset="55%" stop-color="#3B82F6"/>
            <stop offset="100%" stop-color="#60A5FA"/>
          </linearGradient>
          <linearGradient id="fnOrangeWing" x1="16" y1="88" x2="72" y2="42" gradientUnits="userSpaceOnUse">
            <stop offset="0%" stop-color="#EA580C"/>
            <stop offset="55%" stop-color="#FF8A3D"/>
            <stop offset="100%" stop-color="#FDBA74"/>
          </linearGradient>
        </defs>
        <!-- Sayap Atas Biru (Huruf F) -->
        <path d="M18 68 C19 36 32 21 62 18 C74 17 82 14 88 8 C84 22 74 33 58 37 C40 41 26 48 18 68 Z" fill="url(#fnBlueTop)"/>
        <!-- Sayap & Batang Oranye -->
        <path d="M16 90 C18 64 26 48 48 44 C59 42 68 41 74 38 C69 49 60 56 46 58 C31 60 22 71 16 90 Z" fill="url(#fnOrangeWing)"/>
        <!-- Bintang 4 Sisi (Inovasi) -->
        <path d="M51 64 L54.2 71.8 L62 75 L54.2 78.2 L51 86 L47.8 78.2 L40 75 L47.8 71.8 Z" fill="#3B82F6"/>
      </svg>
    </div>
    <div class="fernova-wordmark">FERNOV&#923;</div>
    <div class="fernova-tagline">IDEAS<span>&bull;</span>CRAFT<span>&bull;</span>EVOLVE</div>
    <div class="fernova-accent-bar"></div>
    <div class="fernova-motto">Satu Nama, Banyak Kemungkinan.</div>
  </div>

  <div class="fernova-watermark" aria-hidden="true">
    <svg width="24" height="24" viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg">
      <defs>
        <linearGradient id="fnWmBlue" x1="20" y1="45" x2="88" y2="10" gradientUnits="userSpaceOnUse">
          <stop offset="0%" stop-color="#2563EB"/>
          <stop offset="100%" stop-color="#60A5FA"/>
        </linearGradient>
        <linearGradient id="fnWmOrange" x1="16" y1="88" x2="72" y2="42" gradientUnits="userSpaceOnUse">
          <stop offset="0%" stop-color="#EA580C"/>
          <stop offset="100%" stop-color="#FF8A3D"/>
        </linearGradient>
      </defs>
      <path d="M18 68 C19 36 32 21 62 18 C74 17 82 14 88 8 C84 22 74 33 58 37 C40 41 26 48 18 68 Z" fill="url(#fnWmBlue)"/>
      <path d="M16 90 C18 64 26 48 48 44 C59 42 68 41 74 38 C69 49 60 56 46 58 C31 60 22 71 16 90 Z" fill="url(#fnWmOrange)"/>
      <path d="M51 64 L54.2 71.8 L62 75 L54.2 78.2 L51 86 L47.8 78.2 L40 75 L47.8 71.8 Z" fill="#3B82F6"/>
    </svg>
    <div>
      <div class="fernova-watermark-text">FERNOV&#923;</div>
      <div class="fernova-watermark-sub">IDEAS &bull; CRAFT &bull; EVOLVE</div>
    </div>
  </div>

  <div class="container">
    <div class="header">
      <div>
        <h1 class="title">Rekap Pengumpulan Tugas — <?= e($meta['folderName'] ?? 'Basis Data Lanjut') ?></h1>
        <p class="subtitle">
          Terakhir dicek: <strong id="lastCheckedText"><?= e($meta['lastCheckedDisplay'] ?? '-') ?></strong>
          &middot; Minimal <?= (int) ($meta['minFilesPerTask'] ?? 1) ?> file per tugas
          &middot; <span id="autoRefreshStatus" style="color:#15803d;font-weight:600;">Auto-refresh tiap 5 detik</span>
          <button type="button" id="toggleRefreshBtn" style="margin-left:6px;padding:2px 8px;font-size:0.75rem;border-radius:6px;border:1px solid var(--border);background:#fff;cursor:pointer;">Jeda</button>
        </p>
      </div>
      <div class="actions">
        <button type="button" id="themeToggleBtn" class="btn" title="Ganti Mode Gelap / Terang">
          🌙 Mode Gelap
        </button>
        <?php if (!empty($meta['folderUrl'])): ?>
          <a class="btn" href="<?= e($meta['folderUrl']) ?>" target="_blank" rel="noopener">
            Buka Google Drive
          </a>
        <?php endif; ?>
        <a id="downloadExcelBtn" class="btn btn-excel" href="/api/export_excel.php">
          Download Excel (.xlsx)
        </a>
      </div>
    </div>

    <?php if ($loadError !== null): ?>
      <div class="banner banner-error"><?= e($loadError) ?></div>
    <?php elseif (!empty($meta['isDemo'])): ?>
      <div class="banner">
        <strong>Mode Demo:</strong> Data di bawah ini adalah data contoh. Jalankan
        <code>python checker/check_drive.py</code> dengan kredensial Google Drive API (atau aktifkan GitHub Actions)
        untuk menyinkronkan data asli folder Drive secara berkala.
      </div>
    <?php endif; ?>

    <?php if ($data !== null): ?>
      <div class="deadline-card" id="deadlineCard">
        <div>
          <strong id="deadlineHeading">Batas Waktu Pengumpulan: <?= e($meta['deadlineDisplay'] ?? '19 Des 2026, 15:00:00 WIB') ?></strong>
          <div style="font-size:0.84rem;opacity:0.9;" id="deadlineSub">
            Setelah deadline, pengumpulan tetap diterima dengan tanda merah <strong>Terlambat</strong>.
          </div>
        </div>
        <div class="countdown-timer" id="countdownTimer">Menghitung...</div>
      </div>

      <div class="kpi-grid">
        <div class="kpi-card">
          <div class="kpi-label">Total Kelompok</div>
          <div class="kpi-value" id="kpiTotalGroups"><?= (int) ($summary['totalGroups'] ?? 0) ?></div>
        </div>
        <div class="kpi-card kpi-green">
          <div class="kpi-label">Sudah Lengkap (<?= (int) ($summary['totalTasks'] ?? 0) ?>/<?= (int) ($summary['totalTasks'] ?? 0) ?>)</div>
          <div class="kpi-value" id="kpiLengkap"><?= (int) ($summary['lengkapCount'] ?? 0) ?></div>
        </div>
        <div class="kpi-card kpi-amber">
          <div class="kpi-label">Sebagian</div>
          <div class="kpi-value" id="kpiSebagian"><?= (int) ($summary['sebagianCount'] ?? 0) ?></div>
        </div>
        <div class="kpi-card kpi-red">
          <div class="kpi-label">Belum Mengerjakan</div>
          <div class="kpi-value" id="kpiBelum"><?= (int) ($summary['belumCount'] ?? 0) ?></div>
        </div>
      </div>

      <div class="quick-summary">
        <div class="card">
          <h3 id="lengkapTitle">Kelompok Sudah Lengkap (<?= count($lengkapGroups) ?>)</h3>
          <div class="chip-list" id="lengkapChips">
            <?php if (empty($lengkapGroups)): ?>
              <span style="color: var(--muted); font-size: 0.86rem;">Belum ada kelompok yang lengkap.</span>
            <?php else: ?>
              <?php foreach ($lengkapGroups as $lg): ?>
                <button type="button" class="chip chip-green" onclick="openGroupModal('<?= e($lg['name']) ?>')">
                  <?= e($lg['name']) ?> (<?= (int) $lg['completedTasks'] ?>/<?= (int) $lg['totalTasks'] ?>)
                </button>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
        <div class="card">
          <h3 id="incompleteTitle">Perlu Dilengkapi / Belum (<?= count($incompleteGroups) ?>)</h3>
          <div class="chip-list" id="incompleteChips">
            <?php if (empty($incompleteGroups)): ?>
              <span style="color: var(--green-text); font-size: 0.86rem;">Semua kelompok sudah lengkap!</span>
            <?php else: ?>
              <?php foreach ($incompleteGroups as $ig): ?>
                <?php $chipClass = ($ig['status'] === 'Belum') ? 'chip-red' : 'chip-amber'; ?>
                <button type="button" class="chip <?= $chipClass ?>" onclick="openGroupModal('<?= e($ig['name']) ?>')">
                  <?= e($ig['name']) ?> (<?= (int) $ig['completedTasks'] ?>/<?= (int) $ig['totalTasks'] ?>)
                </button>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="toolbar">
        <div class="filter-group" id="statusFilters">
          <button type="button" class="filter-btn active" data-status="">Semua</button>
          <button type="button" class="filter-btn" data-status="Lengkap">Lengkap</button>
          <button type="button" class="filter-btn" data-status="Sebagian">Sebagian</button>
          <button type="button" class="filter-btn" data-status="Belum">Belum</button>
        </div>
        <input type="search" id="searchInput" class="search-input" placeholder="Cari kelompok, nama anggota, atau NPM..." />
      </div>

      <div class="table-wrap">
        <table id="rekapTable">
          <thead>
            <tr>
              <th>Kelompok</th>
              <?php foreach ($catalog as $cat): ?>
                <th title="<?= e($cat['name']) ?>"><?= e($cat['shortLabel']) ?><?= ((int) ($cat['week'] ?? 0) === 1) ? ' (Indv)' : '' ?></th>
              <?php endforeach; ?>
              <th>Progress</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($groups as $g): ?>
              <?php
                $gMembers = $g['members'] ?? [];
                $memberSearchBlob = strtolower(implode(' ', array_map(
                    static fn(array $m): string => ($m['nama'] ?? '') . ' ' . ($m['npm'] ?? ''),
                    $gMembers
                )));
              ?>
              <tr data-name="<?= e(strtolower($g['name']) . ' ' . $memberSearchBlob) ?>" data-status="<?= e($g['status']) ?>">
                <td>
                  <a class="group-link" onclick="openGroupModal('<?= e($g['name']) ?>')"><?= e($g['name']) ?></a>
                  <?php if (!empty($gMembers)): ?>
                    <div style="font-size:0.74rem;color:var(--muted);"><?= count($gMembers) ?> anggota</div>
                  <?php endif; ?>
                </td>
                <?php foreach ($g['tasks'] as $t): ?>
                  <?php
                    $isIndv = !empty($t['isIndividual']) && isset($t['membersTotal']) && (int) $t['membersTotal'] > 0;
                    $cellCls = !empty($t['done']) ? 'cell-done' : (!empty($t['partial']) ? 'cell-partial' : 'cell-todo');
                    if (!empty($t['hasLate'])) {
                        $cellCls .= ' cell-late';
                    }
                    $lateMark = !empty($t['hasLate']) ? ' ⚠' : '';
                    if ($isIndv) {
                        $mDone = (int) ($t['membersDone'] ?? 0);
                        $mTot = (int) $t['membersTotal'];
                        $cellLabel = (!empty($t['done']) ? "✓ {$mDone}/{$mTot}" : (!empty($t['partial']) ? "{$mDone}/{$mTot}" : "✕ 0/{$mTot}")) . $lateMark;
                        $cellTitle = $t['name'] . " ({$mDone}/{$mTot} anggota, {$t['fileCount']} file)" . (!empty($t['hasLate']) ? ' — ADA KETERLAMBATAN' : '');
                    } else {
                        $cellLabel = (!empty($t['done']) ? '✓ ' . (int) $t['fileCount'] : '✕') . $lateMark;
                        $cellTitle = $t['name'] . " ({$t['fileCount']} file)" . (!empty($t['hasLate']) ? ' — TERLAMBAT' : '');
                    }
                  ?>
                  <td>
                    <button
                      type="button"
                      class="cell-btn <?= $cellCls ?>"
                      title="<?= e($cellTitle) ?>"
                      onclick="openTaskModal('<?= e($g['name']) ?>', <?= (int) $t['week'] ?>)"
                    >
                      <?= e($cellLabel) ?>
                    </button>
                  </td>
                <?php endforeach; ?>
                <td>
                  <div class="progress-wrap">
                    <div class="progress-bar">
                      <div class="progress-fill" style="width: <?= (float) $g['completionPct'] ?>%"></div>
                    </div>
                    <span><?= (int) $g['completedTasks'] ?>/<?= (int) $g['totalTasks'] ?></span>
                  </div>
                </td>
                <td>
                  <span class="badge badge-<?= e($g['status']) ?>"><?= e($g['status']) ?></span>
                  <?php if (!empty($g['hasLate'])): ?>
                    <span class="badge badge-Late" style="margin-left:4px;">Terlambat</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="card" style="margin-top:24px;">
        <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;margin-bottom:10px;">
          <div>
            <h3 style="margin:0;">Tugas Upload Paper (Per Kelompok &bull; Deadline <?= e($meta['deadlineDisplay'] ?? '19 Des 2026, 15:00:00 WIB') ?>)</h3>
            <div style="font-size:0.82rem;color:var(--muted);margin-top:4px;">
              Wajib diupload di folder <strong>Upload Paper</strong> masing-masing kelompok:
              <strong>1.</strong> Link Upload (Website Tempat Upload Paper) &bull;
              <strong>2.</strong> Link Dokumentasi Sudah Upload &bull;
              <strong>3.</strong> File Paper
            </div>
          </div>
          <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
            <span class="badge badge-Sebagian" id="paperSummaryBadge">
              Lengkap: <?= (int) ($summary['paperLengkapCount'] ?? 0) ?>/<?= (int) ($summary['totalGroups'] ?? 0) ?>
            </span>
            <button type="button" class="btn btn-primary" style="padding:7px 14px;font-size:0.84rem;" onclick="openUploadPaperModal(1)">
              + Upload Paper Langsung
            </button>
          </div>
        </div>
        <div class="table-wrap" style="border:none;">
          <table id="paperTable">
            <thead>
              <tr>
                <th style="position:static;text-align:left;">Kelompok</th>
                <th style="position:static;">1. Link Upload</th>
                <th style="position:static;">2. Link Dokumentasi</th>
                <th style="position:static;">3. File Paper</th>
                <th style="position:static;">Kelengkapan</th>
                <th style="position:static;">Status</th>
                <th style="position:static;">Aksi</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($groups as $g): ?>
                <?php $ps = $g['paperSubmission'] ?? []; ?>
                <tr>
                  <td style="position:static;text-align:left;border-right:none;">
                    <a class="group-link" onclick="openPaperModal('<?= e($g['name']) ?>')"><?= e($g['name']) ?></a>
                  </td>
                  <td><span class="badge <?= !empty($ps['hasLinkUpload']) ? 'badge-Lengkap' : 'badge-Belum' ?>"><?= !empty($ps['hasLinkUpload']) ? '✓ Sudah' : '✕ Belum' ?></span></td>
                  <td><span class="badge <?= !empty($ps['hasLinkDocs']) ? 'badge-Lengkap' : 'badge-Belum' ?>"><?= !empty($ps['hasLinkDocs']) ? '✓ Sudah' : '✕ Belum' ?></span></td>
                  <td><span class="badge <?= !empty($ps['hasFilePaper']) ? 'badge-Lengkap' : 'badge-Belum' ?>"><?= !empty($ps['hasFilePaper']) ? '✓ Sudah' : '✕ Belum' ?></span></td>
                  <td><strong><?= (int) ($ps['itemsDone'] ?? 0) ?>/3</strong> (<?= (int) ($ps['fileCount'] ?? 0) ?> file)</td>
                  <td>
                    <span class="badge badge-<?= e($ps['status'] ?? 'Belum') ?>"><?= e($ps['status'] ?? 'Belum') ?></span>
                    <?php if (!empty($ps['hasLate'])): ?>
                      <span class="badge badge-Late" style="margin-left:4px;">Terlambat</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <button type="button" class="filter-btn" style="padding:4px 10px;font-size:0.78rem;" onclick="openPaperModal('<?= e($g['name']) ?>')">Detail</button>
                    <button type="button" class="btn btn-primary" style="padding:4px 10px;font-size:0.78rem;" onclick="openUploadPaperModal(<?= (int) ($g['number'] ?? 1) ?>)">Upload</button>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <?php $allMembers = $data['members'] ?? []; ?>
      <?php if (!empty($allMembers)): ?>
        <div class="card" style="margin-top:24px;">
          <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;margin-bottom:12px;">
            <h3 style="margin:0;">Checklist Per Mahasiswa &amp; Google Scholar (<?= count($allMembers) ?> Mahasiswa)</h3>
            <span style="font-size:0.82rem;color:var(--muted);">M1 dicek per individu &bull; M2–M16 dicek per kelompok</span>
          </div>
          <div class="table-wrap" style="border:none;">
            <table id="membersTable">
              <thead>
                <tr>
                  <th style="position:static;text-align:center;">No</th>
                  <th style="position:static;text-align:center;">Kelompok</th>
                  <th style="position:static;text-align:left;">Nama Anggota</th>
                  <th style="position:static;text-align:center;">NPM</th>
                  <th style="position:static;text-align:center;">M1 (Individu)</th>
                  <th style="position:static;text-align:center;">Total Tugas</th>
                  <th style="position:static;text-align:center;">Status</th>
                  <th style="position:static;text-align:left;">Google Scholar</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($allMembers as $m): ?>
                  <?php
                    $kelText = $m['kelompok'] !== null ? 'Kelompok ' . (int) $m['kelompok'] : 'Belum Ada Kelompok';
                    $mBlob = strtolower($kelText . ' ' . ($m['nama'] ?? '') . ' ' . ($m['npm'] ?? ''));
                    $m1Ok = !empty($m['m1Done']);
                    $mStatus = $m['status'] ?? 'Belum';
                  ?>
                  <tr data-member-search="<?= e($mBlob) ?>">
                    <td style="position:static;text-align:center;border-right:none;"><?= (int) ($m['no'] ?? 0) ?></td>
                    <td style="text-align:center;">
                      <?php if ($m['kelompok'] !== null): ?>
                        <a class="group-link" onclick="openGroupModal('<?= e($kelText) ?>')"><?= e($kelText) ?></a>
                      <?php else: ?>
                        <span class="badge badge-Belum">Belum Ada Kelompok</span>
                      <?php endif; ?>
                    </td>
                    <td style="text-align:left;font-weight:600;"><?= e($m['nama'] ?? '') ?></td>
                    <td style="text-align:center;"><?= e($m['npm'] ?? '') ?></td>
                    <td style="text-align:center;">
                      <span class="badge <?= $m1Ok ? 'badge-Lengkap' : 'badge-Belum' ?>"><?= $m1Ok ? 'Sudah' : 'Belum' ?></span>
                      <?php if (!empty($m['m1Late'])): ?>
                        <span class="badge badge-Late" style="margin-left:4px;">Terlambat</span>
                      <?php endif; ?>
                    </td>
                    <td style="text-align:center;font-weight:600;"><?= (int) ($m['completedTasks'] ?? 0) ?>/<?= (int) ($m['totalTasks'] ?? 16) ?></td>
                    <td style="text-align:center;">
                      <span class="badge badge-<?= e($mStatus) ?>"><?= e($mStatus) ?></span>
                      <?php if (!empty($m['hasLate'])): ?>
                        <span class="badge badge-Late" style="margin-left:4px;">Terlambat</span>
                      <?php endif; ?>
                    </td>
                    <td style="text-align:left;">
                      <?php if (!empty($m['scholar'])): ?>
                        <a class="group-link" href="<?= e($m['scholar']) ?>" target="_blank" rel="noopener">
                          Buka Profil Scholar
                        </a>
                        <?php if (empty($m['scholarValid'])): ?>
                          <span class="badge badge-Sebagian" style="margin-left:6px;"><?= e($m['scholarNote'] ?? 'Perlu Cek') ?></span>
                        <?php endif; ?>
                      <?php else: ?>
                        <span class="badge badge-Belum">Kosong</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endif; ?>
    <?php endif; ?>

    <footer class="fernova-footer">
      <div><strong>FERNOVA</strong> &mdash; EST. 2025 &bull; <em>Satu Nama, Banyak Kemungkinan.</em></div>
      <div>Your Ideas Today, A Brighter Tomorrow.</div>
    </footer>
  </div>

  <div class="modal-backdrop" id="uploadPaperModal" onclick="if(event.target === this) closeUploadModal()">
    <div class="modal">
      <div class="modal-header">
        <div>
          <h2 class="modal-title">Upload Tugas Paper Langsung</h2>
          <div class="subtitle">Otomatis tersimpan ke folder Google Drive kelompok masing-masing</div>
        </div>
        <button type="button" class="close-btn" onclick="closeUploadModal()">&times;</button>
      </div>
      <form id="uploadPaperForm" onsubmit="submitPaperUpload(event)">
        <div style="margin-bottom:12px;">
          <label for="upKelompok" style="display:block;font-weight:600;font-size:0.86rem;margin-bottom:4px;">Pilih Kelompok</label>
          <select id="upKelompok" name="kelompok" class="search-input" style="width:100%;" required>
            <?php for ($k = 1; $k <= 12; $k++): ?>
              <option value="<?= $k ?>">Kelompok <?= $k ?></option>
            <?php endfor; ?>
          </select>
        </div>
        <div style="margin-bottom:12px;">
          <label for="upLinkUpload" style="display:block;font-weight:600;font-size:0.86rem;margin-bottom:4px;">1. Link Upload (Website Tempat Upload Paper)</label>
          <input type="url" id="upLinkUpload" name="link_upload" class="search-input" style="width:100%;" placeholder="https://jurnal.contoh.ac.id/..." required />
        </div>
        <div style="margin-bottom:12px;">
          <label for="upLinkDocs" style="display:block;font-weight:600;font-size:0.86rem;margin-bottom:4px;">2. Link Dokumentasi Sudah Upload</label>
          <input type="url" id="upLinkDocs" name="link_docs" class="search-input" style="width:100%;" placeholder="https://drive.google.com/... atau link bukti" required />
        </div>
        <div style="margin-bottom:14px;">
          <label for="upPaperFile" style="display:block;font-weight:600;font-size:0.86rem;margin-bottom:4px;">3. File Paper (PDF / DOC / DOCX, maks. 4 MB)</label>
          <input type="file" id="upPaperFile" name="paper_file" accept=".pdf,.doc,.docx" class="search-input" style="width:100%;" required />
        </div>
        <div id="uploadPaperStatus" style="margin-bottom:12px;font-size:0.86rem;display:none;"></div>
        <div style="display:flex;justify-content:flex-end;gap:10px;">
          <button type="button" class="btn" onclick="closeUploadModal()">Batal</button>
          <button type="submit" id="upSubmitBtn" class="btn btn-primary">Kirim ke Google Drive</button>
        </div>
      </form>
    </div>
  </div>

  <div class="modal-backdrop" id="detailModal" onclick="if(event.target === this) closeModal()">
    <div class="modal">
      <div class="modal-header">
        <div>
          <h2 class="modal-title" id="modalTitle">Detail</h2>
          <div class="subtitle" id="modalSubtitle"></div>
        </div>
        <button type="button" class="close-btn" onclick="closeModal()">&times;</button>
      </div>
      <div id="modalBody"></div>
    </div>
  </div>

  <script>
    let REKAP_DATA = <?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    let activeStatus = '';
    let autoRefreshEnabled = true;

    const filterBtns = document.querySelectorAll('.filter-btn');
    const searchInput = document.getElementById('searchInput');
    const downloadBtn = document.getElementById('downloadExcelBtn');

    function applyFilters() {
      const q = (searchInput?.value || '').trim().toLowerCase();
      document.querySelectorAll('#rekapTable tbody tr').forEach(row => {
        const matchStatus = !activeStatus || row.dataset.status === activeStatus;
        const matchName = !q || row.dataset.name.includes(q);
        row.style.display = (matchStatus && matchName) ? '' : 'none';
      });
      document.querySelectorAll('#membersTable tbody tr').forEach(row => {
        const matchMember = !q || (row.dataset.memberSearch || '').includes(q);
        row.style.display = matchMember ? '' : 'none';
      });
      if (downloadBtn) {
        downloadBtn.href = activeStatus
          ? '/api/export_excel.php?status=' + encodeURIComponent(activeStatus)
          : '/api/export_excel.php';
      }
    }

    filterBtns.forEach(btn => {
      btn.addEventListener('click', () => {
        filterBtns.forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        activeStatus = btn.dataset.status || '';
        applyFilters();
      });
    });

    if (searchInput) {
      searchInput.addEventListener('input', applyFilters);
    }

    function escapeHtml(str) {
      return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
    }

    function openTaskModal(groupName, week) {
      if (!REKAP_DATA) return;
      const group = REKAP_DATA.groups.find(g => g.name === groupName);
      if (!group) return;
      const task = group.tasks.find(t => t.week === week);
      if (!task) return;

      document.getElementById('modalTitle').textContent = `${group.name} — Minggu ${task.week}`;
      document.getElementById('modalSubtitle').textContent = task.name;

      let html = `<p><a class="btn" href="${escapeHtml(task.webViewLink)}" target="_blank" rel="noopener">Buka Folder Tugas di Drive</a></p>`;
      if (task.week === 1 && group.members && group.members.length > 0) {
        html += `<h4 style="margin:12px 0 8px;font-size:0.95rem;">Checklist Individu Minggu 1 (${task.membersDone || 0}/${task.membersTotal || group.members.length})</h4>`;
        html += `<ul class="file-list">`;
        group.members.forEach(m => {
          const badge = m.m1Done
            ? `<span class="badge badge-Lengkap">Sudah</span>${m.m1Late ? ' <span class="badge badge-Late">Terlambat</span>' : ''}`
            : `<span class="badge badge-Belum">Belum</span>`;
          html += `<li class="file-item">
            <div><strong>${escapeHtml(m.nama)}</strong><div style="font-size:0.78rem;color:#64748b;">NPM: ${escapeHtml(m.npm || '-')}</div></div>
            <div>${badge}</div>
          </li>`;
        });
        html += `</ul>`;
        html += `<h4 style="margin:14px 0 8px;font-size:0.95rem;">File di Folder Minggu 1</h4>`;
      }
      if (!task.files || task.files.length === 0) {
        html += `<p style="color:#991b1b;font-weight:600;">Belum ada file yang dikumpulkan pada folder ini.</p>`;
      } else {
        html += `<ul class="file-list">`;
        task.files.forEach(f => {
          const lateTag = f.isLate ? `<span class="badge badge-Late" style="margin-left:6px;">TERLAMBAT</span>` : '';
          const timeInfo = f.modifiedDisplay ? `<div style="font-size:0.76rem;color:#64748b;">Diupload: ${escapeHtml(f.modifiedDisplay)}</div>` : '';
          html += `<li class="file-item">
            <div><a href="${escapeHtml(f.webViewLink || task.webViewLink)}" target="_blank" rel="noopener">${escapeHtml(f.name)}</a>${lateTag}${timeInfo}</div>
            <span class="file-size">${escapeHtml(f.sizeHuman || '-')}</span>
          </li>`;
        });
        html += `</ul>`;
      }
      document.getElementById('modalBody').innerHTML = html;
      document.getElementById('detailModal').classList.add('open');
    }

    function openGroupModal(groupName) {
      if (!REKAP_DATA) return;
      const group = REKAP_DATA.groups.find(g => g.name === groupName);
      if (!group) return;

      document.getElementById('modalTitle').textContent = `${group.name} (${group.status})`;
      document.getElementById('modalSubtitle').textContent =
        `Selesai ${group.completedTasks} dari ${group.totalTasks} tugas (${group.completionPct}%) • Total ${group.totalFiles} file`;

      let html = `<p><a class="btn" href="${escapeHtml(group.webViewLink)}" target="_blank" rel="noopener">Buka Folder ${escapeHtml(group.name)} di Drive</a></p>`;
      if (group.members && group.members.length > 0) {
        html += `<h4 style="margin:14px 0 8px;font-size:0.95rem;">Anggota &amp; Google Scholar (${group.members.length})</h4>`;
        html += `<ul class="file-list">`;
        group.members.forEach(m => {
          const scholarPart = m.scholar
            ? `<a href="${escapeHtml(m.scholar)}" target="_blank" rel="noopener">Google Scholar</a>${m.scholarValid ? '' : ` <span class="badge badge-Sebagian">${escapeHtml(m.scholarNote || 'Perlu Cek')}</span>`}`
            : `<span class="badge badge-Belum">Kosong</span>`;
          html += `<li class="file-item">
            <div><strong>${escapeHtml(m.nama)}</strong><div style="font-size:0.78rem;color:#64748b;">NPM: ${escapeHtml(m.npm || '-')}</div></div>
            <div>${scholarPart}</div>
          </li>`;
        });
        html += `</ul>`;
      }
      html += `<h4 style="margin:14px 0 8px;font-size:0.95rem;">Daftar Tugas Mingguan</h4>`;
      html += `<ul class="file-list">`;
      group.tasks.forEach(t => {
        const lateTag = t.hasLate ? ` <span class="badge badge-Late">Terlambat</span>` : '';
        const badge = (t.done
          ? `<span class="badge badge-Lengkap">Sudah (${t.isIndividual && t.membersTotal ? t.membersDone + '/' + t.membersTotal : t.fileCount})</span>`
          : (t.partial
              ? `<span class="badge badge-Sebagian">Sebagian (${t.membersDone}/${t.membersTotal})</span>`
              : `<span class="badge badge-Belum">Belum</span>`)) + lateTag;
        html += `<li class="file-item" style="cursor:pointer" onclick="openTaskModal('${escapeHtml(group.name)}', ${t.week})">
          <div>
            <strong>M${t.week}</strong>: ${escapeHtml(t.name)}
          </div>
          <div>${badge}</div>
        </li>`;
      });
      html += `</ul>`;
      document.getElementById('modalBody').innerHTML = html;
      document.getElementById('detailModal').classList.add('open');
    }

    function openPaperModal(groupName) {
      if (!REKAP_DATA) return;
      const group = REKAP_DATA.groups.find(g => g.name === groupName);
      if (!group) return;
      const ps = group.paperSubmission || {};

      document.getElementById('modalTitle').textContent = `${group.name} — Upload Paper (${ps.status || 'Belum'})`;
      document.getElementById('modalSubtitle').textContent =
        `Terpenuhi ${ps.itemsDone || 0} dari 3 item • ${ps.fileCount || 0} file di folder ${ps.folderName || 'Upload Paper'}`;

      let html = `<p><a class="btn" href="${escapeHtml(ps.webViewLink || group.webViewLink)}" target="_blank" rel="noopener">Buka Folder di Google Drive</a></p>`;
      html += `<ul class="file-list">
        <li class="file-item"><span>1. Link Upload (Website Tempat Upload Paper)</span><span class="badge ${ps.hasLinkUpload ? 'badge-Lengkap' : 'badge-Belum'}">${ps.hasLinkUpload ? 'Sudah' : 'Belum'}</span></li>
        <li class="file-item"><span>2. Link Dokumentasi Sudah Upload</span><span class="badge ${ps.hasLinkDocs ? 'badge-Lengkap' : 'badge-Belum'}">${ps.hasLinkDocs ? 'Sudah' : 'Belum'}</span></li>
        <li class="file-item"><span>3. File Paper</span><span class="badge ${ps.hasFilePaper ? 'badge-Lengkap' : 'badge-Belum'}">${ps.hasFilePaper ? 'Sudah' : 'Belum'}</span></li>
      </ul>`;
      html += `<h4 style="margin:14px 0 8px;font-size:0.95rem;">File Terdeteksi (${ps.fileCount || 0})</h4>`;
      if (!ps.files || ps.files.length === 0) {
        html += `<p style="color:#991b1b;font-weight:600;">Belum ada file di folder Upload Paper.</p>`;
      } else {
        html += `<ul class="file-list">`;
        ps.files.forEach(f => {
          const lateTag = f.isLate ? `<span class="badge badge-Late" style="margin-left:6px;">TERLAMBAT</span>` : '';
          const timeInfo = f.modifiedDisplay ? `<div style="font-size:0.76rem;color:#64748b;">Diupload: ${escapeHtml(f.modifiedDisplay)}</div>` : '';
          html += `<li class="file-item">
            <div><a href="${escapeHtml(f.webViewLink || ps.webViewLink)}" target="_blank" rel="noopener">${escapeHtml(f.name)}</a>${lateTag}${timeInfo}</div>
            <span class="file-size">${escapeHtml(f.sizeHuman || '-')}</span>
          </li>`;
        });
        html += `</ul>`;
      }
      document.getElementById('modalBody').innerHTML = html;
      document.getElementById('detailModal').classList.add('open');
    }

    function closeModal() {
      document.getElementById('detailModal').classList.remove('open');
    }

    function openUploadPaperModal(groupNumber) {
      const sel = document.getElementById('upKelompok');
      if (sel && groupNumber) {
        sel.value = String(groupNumber);
      }
      const st = document.getElementById('uploadPaperStatus');
      if (st) {
        st.style.display = 'none';
        st.textContent = '';
      }
      document.getElementById('uploadPaperModal').classList.add('open');
    }

    function closeUploadModal() {
      document.getElementById('uploadPaperModal').classList.remove('open');
    }

    async function submitPaperUpload(ev) {
      ev.preventDefault();
      const form = document.getElementById('uploadPaperForm');
      const btn = document.getElementById('upSubmitBtn');
      const st = document.getElementById('uploadPaperStatus');
      if (!form || !btn || !st) return;

      btn.disabled = true;
      btn.textContent = 'Mengunggah...';
      st.style.display = 'block';
      st.style.color = '#1d4ed8';
      st.textContent = 'Sedang mengirim 3 item ke Google Drive...';

      try {
        const res = await fetch('/api/upload_paper.php', {
          method: 'POST',
          body: new FormData(form),
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
          st.style.color = '#dc2626';
          st.textContent = data.error || 'Gagal mengunggah.';
        } else {
          st.style.color = '#15803d';
          st.textContent = data.message || 'Berhasil diunggah!';
          form.reset();
          autoRefreshEnabled = true;
          await refreshData();
          setTimeout(() => closeUploadModal(), 1200);
        }
      } catch (err) {
        st.style.color = '#dc2626';
        st.textContent = 'Terjadi kesalahan jaringan saat mengunggah.';
      } finally {
        btn.disabled = false;
        btn.textContent = 'Kirim ke Google Drive';
      }
    }

    function renderDashboard(data) {
      if (!data || !data.groups) return;
      REKAP_DATA = data;

      const meta = data.meta || {};
      const summary = data.summary || {};
      const groups = data.groups || [];

      const lastCheckedEl = document.getElementById('lastCheckedText');
      if (lastCheckedEl && meta.lastCheckedDisplay) {
        lastCheckedEl.textContent = meta.lastCheckedDisplay;
      }
      const kpiTotal = document.getElementById('kpiTotalGroups');
      const kpiLengkap = document.getElementById('kpiLengkap');
      const kpiSebagian = document.getElementById('kpiSebagian');
      const kpiBelum = document.getElementById('kpiBelum');
      if (kpiTotal) kpiTotal.textContent = summary.totalGroups ?? 0;
      if (kpiLengkap) kpiLengkap.textContent = summary.lengkapCount ?? 0;
      if (kpiSebagian) kpiSebagian.textContent = summary.sebagianCount ?? 0;
      if (kpiBelum) kpiBelum.textContent = summary.belumCount ?? 0;

      const lengkap = groups.filter(g => g.status === 'Lengkap');
      const incomplete = groups.filter(g => g.status !== 'Lengkap');

      const lengkapTitle = document.getElementById('lengkapTitle');
      const lengkapChips = document.getElementById('lengkapChips');
      if (lengkapTitle) lengkapTitle.textContent = `Kelompok Sudah Lengkap (${lengkap.length})`;
      if (lengkapChips) {
        lengkapChips.innerHTML = lengkap.length === 0
          ? '<span style="color: var(--muted); font-size: 0.86rem;">Belum ada kelompok yang lengkap.</span>'
          : lengkap.map(g => `<button type="button" class="chip chip-green" onclick="openGroupModal('${escapeHtml(g.name)}')">${escapeHtml(g.name)} (${g.completedTasks}/${g.totalTasks})</button>`).join('');
      }

      const incTitle = document.getElementById('incompleteTitle');
      const incChips = document.getElementById('incompleteChips');
      if (incTitle) incTitle.textContent = `Perlu Dilengkapi / Belum (${incomplete.length})`;
      if (incChips) {
        incChips.innerHTML = incomplete.length === 0
          ? '<span style="color: var(--green-text); font-size: 0.86rem;">Semua kelompok sudah lengkap!</span>'
          : incomplete.map(g => {
              const cls = g.status === 'Belum' ? 'chip-red' : 'chip-amber';
              return `<button type="button" class="chip ${cls}" onclick="openGroupModal('${escapeHtml(g.name)}')">${escapeHtml(g.name)} (${g.completedTasks}/${g.totalTasks})</button>`;
            }).join('');
      }

      const tbody = document.querySelector('#rekapTable tbody');
      if (tbody) {
        tbody.innerHTML = groups.map(g => {
          const taskCells = (g.tasks || []).map(t => {
            const isIndv = t.isIndividual && t.membersTotal > 0;
            const cls = (t.done ? 'cell-done' : (t.partial ? 'cell-partial' : 'cell-todo')) + (t.hasLate ? ' cell-late' : '');
            const lateMark = t.hasLate ? ' ⚠' : '';
            const label = (isIndv
              ? (t.done ? `✓ ${t.membersDone}/${t.membersTotal}` : (t.partial ? `${t.membersDone}/${t.membersTotal}` : `✕ 0/${t.membersTotal}`))
              : (t.done ? `✓ ${t.fileCount}` : '✕')) + lateMark;
            const title = (isIndv
              ? `${t.name} (${t.membersDone}/${t.membersTotal} anggota, ${t.fileCount} file)`
              : `${t.name} (${t.fileCount} file)`) + (t.hasLate ? ' — ADA KETERLAMBATAN' : '');
            return `
              <td>
                <button
                  type="button"
                  class="cell-btn ${cls}"
                  title="${escapeHtml(title)}"
                  onclick="openTaskModal('${escapeHtml(g.name)}', ${Number(t.week)})"
                >${label}</button>
              </td>
            `;
          }).join('');
          const memberBlob = (g.members || []).map(m => `${m.nama || ''} ${m.npm || ''}`).join(' ').toLowerCase();
          const memberCountHtml = (g.members && g.members.length)
            ? `<div style="font-size:0.74rem;color:var(--muted);">${g.members.length} anggota</div>`
            : '';
          return `
            <tr data-name="${escapeHtml(g.name.toLowerCase() + ' ' + memberBlob)}" data-status="${escapeHtml(g.status)}">
              <td><a class="group-link" onclick="openGroupModal('${escapeHtml(g.name)}')">${escapeHtml(g.name)}</a>${memberCountHtml}</td>
              ${taskCells}
              <td>
                <div class="progress-wrap">
                  <div class="progress-bar"><div class="progress-fill" style="width: ${Number(g.completionPct)}%"></div></div>
                  <span>${g.completedTasks}/${g.totalTasks}</span>
                </div>
              </td>
              <td>
                <span class="badge badge-${escapeHtml(g.status)}">${escapeHtml(g.status)}</span>
                ${g.hasLate ? '<span class="badge badge-Late" style="margin-left:4px;">Terlambat</span>' : ''}
              </td>
            </tr>
          `;
        }).join('');
        applyFilters();
      }

      const paperBadge = document.getElementById('paperSummaryBadge');
      if (paperBadge) {
        paperBadge.textContent = `Lengkap: ${summary.paperLengkapCount ?? 0}/${summary.totalGroups ?? 0}`;
      }
      const paperTbody = document.querySelector('#paperTable tbody');
      if (paperTbody) {
        paperTbody.innerHTML = groups.map(g => {
          const ps = g.paperSubmission || {};
          return `
            <tr>
              <td style="position:static;text-align:left;border-right:none;"><a class="group-link" onclick="openPaperModal('${escapeHtml(g.name)}')">${escapeHtml(g.name)}</a></td>
              <td><span class="badge ${ps.hasLinkUpload ? 'badge-Lengkap' : 'badge-Belum'}">${ps.hasLinkUpload ? '✓ Sudah' : '✕ Belum'}</span></td>
              <td><span class="badge ${ps.hasLinkDocs ? 'badge-Lengkap' : 'badge-Belum'}">${ps.hasLinkDocs ? '✓ Sudah' : '✕ Belum'}</span></td>
              <td><span class="badge ${ps.hasFilePaper ? 'badge-Lengkap' : 'badge-Belum'}">${ps.hasFilePaper ? '✓ Sudah' : '✕ Belum'}</span></td>
              <td><strong>${ps.itemsDone ?? 0}/3</strong> (${ps.fileCount ?? 0} file)</td>
              <td>
                <span class="badge badge-${escapeHtml(ps.status || 'Belum')}">${escapeHtml(ps.status || 'Belum')}</span>
                ${ps.hasLate ? '<span class="badge badge-Late" style="margin-left:4px;">Terlambat</span>' : ''}
              </td>
              <td>
                <button type="button" class="filter-btn" style="padding:4px 10px;font-size:0.78rem;" onclick="openPaperModal('${escapeHtml(g.name)}')">Detail</button>
                <button type="button" class="btn btn-primary" style="padding:4px 10px;font-size:0.78rem;" onclick="openUploadPaperModal(${Number(g.number || 1)})">Upload</button>
              </td>
            </tr>
          `;
        }).join('');
      }
    }

    async function refreshData() {
      if (!autoRefreshEnabled) return;
      try {
        const res = await fetch('/api/rekap.php?t=' + Date.now(), { cache: 'no-store' });
        if (!res.ok) return;
        const fresh = await res.json();
        renderDashboard(fresh);
      } catch (err) {
        // Ignore transient network errors during background refresh
      }
    }

    const toggleBtn = document.getElementById('toggleRefreshBtn');
    const statusText = document.getElementById('autoRefreshStatus');
    if (toggleBtn && statusText) {
      toggleBtn.addEventListener('click', () => {
        autoRefreshEnabled = !autoRefreshEnabled;
        toggleBtn.textContent = autoRefreshEnabled ? 'Jeda' : 'Lanjut';
        statusText.textContent = autoRefreshEnabled ? 'Auto-refresh tiap 5 detik' : 'Auto-refresh dijeda';
        statusText.style.color = autoRefreshEnabled ? '#15803d' : '#64748b';
      });
    }

    function updateCountdown() {
      const card = document.getElementById('deadlineCard');
      const timerEl = document.getElementById('countdownTimer');
      const headingEl = document.getElementById('deadlineHeading');
      if (!card || !timerEl || !REKAP_DATA) return;

      const deadlineIso = (REKAP_DATA.meta && REKAP_DATA.meta.deadlineIso) || '2026-12-19T15:00:00+07:00';
      const targetMs = Date.parse(deadlineIso);
      const diffMs = targetMs - Date.now();

      if (diffMs <= 0) {
        card.classList.add('past');
        if (headingEl) headingEl.textContent = 'DEADLINE TERLEWAT (' + ((REKAP_DATA.meta && REKAP_DATA.meta.deadlineDisplay) || '19 Des 2026, 15:00:00 WIB') + ')';
        timerEl.textContent = 'TERLAMBAT';
        return;
      }

      card.classList.remove('past');
      const totalSec = Math.floor(diffMs / 1000);
      const days = Math.floor(totalSec / 86400);
      const hours = Math.floor((totalSec % 86400) / 3600);
      const mins = Math.floor((totalSec % 3600) / 60);
      const secs = totalSec % 60;
      const pad = n => String(n).padStart(2, '0');
      timerEl.textContent = `${days}h : ${pad(hours)}j : ${pad(mins)}m : ${pad(secs)}d`;
    }

    updateCountdown();
    setInterval(updateCountdown, 1000);
    setInterval(refreshData, 5000);

    // Dark Mode toggle with localStorage persistence
    const themeBtn = document.getElementById('themeToggleBtn');
    function applyTheme(theme) {
      const isDark = theme === 'dark';
      document.body.classList.toggle('dark', isDark);
      if (themeBtn) {
        themeBtn.textContent = isDark ? '☀️ Mode Terang' : '🌙 Mode Gelap';
      }
    }
    const savedTheme = localStorage.getItem('fernova_theme') || 'light';
    applyTheme(savedTheme);
    if (themeBtn) {
      themeBtn.addEventListener('click', () => {
        const next = document.body.classList.contains('dark') ? 'light' : 'dark';
        localStorage.setItem('fernova_theme', next);
        applyTheme(next);
      });
    }

    window.addEventListener('load', () => {
      const loader = document.getElementById('fernovaLoader');
      if (loader) {
        setTimeout(() => loader.classList.add('hidden'), 550);
      }
    });
    setTimeout(() => {
      const loader = document.getElementById('fernovaLoader');
      if (loader) loader.classList.add('hidden');
    }, 2200);
  </script>
</body>
</html>
