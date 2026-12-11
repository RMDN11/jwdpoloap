<?php
declare(strict_types=1);

$crmTitle = 'Automation Follow Up';

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/automation-followup.php';

crmAutomationEnsureTables($conn);

$tab = (string)($_GET['tab'] ?? 'prospects');
if (!in_array($tab, ['prospects', 'rules', 'templates', 'queue'], true)) {
    $tab = 'prospects';
}

$csrfToken = crmCsrfToken();
$currentUrl = htmlspecialchars($_SERVER['REQUEST_URI'] ?? ('index.php?' . http_build_query($_GET)));
$perPage = 15;
$currentPage = max(1, (int)($_GET['p'] ?? 1));

// Hitung statistik antrean
$statPending = crmCount($conn, "SELECT COUNT(*) AS total FROM crm_automation_queue WHERE status = 'pending'");
$statSentToday = crmCount($conn, "SELECT COUNT(*) AS total FROM crm_automation_queue WHERE status = 'sent' AND DATE(sent_at) = CURDATE()");
$statCancelled = crmCount($conn, "SELECT COUNT(*) AS total FROM crm_automation_queue WHERE status LIKE 'cancelled_%'");
$statRulesActive = crmCount($conn, "SELECT COUNT(*) AS total FROM crm_automation_rules WHERE is_active = 1");
$sleepSettings = crmAutomationGetSleepSettings($conn);

// Ambil rule aktif pertama untuk default form penjadwalan
$activeRuleId = 1;
$resRuleActive = $conn->query("SELECT id FROM crm_automation_rules WHERE is_active = 1 ORDER BY id ASC LIMIT 1");
if ($resRuleActive && ($rRow = $resRuleActive->fetch_assoc())) {
    $activeRuleId = (int)$rRow['id'];
}

// Ambil daftar template untuk dropdown
$templates = [];
$resTpl = $conn->query("SELECT id, name, content, description FROM crm_automation_templates ORDER BY id DESC");
if ($resTpl instanceof mysqli_result) {
    $templates = $resTpl->fetch_all(MYSQLI_ASSOC);
}

// Tab 1: Prospek Pemicu Log
$prospects = [];
$pfilter = (string)($_GET['pfilter'] ?? 'unpaid');
$cfilter = (string)($_GET['cfilter'] ?? $_GET['cat'] ?? 'all');
$qfilter = (string)($_GET['qfilter'] ?? 'all');
if (!in_array($qfilter, ['all', 'unscheduled', 'scheduled'], true)) {
    $qfilter = 'all';
}
$search = trim((string)($_GET['search'] ?? ''));
$countProspectsAll = 0;
$countProspectsUnscheduled = 0;
$countProspectsScheduled = 0;
if ($tab === 'prospects') {
    // Ambil pesan chat masuk terbaru per nomor WA secara real-time dari log_wa
    // Fokus pada chat masuk pemicu program:
    // 1. 'Bismillah, kak mau tanya detail program Tahfidz Private Online Jawwada'
    // 2. Berawalan 'Bismillah, perkenalkan nama saya...'
    // Serta variasi pemicu paket landing page dan antrean automasi aktif.
    $resP = $conn->query("
        SELECT l.id,
               l.nowa,
               l.nama,
               l.message AS last_message,
               l.created_at AS last_trigger_at,
               latest.trigger_count,
               latest.first_trigger_msg,
               latest.first_trigger_at,
               latest.history_text
        FROM log_wa l
        INNER JOIN (
            SELECT nowa,
                   MAX(id) AS max_id,
                   COUNT(*) AS trigger_count,
                   MIN(created_at) AS first_trigger_at,
                   SUBSTRING_INDEX(
                       GROUP_CONCAT(
                           CASE
                               WHEN LOWER(message) LIKE '%bismillah, kak mau tanya detail program tahfidz private online jawwada%'
                                 OR LOWER(message) LIKE 'bismillah%perkenalkan nama saya%'
                                 OR LOWER(message) LIKE '%perkenalkan nama saya%'
                                 OR LOWER(message) LIKE '%tahfidz cilik%'
                                 OR LOWER(message) LIKE '%menghafal pemula%'
                                 OR LOWER(message) LIKE '%menghafal lanjutan%'
                                 OR LOWER(message) LIKE '%penguatan hafalan%'
                                 OR LOWER(message) LIKE '%tahfidz private%'
                                 OR LOWER(message) LIKE '%tanya detail program tahfidz%'
                                 OR LOWER(message) LIKE '%ingin bergabung dengan program%'
                                 OR LOWER(message) LIKE '%ingin bergabung%'
                               THEN message
                               ELSE NULL
                           END
                           ORDER BY id ASC SEPARATOR '|||___|||'
                       ),
                       '|||___|||',
                       1
                   ) AS first_trigger_msg,
                   GROUP_CONCAT(DISTINCT
                       CASE
                           WHEN LOWER(message) LIKE '%tahfidz cilik%' THEN 'cilik'
                           WHEN LOWER(message) LIKE '%menghafal pemula%' THEN 'pemula'
                           WHEN LOWER(message) LIKE '%menghafal lanjutan%' OR LOWER(message) LIKE '%penguatan hafalan%' THEN 'lanjutan'
                           WHEN LOWER(message) LIKE '%daftar program%' OR LOWER(message) LIKE '%daftar sekarang%' OR LOWER(message) LIKE '%ingin bergabung%' THEN 'cta'
                           WHEN LOWER(message) LIKE 'bismillah%perkenalkan nama saya%' OR LOWER(message) LIKE '%perkenalkan nama saya%' THEN 'form_lead'
                           WHEN LOWER(message) LIKE '%tahfidz private%' OR LOWER(message) LIKE '%tanya detail%' THEN 'hero'
                           ELSE NULL
                       END
                       SEPARATOR ','
                   ) AS history_text
            FROM log_wa
            WHERE nowa IS NOT NULL AND nowa != ''
              AND nowa NOT LIKE '%88223053149%'
              AND nowa NOT LIKE '%248232064090227%'
              AND nowa NOT LIKE '%@g%'
              AND message NOT LIKE '[GRUP]%'
              AND message NOT LIKE '[PROMOSI]%'
              AND message NOT LIKE '[REMINDER]%'
              AND message != 'Data CSV/Manual'
            GROUP BY nowa
            HAVING first_trigger_msg IS NOT NULL OR nowa IN (SELECT nowa FROM crm_automation_queue)
        ) latest ON l.id = latest.max_id
        ORDER BY l.id DESC
        LIMIT 250
    ");

    if ($resP instanceof mysqli_result) {
        $rawProspects = $resP->fetch_all(MYSQLI_ASSOC);
        
        $existingQueue = [];
        $resQ = $conn->query("SELECT nowa, id, status, scheduled_at, trigger_source FROM crm_automation_queue ORDER BY (status = 'pending') DESC, scheduled_at ASC, id ASC");
        if ($resQ instanceof mysqli_result) {
            while ($qRow = $resQ->fetch_assoc()) {
                $normQ = crmProspectNormalizeNumber((string)$qRow['nowa']);
                if (!isset($existingQueue[$normQ])) {
                    $existingQueue[$normQ] = $qRow;
                }
            }
        }

        foreach ($rawProspects as $p) {
            $nowa = (string)$p['nowa'];
            if (crmAutomationIsOperationalNumber($nowa)) {
                continue;
            }

            $normalized = crmProspectNormalizeNumber($nowa);
            if ($normalized === '' || crmAutomationIsOperationalNumber($normalized)) {
                continue;
            }

            $hasPayment = crmAutomationHasReceivedPayment($conn, $nowa);

            if ($pfilter === 'unpaid' && $hasPayment) continue;
            if ($pfilter === 'paid' && !$hasPayment) continue;

            $lastMsg = (string)($p['last_message'] ?? '');
            $firstTriggerMsg = (string)($p['first_trigger_msg'] ?? '');
            $historyText = (string)($p['history_text'] ?? '');

            // Ekstrak nama asli calon peserta jika data nama di database masih default/kosong
            $nama = trim((string)($p['nama'] ?? ''));
            if ($nama === '' || $nama === 'Kak' || $nama === 'Tanpa Nama' || $nama === 'Unknown') {
                if (preg_match('/(?:perkenalkan nama saya|nama saya|nama sy)\s+([A-Za-z]+)/i', $firstTriggerMsg, $mName)
                    || preg_match('/(?:perkenalkan nama saya|nama saya|nama sy)\s+([A-Za-z]+)/i', $lastMsg, $mName)) {
                    $nama = ucfirst(strtolower(trim($mName[1])));
                } else {
                    $nama = 'Kak';
                }
            }

            // Validasi apakah pesan prospek cocok dengan pola pemicu aturan aktif
            $matchedRule = !empty($firstTriggerMsg) ? crmAutomationFindMatchingTrigger($conn, $firstTriggerMsg) : null;
            if (!$matchedRule && !empty($lastMsg)) {
                $matchedRule = crmAutomationFindMatchingTrigger($conn, $lastMsg);
            }

            $qData = $existingQueue[$normalized] ?? null;

            // Jika tidak ada antrean follow-up dan tidak cocok dengan rules pemicu aktif, jangan tampilkan di prospek
            if (!$qData && !$matchedRule) {
                continue;
            }

            // Klasifikasikan kategori berdasarkan rule yang cocok
            if ($matchedRule) {
                $catKey = (string)($matchedRule['category'] ?? 'general');
                $category = crmAutomationClassifyLpLead($matchedRule['trigger_keyword'] ?: $catKey);
                if ($catKey === 'form_lead') {
                    $category = [
                        'key' => 'form_lead',
                        'label' => 'Bismillah Nama LP',
                        'color' => '#0284c7',
                        'bg' => '#e0f2fe',
                        'icon' => 'fa-user-pen',
                    ];
                } elseif (!empty($matchedRule['name']) && $category['key'] === 'general') {
                    $category['label'] = $matchedRule['name'];
                }
            } else {
                $category = crmAutomationClassifyLpLead($firstTriggerMsg ?: $lastMsg);
            }

            // Filter kategori: 'all' menampilkan semua prospek chat masuk terbaru
            if ($cfilter !== 'all' && $category['key'] !== $cfilter) {
                continue;
            }

            // Filter pencarian nama / nomor WhatsApp
            if ($search !== '') {
                $searchLower = mb_strtolower($search);
                $searchDigits = preg_replace('/\D/', '', $search);
                $nowaDigits = preg_replace('/\D/', '', $nowa);
                $nowaMatch = ($searchDigits !== '' && str_contains($nowaDigits, $searchDigits));
                $nameMatch = str_contains(mb_strtolower($nama), $searchLower);
                $msgMatch = str_contains(mb_strtolower($lastMsg), $searchLower);
                if (!$nowaMatch && !$nameMatch && !$msgMatch) {
                    continue;
                }
            }

            // Status antrean saat ini
            $isScheduled = ($qData && (string)($qData['status'] ?? '') === 'pending');

            // Hitung statistik untuk filter antrean
            $countProspectsAll++;
            if ($isScheduled) {
                $countProspectsScheduled++;
            } else {
                $countProspectsUnscheduled++;
            }

            // Filter antrean yang belum terjadwal / sudah terjadwal
            if ($qfilter === 'unscheduled' && $isScheduled) {
                continue;
            }
            if ($qfilter === 'scheduled' && !$isScheduled) {
                continue;
            }

            $prospects[] = [
                'nowa' => $nowa,
                'nama' => $nama,
                'last_trigger_at' => $p['last_trigger_at'],
                'first_trigger_msg' => $firstTriggerMsg,
                'trigger_count' => (int)$p['trigger_count'],
                'last_message' => $lastMsg,
                'category' => $category,
                'has_payment' => $hasPayment,
                'queue' => $qData,
                'is_scheduled' => $isScheduled,
            ];
        }
    }
}

// Tab 2: Rules
$rules = [];
if ($tab === 'rules') {
    $resRules = $conn->query("
        SELECT r.*, t.name AS template_name 
        FROM crm_automation_rules r 
        LEFT JOIN crm_automation_templates t ON t.id = r.template_id 
        ORDER BY r.id DESC
    ");
    if ($resRules instanceof mysqli_result) {
        $rules = $resRules->fetch_all(MYSQLI_ASSOC);
    }
}

// Tab 4: Queue
$queueItems = [];
$totalQueue = 0;
$totalPagesQueue = 1;
$pageQueue = 1;
$pagedQueue = [];

if ($tab === 'queue') {
    $filterStatus = (string)($_GET['qstatus'] ?? 'all');
    $whereStatus = "1=1";
    if ($filterStatus === 'pending') $whereStatus = "q.status = 'pending'";
    elseif ($filterStatus === 'sent') $whereStatus = "q.status = 'sent'";
    elseif ($filterStatus === 'cancelled') $whereStatus = "q.status LIKE 'cancelled_%'";
    elseif ($filterStatus === 'failed') $whereStatus = "q.status = 'failed'";

    $whereSearch = "1=1";
    if ($search !== '') {
        $escapedSearch = $conn->real_escape_string($search);
        $whereSearch = "(q.nowa LIKE '%{$escapedSearch}%' OR q.nama LIKE '%{$escapedSearch}%')";
    }

    $whereClause = "{$whereStatus} AND {$whereSearch}";
    $totalQueue = crmCount($conn, "SELECT COUNT(*) AS total FROM crm_automation_queue q WHERE {$whereClause}");
    $totalPagesQueue = max(1, (int)ceil($totalQueue / $perPage));
    $pageQueue = min($currentPage, $totalPagesQueue);
    $offsetQueue = ($pageQueue - 1) * $perPage;

    $orderQueue = "ORDER BY (q.status = 'pending') DESC, q.scheduled_at ASC, q.id ASC";
    if ($filterStatus === 'sent') {
        $orderQueue = "ORDER BY q.sent_at DESC, q.id DESC";
    } elseif ($filterStatus === 'cancelled' || $filterStatus === 'failed') {
        $orderQueue = "ORDER BY q.id DESC";
    }

    $resQueue = $conn->query("
        SELECT q.*, r.name AS rule_name, t.name AS template_name
        FROM crm_automation_queue q
        LEFT JOIN crm_automation_rules r ON r.id = q.rule_id
        LEFT JOIN crm_automation_templates t ON t.id = q.template_id
        WHERE {$whereClause}
        {$orderQueue}
        LIMIT {$offsetQueue}, {$perPage}
    ");
    if ($resQueue instanceof mysqli_result) {
        $pagedQueue = $resQueue->fetch_all(MYSQLI_ASSOC);
    }
}

// Helper pagination
function crmRenderPagination(int $currentPage, int $totalPages, int $totalItems, int $perPage, array $baseParams): string
{
    if ($totalItems <= 0) {
        return '';
    }

    $startItem = ($currentPage - 1) * $perPage + 1;
    $endItem = min($totalItems, $currentPage * $perPage);

    $html = '<div class="crm-pagination">';
    $html .= '<div class="crm-pagination-info">Menampilkan <strong>' . $startItem . '-' . $endItem . '</strong> dari <strong>' . $totalItems . '</strong> data</div>';

    if ($totalPages > 1) {
        $html .= '<div class="crm-pagination-links">';

        // Prev
        $prevParams = array_merge($baseParams, ['p' => max(1, $currentPage - 1)]);
        $prevUrl = 'index.php?' . http_build_query($prevParams);
        $prevDisabled = ($currentPage <= 1) ? ' disabled' : '';
        $html .= '<a href="' . ($currentPage <= 1 ? '#' : htmlspecialchars($prevUrl)) . '" class="crm-page-btn' . $prevDisabled . '"><i class="fa-solid fa-chevron-left"></i> Prev</a>';

        // Page numbers
        $startPage = max(1, $currentPage - 2);
        $endPage = min($totalPages, $currentPage + 2);

        if ($startPage > 1) {
            $p1Params = array_merge($baseParams, ['p' => 1]);
            $html .= '<a href="index.php?' . htmlspecialchars(http_build_query($p1Params)) . '" class="crm-page-btn">1</a>';
            if ($startPage > 2) {
                $html .= '<span class="crm-page-dots">...</span>';
            }
        }

        for ($p = $startPage; $p <= $endPage; $p++) {
            $pParams = array_merge($baseParams, ['p' => $p]);
            $activeClass = ($p === $currentPage) ? ' active' : '';
            $html .= '<a href="index.php?' . htmlspecialchars(http_build_query($pParams)) . '" class="crm-page-btn' . $activeClass . '">' . $p . '</a>';
        }

        if ($endPage < $totalPages) {
            if ($endPage < $totalPages - 1) {
                $html .= '<span class="crm-page-dots">...</span>';
            }
            $pEndParams = array_merge($baseParams, ['p' => $totalPages]);
            $html .= '<a href="index.php?' . htmlspecialchars(http_build_query($pEndParams)) . '" class="crm-page-btn">' . $totalPages . '</a>';
        }

        // Next
        $nextParams = array_merge($baseParams, ['p' => min($totalPages, $currentPage + 1)]);
        $nextUrl = 'index.php?' . http_build_query($nextParams);
        $nextDisabled = ($currentPage >= $totalPages) ? ' disabled' : '';
        $html .= '<a href="' . ($currentPage >= $totalPages ? '#' : htmlspecialchars($nextUrl)) . '" class="crm-page-btn' . $nextDisabled . '">Next <i class="fa-solid fa-chevron-right"></i></a>';

        $html .= '</div>';
    }

    $html .= '</div>';
    return $html;
}

// Hitung data pagination per tab
$totalProspects = count($prospects);
$totalPagesProspects = max(1, (int)ceil($totalProspects / $perPage));
$pageProspects = min($currentPage, $totalPagesProspects);
$pagedProspects = array_slice($prospects, ($pageProspects - 1) * $perPage, $perPage);

$totalRules = count($rules);
$totalPagesRules = max(1, (int)ceil($totalRules / $perPage));
$pageRules = min($currentPage, $totalPagesRules);
$pagedRules = array_slice($rules, ($pageRules - 1) * $perPage, $perPage);

if ($tab !== 'queue') {
    $totalQueue = count($queueItems);
    $totalPagesQueue = max(1, (int)ceil($totalQueue / $perPage));
    $pageQueue = min($currentPage, $totalPagesQueue);
    $pagedQueue = array_slice($queueItems, ($pageQueue - 1) * $perPage, $perPage);
}
?>

<div class="crm-auto-workspace">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:14px">
        <div>
            <h1 style="margin:0;font-size:20px;font-weight:800;color:#0f172a">Automation Follow Up</h1>
            <span style="font-size:12px;color:#64748b">Otomasi pesan prospek baru & jam istirahat</span>
        </div>
        <div style="display:flex;align-items:center;gap:8px">
            <span style="background:<?= $sleepSettings['enabled'] ? '#ecfdf5' : '#f1f5f9' ?>;color:<?= $sleepSettings['enabled'] ? '#047857' : '#64748b' ?>;border:1px solid <?= $sleepSettings['enabled'] ? '#a7f3d0' : '#e2e8f0' ?>;font-size:11px;font-weight:700;padding:4px 10px;border-radius:20px;display:inline-flex;align-items:center;gap:5px">
                <i class="fa-solid fa-moon"></i> Istirahat <?= htmlspecialchars($sleepSettings['start']) ?> &ndash; <?= htmlspecialchars($sleepSettings['end']) ?> WIB
            </span>
            <button type="button" id="btnOpenSleepModal" style="background:#fff;border:1px solid #cbd5e1;padding:4px 12px;border-radius:8px;font-size:11px;font-weight:600;color:#334155;cursor:pointer">
                <i class="fa-solid fa-gear"></i> Atur
            </button>
        </div>
    </div>

    <!-- Alert Banner: Mode Closing Pendaftaran Hari Ini -->
    <div style="background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%); border: 1px solid #fde68a; border-radius: 10px; padding: 10px 16px; margin-bottom: 14px; display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;">
        <div style="display: flex; align-items: center; gap: 10px;">
            <div style="width: 32px; height: 32px; border-radius: 8px; background: #d97706; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 15px; flex-shrink: 0;">
                <i class="fa-solid fa-bullhorn"></i>
            </div>
            <div>
                <div style="font-size: 13px; font-weight: 700; color: #92400e;">
                    Pendaftaran Ditutup Hari Ini &mdash; Alur Closing Spesial Siap Digunakan!
                </div>
                <div style="font-size: 11.5px; color: #b45309;">
                    Gunakan tombol <span style="background: #fef08a; padding: 1px 6px; border-radius: 4px; font-weight: 600; color: #854d0e;"><i class="fa-solid fa-bolt" style="color:#d97706;"></i> Atur Jadwal Follow-Up</span> pada prospek untuk menjadwalkan pesan closing (Siang, Sore, Malam) dengan Anti-Ban Spintax berbobot tinggi.
                </div>
            </div>
        </div>
        <div style="display: flex; gap: 8px; align-items: center;">
            <span style="font-size: 11px; font-weight: 700; color: #92400e; background: #fff; border: 1px solid #fde68a; padding: 4px 10px; border-radius: 20px;">
                <i class="fa-solid fa-shield-halved" style="color: #16a34a;"></i> 100% Anti-Banned Safe
            </span>
        </div>
    </div>

    <!-- Minimalist Pipeline Bar -->
    <div class="crm-pipeline-bar">
        <div class="crm-pipeline-steps">
            <span style="font-weight:700;color:#166534;margin-right:4px;"><i class="fa-solid fa-bolt"></i> Alur:</span>
            <span class="crm-pipeline-step-badge">1. Welcome 2m</span>
            <span class="crm-pipeline-arrow">&rarr;</span>
            <span class="crm-pipeline-step-badge">2. FU 45m</span>
            <span class="crm-pipeline-arrow">&rarr;</span>
            <span class="crm-pipeline-step-badge">3. FU 4j</span>
            <span class="crm-pipeline-arrow">&rarr;</span>
            <span class="crm-pipeline-step-badge">4. H+1</span>
            <span class="crm-pipeline-arrow">&rarr;</span>
            <span class="crm-pipeline-step-badge">5. H+3</span>
            <span class="crm-pipeline-arrow">&rarr;</span>
            <span class="crm-pipeline-step-badge">6. H+7</span>
        </div>
        <span class="crm-pipeline-shield">
            <i class="fa-solid fa-shield-halved"></i> Stop otomatis saat balas/bayar
        </span>
    </div>

    <!-- Stat Grid -->
    <div class="crm-stat-grid">
        <div class="crm-stat-card">
            <div class="crm-stat-header">
                <span>Antrean Pending</span>
                <div class="crm-stat-icon stat-icon-amber"><i class="fa-solid fa-clock"></i></div>
            </div>
            <strong><?= number_format($statPending) ?></strong>
            <small class="crm-stat-hint">Menunggu jadwal kirim</small>
        </div>
        <div class="crm-stat-card">
            <div class="crm-stat-header">
                <span>Terkirim Hari Ini</span>
                <div class="crm-stat-icon stat-icon-emerald"><i class="fa-solid fa-paper-plane"></i></div>
            </div>
            <strong><?= number_format($statSentToday) ?></strong>
            <small class="crm-stat-hint">Follow-up terkirim sukses</small>
        </div>
        <div class="crm-stat-card">
            <div class="crm-stat-header">
                <span>Batal (User Balas/Pay)</span>
                <div class="crm-stat-icon stat-icon-slate"><i class="fa-solid fa-shield-halved"></i></div>
            </div>
            <strong><?= number_format($statCancelled) ?></strong>
            <small class="crm-stat-hint">Dibatalkan otomatis</small>
        </div>
        <div class="crm-stat-card">
            <div class="crm-stat-header">
                <span>Aturan Aktif</span>
                <div class="crm-stat-icon stat-icon-blue"><i class="fa-solid fa-bolt"></i></div>
            </div>
            <strong><?= number_format($statRulesActive) ?></strong>
            <small class="crm-stat-hint">Pola pemicu alur</small>
        </div>
    </div>

    <!-- Tabs Nav with Count Pills -->
    <nav class="crm-tabs-nav" aria-label="Tab Automasi">
        <a href="?page=automation-followup&tab=prospects" class="crm-tab-btn <?= $tab === 'prospects' ? 'active' : '' ?>">
            <i class="fa-solid fa-users-viewfinder"></i>
            <span>Log Prospek</span>
            <span class="crm-tab-pill"><?= number_format(count($prospects)) ?></span>
        </a>
        <a href="?page=automation-followup&tab=rules" class="crm-tab-btn <?= $tab === 'rules' ? 'active' : '' ?>">
            <i class="fa-solid fa-list-check"></i>
            <span>Pola Pemicu (Rules)</span>
            <span class="crm-tab-pill"><?= number_format($statRulesActive) ?></span>
        </a>
        <a href="?page=automation-followup&tab=templates" class="crm-tab-btn <?= $tab === 'templates' ? 'active' : '' ?>">
            <i class="fa-regular fa-file-lines"></i>
            <span>Template</span>
            <span class="crm-tab-pill"><?= number_format(count($templates)) ?></span>
        </a>
        <a href="?page=automation-followup&tab=queue" class="crm-tab-btn <?= $tab === 'queue' ? 'active' : '' ?>">
            <i class="fa-solid fa-clock"></i>
            <span>Antrean</span>
            <span class="crm-tab-pill" style="<?= $statPending > 0 ? 'background: #fef3c7; color: #92400e;' : '' ?>"><?= number_format($statPending) ?></span>
        </a>
    </nav>

    <!-- Tab 1: Prospects Log -->
    <?php if ($tab === 'prospects'): ?>
        <div class="crm-card">
            <div class="crm-card-header">
                <div>
                    <h2>Log Prospek Masuk</h2>
                    <p class="crm-card-subtitle">Kontak masuk via WhatsApp. Pilih kontak untuk jadwalkan alur follow-up otomatis.</p>
                </div>
                <div class="crm-header-actions">
                    <form method="GET" action="index.php" class="crm-search-form">
                        <input type="hidden" name="page" value="automation-followup">
                        <input type="hidden" name="tab" value="prospects">
                        <input type="hidden" name="pfilter" value="<?= htmlspecialchars($pfilter) ?>">
                        <input type="hidden" name="cfilter" value="<?= htmlspecialchars($cfilter) ?>">
                        <input type="hidden" name="qfilter" value="<?= htmlspecialchars($qfilter) ?>">
                        <div class="crm-search-input-wrap">
                            <i class="fa-solid fa-magnifying-glass"></i>
                            <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Cari nama / no WA..." class="form-control crm-search-input">
                        </div>
                        <button type="submit" class="btn-secondary crm-btn-search">Cari</button>
                        <?php if ($search !== ''): ?>
                            <a href="?page=automation-followup&tab=prospects&pfilter=<?= urlencode($pfilter) ?>&cfilter=<?= urlencode($cfilter) ?>&qfilter=<?= urlencode($qfilter) ?>" class="btn-secondary crm-btn-clear" title="Reset pencarian"><i class="fa-solid fa-xmark"></i></a>
                        <?php endif; ?>
                    </form>
                    <a href="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? ('?page=automation-followup&tab=prospects')) ?>" class="btn-secondary crm-btn-refresh" title="Muat ulang data terbaru">
                        <i class="fa-solid fa-arrows-rotate"></i>
                    </a>
                </div>
            </div>

            <!-- Unified Filter Toolbar: Antrean & Finance Status -->
            <div class="crm-filter-toolbar">
                <div class="crm-filter-group">
                    <span class="crm-filter-label"><i class="fa-solid fa-clock-rotate-left"></i> Antrean:</span>
                    <?php
                    $baseQParams = ['page' => 'automation-followup', 'tab' => 'prospects', 'pfilter' => $pfilter, 'cfilter' => $cfilter];
                    if ($search !== '') $baseQParams['search'] = $search;
                    ?>
                    <a href="?<?= http_build_query(array_merge($baseQParams, ['qfilter' => 'unscheduled'])) ?>" class="crm-filter-chip <?= $qfilter === 'unscheduled' ? 'active alert-chip' : '' ?>" title="Tampilkan prospek yang antreannya belum terjadwal">
                        <i class="fa-regular fa-circle-dot"></i> Belum Terjadwal
                        <span class="crm-chip-count <?= $qfilter === 'unscheduled' ? 'active-count' : '' ?>"><?= number_format($countProspectsUnscheduled) ?></span>
                    </a>
                    <a href="?<?= http_build_query(array_merge($baseQParams, ['qfilter' => 'scheduled'])) ?>" class="crm-filter-chip <?= $qfilter === 'scheduled' ? 'active success-chip' : '' ?>" title="Tampilkan prospek yang sudah memiliki antrean pending">
                        <i class="fa-solid fa-circle-check"></i> Sudah Terjadwal
                        <span class="crm-chip-count <?= $qfilter === 'scheduled' ? 'active-count' : '' ?>"><?= number_format($countProspectsScheduled) ?></span>
                    </a>
                    <a href="?<?= http_build_query(array_merge($baseQParams, ['qfilter' => 'all'])) ?>" class="crm-filter-chip <?= $qfilter === 'all' ? 'active' : '' ?>" title="Tampilkan semua status antrean">
                        Semua
                        <span class="crm-chip-count"><?= number_format($countProspectsAll) ?></span>
                    </a>
                </div>

                <div class="crm-filter-divider"></div>

                <div class="crm-filter-group">
                    <span class="crm-filter-label"><i class="fa-solid fa-file-invoice-dollar"></i> Finance:</span>
                    <?php
                    $baseFParams = ['page' => 'automation-followup', 'tab' => 'prospects', 'qfilter' => $qfilter, 'cfilter' => $cfilter];
                    if ($search !== '') $baseFParams['search'] = $search;
                    ?>
                    <a href="?<?= http_build_query(array_merge($baseFParams, ['pfilter' => 'unpaid'])) ?>" class="crm-filter-chip <?= $pfilter === 'unpaid' ? 'active' : '' ?>">
                        <i class="fa-solid fa-filter"></i> Belum Finance
                    </a>
                    <a href="?<?= http_build_query(array_merge($baseFParams, ['pfilter' => 'paid'])) ?>" class="crm-filter-chip <?= $pfilter === 'paid' ? 'active' : '' ?>">
                        <i class="fa-solid fa-circle-check"></i> Sudah Finance
                    </a>
                    <a href="?<?= http_build_query(array_merge($baseFParams, ['pfilter' => 'all'])) ?>" class="crm-filter-chip <?= $pfilter === 'all' ? 'active' : '' ?>">
                        Semua
                    </a>
                </div>
            </div>

            <!-- Category Filter from Landing Page -->
            <div class="crm-category-filter-bar">
                <span class="crm-filter-label">
                    <i class="fa-solid fa-tags"></i> Kategori:
                </span>
                <?php
                $baseCParams = ['page' => 'automation-followup', 'tab' => 'prospects', 'pfilter' => $pfilter, 'qfilter' => $qfilter];
                if ($search !== '') $baseCParams['search'] = $search;
                ?>
                <a href="?<?= http_build_query(array_merge($baseCParams, ['cfilter' => 'all'])) ?>" class="crm-cat-pill <?= $cfilter === 'all' ? 'active' : '' ?>">
                    Semua
                </a>
                <a href="?<?= http_build_query(array_merge($baseCParams, ['cfilter' => 'general'])) ?>" class="crm-cat-pill <?= $cfilter === 'general' ? 'active' : '' ?>">
                    Tanya Detail
                </a>
                <a href="?<?= http_build_query(array_merge($baseCParams, ['cfilter' => 'form_lead'])) ?>" class="crm-cat-pill <?= $cfilter === 'form_lead' ? 'active' : '' ?>">
                    Form Nama LP
                </a>
                <a href="?<?= http_build_query(array_merge($baseCParams, ['cfilter' => 'pemula'])) ?>" class="crm-cat-pill <?= $cfilter === 'pemula' ? 'active' : '' ?>">Menghafal Pemula</a>
                <a href="?<?= http_build_query(array_merge($baseCParams, ['cfilter' => 'lanjutan'])) ?>" class="crm-cat-pill <?= $cfilter === 'lanjutan' ? 'active' : '' ?>">Lanjutan & Muroja'ah</a>
                <a href="?<?= http_build_query(array_merge($baseCParams, ['cfilter' => 'cilik'])) ?>" class="crm-cat-pill <?= $cfilter === 'cilik' ? 'active' : '' ?>">Tahfidz Cilik</a>
                <a href="?<?= http_build_query(array_merge($baseCParams, ['cfilter' => 'cta'])) ?>" class="crm-cat-pill <?= $cfilter === 'cta' ? 'active' : '' ?>">Pendaftaran CTA</a>
            </div>

            <div class="crm-table-container">
                <table class="crm-table">
                    <thead>
                        <tr>
                            <th>Kontak</th>
                            <th>Pemicu</th>
                            <th>Finance</th>
                            <th>Antrean</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($prospects)): ?>
                            <tr>
                                <td colspan="5" style="text-align: center; color: #64748b; padding: 2.5rem 1rem;">
                                    <i class="fa-solid fa-inbox" style="font-size: 2rem; color: #cbd5e1; margin-bottom: 0.5rem; display: block;"></i>
                                    <div>Tidak ada kontak prospek pada filter ini.</div>
                                    <?php if ($search !== '' || $cfilter !== 'all' || $pfilter !== 'all'): ?>
                                        <div style="margin-top: 0.75rem;">
                                            <a href="?page=automation-followup&tab=prospects&pfilter=all&cfilter=all" class="btn-secondary" style="font-size: 0.75rem; display: inline-flex; align-items: center; gap: 0.35rem;">
                                                <i class="fa-solid fa-rotate-left"></i> Reset Semua Filter
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($pagedProspects as $item): ?>
                                <tr id="row-p-<?= preg_replace('/\D/', '', $item['nowa']) ?>">
                                    <td>
                                        <div class="crm-contact-cell">
                                            <div class="crm-avatar">
                                                <?= htmlspecialchars(mb_strtoupper(mb_substr($item['nama'], 0, 1))) ?>
                                            </div>
                                            <div class="crm-contact-info">
                                                <?php
                                                    $gcNorm = crmProspectNormalizeNumber($item['nowa']);
                                                    if (!isset($gcSavedMap)) {
                                                        $gcSavedMap = [];
                                                        $gcNextDefaultLabel = '';
                                                        try {
                                                            require_once __DIR__ . '/../config/google-contacts.php';
                                                            $gcNextDefaultLabel = crmContactSyncPeekNextDefaultLabel($conn);
                                                            $gcRes = $conn->query("SELECT nowa, contact_label, status, seq_no, period_key FROM crm_google_contacts");
                                                            if ($gcRes) {
                                                                while ($gcRow = $gcRes->fetch_assoc()) {
                                                                    $gcSavedMap[crmProspectNormalizeNumber((string)$gcRow['nowa'])] = $gcRow;
                                                                }
                                                            }
                                                        } catch (\Throwable $e) {
                                                            $gcSavedMap = [];
                                                        }
                                                    }
                                                    $gcSaved = $gcSavedMap[$gcNorm] ?? null;
                                                    // Label default: nomor urut asli kontak ini bila sudah ada, atau urutan berikutnya bila belum.
                                                    $gcDefLabel = ($gcSaved && function_exists('crmContactSyncFormatLabel'))
                                                        ? crmContactSyncFormatLabel((int)$gcSaved['seq_no'], (string)$gcSaved['period_key'])
                                                        : (string)($gcNextDefaultLabel ?? '');
                                                ?>
                                                <span class="crm-contact-name">
                                                    <?= htmlspecialchars($item['nama']) ?>
                                                    <?php if ($gcSaved && !empty($gcSaved['contact_label'])): ?>
                                                        <span style="font-size:11px;font-weight:600;color:<?= ($gcSaved['status'] ?? '') === 'synced' ? '#166534' : '#64748b' ?>;">(<?= htmlspecialchars((string)$gcSaved['contact_label']) ?>)</span>
                                                    <?php endif; ?>
                                                </span>
                                                <div class="crm-contact-wa-wrap">
                                                    <a href="https://wa.me/<?= htmlspecialchars(crmProspectNormalizeNumber($item['nowa'])) ?>" target="_blank" rel="noopener noreferrer" class="crm-contact-wa" title="Buka obrolan di WhatsApp">
                                                        <i class="fa-brands fa-whatsapp"></i>
                                                        <span><?= htmlspecialchars($item['nowa']) ?></span>
                                                    </a>
                                                    <button type="button" class="btn-copy-wa" onclick="crmCopyWaNumber('<?= htmlspecialchars(crmProspectNormalizeNumber($item['nowa'])) ?>', this)" title="Salin nomor WhatsApp">
                                                        <i class="fa-regular fa-copy"></i>
                                                    </button>
                                                    <button type="button" data-nowa="<?= htmlspecialchars((string)$item['nowa'], ENT_QUOTES) ?>" data-nama="<?= htmlspecialchars((string)$item['nama'], ENT_QUOTES) ?>" data-def="<?= htmlspecialchars($gcDefLabel, ENT_QUOTES) ?>" data-saved="<?= htmlspecialchars((string)($gcSaved['contact_label'] ?? ''), ENT_QUOTES) ?>" onclick="crmOpenSaveContactModal(this)" title="Simpan kontak pendaftar ke Google Contacts" style="white-space:nowrap;width:auto;height:24px;padding:0 8px;border-radius:6px;border:1px solid #bbf7d0;background:#f0fdf4;color:#166534;font-size:11px;font-weight:600;display:inline-flex;align-items:center;gap:4px;cursor:pointer;">
                                                        <i class="fa-solid fa-address-book"></i> Simpan Kontak
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <div style="display: flex; flex-direction: column; gap: 0.25rem;">
                                            <div style="display: flex; align-items: center; gap: 0.35rem; flex-wrap: wrap;">
                                                <span style="display: inline-flex; align-items: center; gap: 0.3rem; font-size: 0.7rem; font-weight: 600; padding: 0.15rem 0.5rem; border-radius: 9999px; background: <?= htmlspecialchars($item['category']['bg']) ?>; color: <?= htmlspecialchars($item['category']['color']) ?>;">
                                                    <i class="fa-solid <?= htmlspecialchars($item['category']['icon']) ?>"></i>
                                                    <?= htmlspecialchars($item['category']['label']) ?>
                                                </span>
                                                <span style="font-size: 0.72rem; color: #64748b;" title="Waktu chat terbaru: <?= htmlspecialchars($item['last_trigger_at']) ?>">
                                                    <i class="fa-regular fa-clock"></i> <?= date('d/m/Y H:i', strtotime($item['last_trigger_at'])) ?>
                                                </span>
                                            </div>
                                            <?php if (!empty($item['last_message']) || !empty($item['first_trigger_msg'])): ?>
                                                <details class="crm-msg-details">
                                                    <summary class="crm-msg-toggle" title="Klik untuk membuka/membaca detail pesan WhatsApp">
                                                        <i class="fa-regular fa-comment-dots"></i>
                                                        <span>Buka Pesan</span>
                                                        <i class="fa-solid fa-chevron-down crm-msg-arrow"></i>
                                                    </summary>
                                                    <div class="crm-msg-expanded">
                                                        <?php if (!empty($item['last_message'])): ?>
                                                            <div class="crm-msg-quote" title="<?= htmlspecialchars($item['last_message']) ?>">
                                                                &ldquo;<?= htmlspecialchars($item['last_message']) ?>&rdquo;
                                                            </div>
                                                        <?php endif; ?>
                                                        <?php if (!empty($item['first_trigger_msg']) && $item['first_trigger_msg'] !== $item['last_message']): ?>
                                                            <div style="font-size: 0.68rem; color: #64748b; margin-top: 0.35rem; font-style: italic;" title="<?= htmlspecialchars($item['first_trigger_msg']) ?>">
                                                                <strong>Pemicu awal:</strong> &ldquo;<?= htmlspecialchars($item['first_trigger_msg']) ?>&rdquo;
                                                            </div>
                                                        <?php endif; ?>
                                                    </div>
                                                </details>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="crm-finance-cell">
                                            <?php if ($item['has_payment']): ?>
                                                <span class="badge-icon-finance badge-finance-paid" title="Terdata Finance">
                                                    <i class="fa-solid fa-file-invoice-dollar"></i>
                                                </span>
                                                <form action="index.php?page=automation-followup" method="POST" style="margin: 0; display: inline-flex;">
                                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                                    <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
                                                    <input type="hidden" name="action" value="toggle_finance_status">
                                                    <input type="hidden" name="nowa" value="<?= htmlspecialchars($item['nowa']) ?>">
                                                    <input type="hidden" name="status" value="unpaid">
                                                    <button type="submit" class="btn-icon-finance btn-finance-undo" onclick="return confirm('Ubah status finance kontak ini menjadi Belum Diisi Finance?');" title="Kembalikan status menjadi Belum Diisi Finance" aria-label="Ke Belum">
                                                        <i class="fa-solid fa-rotate-left"></i>
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <span class="badge-icon-finance badge-finance-unpaid" title="Belum Diisi Finance">
                                                    <i class="fa-regular fa-clock"></i>
                                                </span>
                                                <form action="index.php?page=automation-followup" method="POST" style="margin: 0; display: inline-flex;">
                                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                                    <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
                                                    <input type="hidden" name="action" value="toggle_finance_status">
                                                    <input type="hidden" name="nowa" value="<?= htmlspecialchars($item['nowa']) ?>">
                                                    <input type="hidden" name="status" value="paid">
                                                    <button type="submit" class="btn-icon-finance btn-finance-mark" onclick="return confirm('Ubah status finance kontak ini menjadi Sudah? Antrean follow up pending akan dihentikan otomatis.');" title="Tandai Sudah Diisi Finance" aria-label="Tandai Sudah">
                                                        <i class="fa-solid fa-circle-check"></i>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if ($item['is_scheduled']): ?>
                                            <?php $isAuto = (($item['queue']['trigger_source'] ?? '') === 'auto_webhook'); ?>
                                            <?php if ($isAuto): ?>
                                                <span class="badge-status badge-sent" style="background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0;" title="Terjadwal otomatis via Webhook WhatsApp saat chat baru masuk">
                                                    <i class="fa-solid fa-bolt"></i> Terjadwal (Otomatis)
                                                </span>
                                                <div style="font-size: 0.68rem; color: #64748b; margin-top: 2px;">
                                                    <i class="fa-regular fa-clock"></i> <?= date('d/m H:i', strtotime($item['queue']['scheduled_at'])) ?>
                                                </div>
                                            <?php else: ?>
                                                <span class="badge-status badge-pending" title="Terjadwal manual">
                                                    <i class="fa-solid fa-calendar-check"></i> <?= date('d/m H:i', strtotime($item['queue']['scheduled_at'])) ?>
                                                </span>
                                            <?php endif; ?>
                                        <?php elseif ($item['queue'] && $item['queue']['status'] === 'sent'): ?>
                                            <span class="badge-status badge-sent"><i class="fa-solid fa-check-double"></i> Terkirim</span>
                                        <?php elseif ($item['queue'] && str_starts_with((string)$item['queue']['status'], 'cancelled')): ?>
                                            <span class="badge-status badge-cancelled"><?= htmlspecialchars(str_replace('cancelled_', '', (string)$item['queue']['status'])) ?></span>
                                        <?php else: ?>
                                            <span class="badge-status badge-unscheduled" title="Kontak ini belum memiliki antrean follow-up aktif">
                                                <i class="fa-regular fa-circle-dot"></i> Belum Terjadwal
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($item['has_payment']): ?>
                                            <span style="color: #047857; font-size: 0.75rem; font-weight: 600;"><i class="fa-solid fa-circle-check"></i> Peserta Terdaftar</span>
                                        <?php else: ?>
                                            <div class="crm-action-group">
                                                <!-- Primary: Atur Jadwal Follow Up (Closing Hari Ini / Standar) via Smart Modal -->
                                                <div style="display: flex; align-items: center; gap: 0.35rem; flex-wrap: wrap;">
                                                    <button type="button" class="btn-schedule-sequence" title="Atur Jadwal Follow-Up (Closing Hari Ini / Standar)"
                                                        data-nowa="<?= htmlspecialchars($item['nowa']) ?>"
                                                        data-nama="<?= htmlspecialchars($item['nama'] ?? '') ?>"
                                                        data-scheduled="<?= $item['is_scheduled'] ? '1' : '0' ?>"
                                                        data-qstatus="<?= htmlspecialchars((string)($item['queue']['status'] ?? '')) ?>"
                                                        data-qsource="<?= htmlspecialchars((string)($item['queue']['trigger_source'] ?? '')) ?>"
                                                        data-category="<?= htmlspecialchars($item['category']['label'] ?? '') ?>"
                                                        data-paid="<?= $item['has_payment'] ? '1' : '0' ?>"
                                                        data-lastmsg="<?= htmlspecialchars(mb_substr($item['last_message'] ?? '', 0, 160)) ?>"
                                                        onclick="openSmartScheduleModal(this)">
                                                        <i class="fa-solid fa-bolt" style="color: #fbbf24;"></i>
                                                        <span>Atur Jadwal Follow-Up</span>
                                                    </button>
                                                    <?php if ($item['is_scheduled']): ?>
                                                        <form action="index.php?page=automation-followup" method="POST" style="margin: 0; display: inline-flex;">
                                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                                            <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
                                                            <input type="hidden" name="nowa" value="<?= htmlspecialchars($item['nowa']) ?>">
                                                            <input type="hidden" name="nama" value="<?= htmlspecialchars($item['nama']) ?>">
                                                            <input type="hidden" name="action" value="stop_prospect">
                                                            <button type="submit" class="btn-danger" style="padding: 0.35rem 0.55rem; font-size: 0.72rem;" title="Hentikan dan batalkan semua jadwal follow-up kontak ini" onclick="return confirm('Hentikan semua jadwal follow-up untuk kontak ini?');">
                                                                <i class="fa-solid fa-ban"></i> Stop
                                                            </button>
                                                        </form>
                                                    <?php endif; ?>
                                                </div>

                                                <!-- Secondary: Kirim / Antre 1 Template Tertentu -->
                                                <form action="index.php?page=automation-followup" method="POST" style="margin: 0; display: flex; gap: 0.25rem; align-items: center; flex-wrap: wrap;">
                                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                                    <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
                                                    <input type="hidden" name="nowa" value="<?= htmlspecialchars($item['nowa']) ?>">
                                                    <input type="hidden" name="nama" value="<?= htmlspecialchars($item['nama']) ?>">
                                                    <input type="hidden" name="rule_id" value="<?= $activeRuleId ?>">
                                                    <select name="template_id" class="form-control" style="padding: 0.2rem 0.4rem; font-size: 0.72rem; width: 145px; height: 28px;">
                                                        <?php foreach ($templates as $tpl): ?>
                                                            <option value="<?= (int)$tpl['id'] ?>"><?= htmlspecialchars(mb_strimwidth($tpl['name'], 0, 24, '...')) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <button type="submit" name="action" value="send_prospect_now" class="btn-primary" style="padding: 0.2rem 0.5rem; font-size: 0.72rem; height: 28px;" title="Kirim template terpilih ini sekarang">
                                                        <i class="fa-solid fa-paper-plane"></i> Kirim
                                                    </button>
                                                    <button type="submit" name="action" value="queue_prospect" class="btn-secondary" style="padding: 0.2rem 0.5rem; font-size: 0.72rem; height: 28px;" title="Antrekan hanya 1 template terpilih ini">
                                                        <i class="fa-solid fa-clock"></i> Antre 1
                                                    </button>
                                                </form>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $prospectPaginationParams = ['page' => 'automation-followup', 'tab' => 'prospects', 'cfilter' => $cfilter, 'pfilter' => $pfilter, 'qfilter' => $qfilter];
            if ($search !== '') {
                $prospectPaginationParams['search'] = $search;
            }
            ?>
            <?= crmRenderPagination($pageProspects, $totalPagesProspects, $totalProspects, $perPage, $prospectPaginationParams) ?>
        </div>
    <?php endif; ?>

    <!-- Tab 2: Rules (Pola Pemicu) -->
    <?php if ($tab === 'rules'): ?>
        <div class="crm-card" id="ruleFormCard">
            <div class="crm-card-header">
                <h2 id="ruleFormHeading">Tambah / Edit Pola Chat</h2>
            </div>
            <form action="index.php?page=automation-followup" method="POST">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
                <input type="hidden" name="action" value="save_rule">
                <input type="hidden" name="tab" value="rules">
                <input type="hidden" name="rule_id" id="ruleId" value="0">

                <div class="form-group">
                    <label for="ruleKw">Kata Kunci / Teks Chat <span style="color:#ef4444;">*</span></label>
                    <input type="text" name="trigger_keyword" id="ruleKw" class="form-control" placeholder="Contoh: Kak, saya ingin daftar Tahfidz Cilik" required>
                </div>

                <div class="form-group">
                    <label for="ruleName">Label Program <span style="color:#ef4444;">*</span></label>
                    <input type="text" name="name" id="ruleName" class="form-control" placeholder="Contoh: Tahfidz Cilik" required>
                </div>

                <div class="form-group">
                    <label for="ruleCategory">Kategori</label>
                    <select name="category" id="ruleCategory" class="form-control">
                        <option value="cilik">Tahfidz Cilik (Pink)</option>
                        <option value="pemula">Menghafal Pemula (Biru)</option>
                        <option value="lanjutan">Lanjutan & Muroja'ah (Ungu)</option>
                        <option value="form_lead">Bismillah Nama LP (Sky Blue)</option>
                        <option value="cta">Pendaftaran CTA (Hijau)</option>
                        <option value="general" selected>Tanya Detail Hero (Netral)</option>
                    </select>
                </div>

                <div class="form-group" style="flex-direction: row; align-items: center; gap: 0.5rem; margin-top: 0.25rem;">
                    <input type="checkbox" name="is_active" id="ruleActive" value="1" checked style="width: 1.1rem; height: 1.1rem; accent-color: #166534;">
                    <label for="ruleActive" style="margin: 0; cursor: pointer; font-weight: 500;">Aktifkan Pola Pemicu Ini</label>
                </div>

                <div style="display: flex; gap: 0.5rem; margin-top: 0.5rem;">
                    <button type="submit" id="ruleSubmitBtn" class="btn-primary">
                        <i class="fa-solid fa-floppy-disk"></i>
                        <span>Simpan Pola Pemicu</span>
                    </button>
                    <button type="button" id="ruleCancelBtn" class="btn-secondary" style="display: none;" onclick="cancelEditRule()">
                        <i class="fa-solid fa-xmark"></i>
                        <span>Batal</span>
                    </button>
                </div>
            </form>
        </div>

        <div class="crm-card">
            <div class="crm-card-header">
                <h2>Daftar Pola Pemicu</h2>
                <span style="font-size: 0.75rem; color: #64748b;"><?= count($rules) ?> pola terdaftar</span>
            </div>
            <div class="table-responsive">
                <table class="crm-table">
                    <thead>
                        <tr>
                            <th style="width: 110px;">Status</th>
                            <th>Kata Kunci / Pesan</th>
                            <th>Label</th>
                            <th style="width: 150px;">Kategori</th>
                            <th style="width: 130px; text-align: center;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rules)): ?>
                            <tr>
                                <td colspan="5" style="text-align: center; color: #64748b; padding: 1.5rem;">Belum ada pola pemicu. Silakan tambahkan pada form di atas.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($pagedRules as $r): ?>
                                <?php
                                $rCat = (string)($r['category'] ?? 'general');
                                $catBadge = match($rCat) {
                                    'cilik' => ['label' => 'Tahfidz Cilik', 'bg' => '#fce7f3', 'color' => '#be185d', 'icon' => 'fa-child-reaching'],
                                    'pemula' => ['label' => 'Menghafal Pemula', 'bg' => '#dbeafe', 'color' => '#1d4ed8', 'icon' => 'fa-book-quran'],
                                    'lanjutan' => ['label' => 'Lanjutan / Muroja\'ah', 'bg' => '#ede9fe', 'color' => '#6d28d9', 'icon' => 'fa-award'],
                                    'form_lead' => ['label' => 'Bismillah Nama LP', 'bg' => '#e0f2fe', 'color' => '#0284c7', 'icon' => 'fa-user-pen'],
                                    'cta' => ['label' => 'Pendaftaran CTA', 'bg' => '#d1fae5', 'color' => '#047857', 'icon' => 'fa-bolt'],
                                    default => ['label' => 'Tanya Detail (Hero)', 'bg' => '#f1f5f9', 'color' => '#334155', 'icon' => 'fa-comment-dots'],
                                };
                                ?>
                                <tr id="row-rule-<?= (int)$r['id'] ?>">
                                    <td>
                                        <form action="index.php?page=automation-followup" method="POST" style="margin: 0;">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
                                            <input type="hidden" name="action" value="toggle_rule">
                                            <input type="hidden" name="tab" value="rules">
                                            <input type="hidden" name="rule_id" value="<?= (int)$r['id'] ?>">
                                            <button type="submit" class="btn-toggle" style="background: none; border: none; cursor: pointer; display: flex; align-items: center; gap: 0.35rem; font-size: 0.75rem; padding: 0.2rem 0.4rem;">
                                                <i class="fa-solid <?= (int)$r['is_active'] === 1 ? 'fa-toggle-on' : 'fa-toggle-off' ?>" style="color: <?= (int)$r['is_active'] === 1 ? '#16a34a' : '#94a3b8' ?>; font-size: 1.25rem;"></i>
                                                <span style="font-weight: 600; color: <?= (int)$r['is_active'] === 1 ? '#16a34a' : '#64748b' ?>;">
                                                    <?= (int)$r['is_active'] === 1 ? 'Aktif' : 'Non-Aktif' ?>
                                                </span>
                                            </button>
                                        </form>
                                    </td>
                                    <td>
                                        <code style="background: #f8fafc; border: 1px solid #e2e8f0; padding: 0.25rem 0.5rem; border-radius: 4px; font-size: 0.82rem; color: #0f172a; font-weight: 600;">
                                            <?= htmlspecialchars($r['trigger_keyword']) ?>
                                        </code>
                                    </td>
                                    <td>
                                        <strong><?= htmlspecialchars($r['name']) ?></strong>
                                    </td>
                                    <td>
                                        <span class="crm-category-badge" style="background: <?= $catBadge['bg'] ?>; color: <?= $catBadge['color'] ?>; font-size: 0.72rem; padding: 0.2rem 0.5rem; border-radius: 6px; font-weight: 600; display: inline-flex; align-items: center; gap: 0.3rem;">
                                            <i class="fa-solid <?= $catBadge['icon'] ?>"></i>
                                            <?= htmlspecialchars($catBadge['label']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div style="display: flex; gap: 0.35rem; justify-content: center; align-items: center;">
                                            <button type="button" class="btn-secondary" style="padding: 0.25rem 0.5rem; font-size: 0.72rem;" onclick='editRule(<?= json_encode($r, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)' title="Ubah pola ini">
                                                <i class="fa-solid fa-pen-to-square"></i> Edit
                                            </button>
                                            <form action="index.php?page=automation-followup" method="POST" style="margin: 0;" onsubmit="return confirm('Hapus pola pemicu ini?');">
                                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                                <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
                                                <input type="hidden" name="action" value="delete_rule">
                                                <input type="hidden" name="tab" value="rules">
                                                <input type="hidden" name="rule_id" value="<?= (int)$r['id'] ?>">
                                                <button type="submit" class="btn-danger" style="padding: 0.25rem 0.5rem; font-size: 0.72rem;" title="Hapus pola ini">
                                                    <i class="fa-solid fa-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= crmRenderPagination($pageRules, $totalPagesRules, $totalRules, $perPage, ['page' => 'automation-followup', 'tab' => 'rules']) ?>
        </div>
    <?php endif; ?>

    <!-- Tab 3: Templates -->
    <?php if ($tab === 'templates'): ?>
        <div class="crm-card" id="tplFormCard">
            <div class="crm-card-header">
                <h2 id="tplFormHeading">Buat / Edit Template</h2>
            </div>
            <form action="index.php?page=automation-followup" method="POST">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
                <input type="hidden" name="action" value="save_template">
                <input type="hidden" name="tab" value="templates">
                <input type="hidden" name="template_id" id="tplId" value="0">

                <div class="form-group">
                    <label for="tplName">Nama Template</label>
                    <input type="text" name="name" id="tplName" class="form-control" placeholder="Contoh: Tahfidz Private - Follow Up 1 (10 Menit)" required>
                </div>

                <div class="form-group">
                    <label for="tplDesc">Deskripsi (Opsional)</label>
                    <input type="text" name="description" id="tplDesc" class="form-control" placeholder="Tujuan pesan ini dikirimkan">
                </div>

                <div class="form-group">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.25rem;">
                        <label for="tplContent" style="margin: 0;">Isi Pesan WhatsApp</label>
                        <span style="font-size: 0.72rem; color: #64748b;"><span id="tplCharCount">0</span> karakter</span>
                    </div>
                    <div style="display: flex; gap: 0.35rem; align-items: center; margin-bottom: 0.35rem; flex-wrap: wrap;">
                        <span style="font-size: 0.72rem; color: #475569; font-weight: 600;">Sisipkan variabel:</span>
                        <button type="button" class="crm-var-chip" onclick="insertTplVar('{nama}')">{nama}</button>
                        <button type="button" class="crm-var-chip" onclick="insertTplVar('{sapaan}')">{sapaan}</button>
                        <button type="button" class="crm-var-chip" onclick="insertTplVar('{program}')">{program}</button>
                        <button type="button" class="crm-var-chip" onclick="insertTplVar('{halo|hai|assalamu\'alaikum}')" title="Variasi Kata Anti-Banned (Spintax)">{spintax}</button>
                    </div>
                    <textarea name="content" id="tplContent" class="form-control" rows="6" placeholder="Ketik draf pesan WhatsApp..." oninput="updateTplCharCount()" required></textarea>
                </div>

                <div style="display: flex; gap: 0.5rem; align-items: center;">
                    <button type="submit" id="tplSubmitBtn" class="btn-primary">
                        <i class="fa-solid fa-floppy-disk"></i>
                        <span>Simpan Template</span>
                    </button>
                    <button type="button" id="tplCancelBtn" class="btn-secondary" style="display: none;" onclick="cancelEditTemplate()">
                        <i class="fa-solid fa-xmark"></i>
                        <span>Batal Edit</span>
                    </button>
                </div>
            </form>
        </div>

        <div class="crm-card">
            <div class="crm-card-header">
                <h2>Daftar Template</h2>
            </div>
            <div style="display: flex; flex-direction: column; gap: 1rem;">
                <?php if (empty($templates)): ?>
                    <p style="color: #64748b; font-size: 0.875rem;">Belum ada template tersimpan.</p>
                <?php else: ?>
                    <?php foreach ($templates as $t): ?>
                        <div id="row-tpl-<?= (int)$t['id'] ?>" style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 1.1rem; display: flex; flex-direction: column; gap: 0.75rem; box-shadow: 0 1px 2px rgba(0,0,0,0.02);">
                            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem;">
                                <div>
                                    <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                                        <strong style="color: #0f172a; font-size: 0.95rem;"><?= htmlspecialchars($t['name']) ?></strong>
                                        <span class="crm-queue-step-tag">
                                            <i class="fa-solid fa-layer-group" style="color: #0284c7;"></i>
                                            <?= htmlspecialchars(crmAutomationGetStepNumber((string)$t['name'])) ?>
                                        </span>
                                    </div>
                                    <?php if (!empty($t['description'])): ?>
                                        <p style="margin: 0.2rem 0 0; font-size: 0.75rem; color: #64748b;"><?= htmlspecialchars($t['description']) ?></p>
                                    <?php endif; ?>
                                </div>
                                <div style="display: flex; gap: 0.35rem; align-items: center;">
                                    <button type="button" class="btn-secondary" style="padding: 0.35rem 0.65rem; font-size: 0.75rem;" onclick="copyTplContent(this, <?= htmlspecialchars(json_encode((string)$t['content'])) ?>)">
                                        <i class="fa-regular fa-copy"></i> <span>Salin</span>
                                    </button>
                                    <button type="button" class="btn-secondary" style="padding: 0.35rem 0.65rem; font-size: 0.75rem;" onclick="editTemplate(<?= htmlspecialchars(json_encode([
                                        'id' => (int)$t['id'],
                                        'name' => (string)$t['name'],
                                        'description' => (string)($t['description'] ?? ''),
                                        'content' => (string)$t['content'],
                                    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>)">
                                        <i class="fa-solid fa-pen-to-square"></i> Edit
                                    </button>
                                    <form action="index.php?page=automation-followup" method="POST" onsubmit="return confirm('Hapus template ini?');" style="margin: 0;">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
                                        <input type="hidden" name="action" value="delete_template">
                                        <input type="hidden" name="tab" value="templates">
                                        <input type="hidden" name="template_id" value="<?= (int)$t['id'] ?>">
                                        <button type="submit" class="btn-danger" style="padding: 0.35rem 0.65rem; font-size: 0.75rem;">
                                            <i class="fa-solid fa-trash"></i> Hapus
                                        </button>
                                    </form>
                                </div>
                            </div>
                            <div class="wa-preview-bubble">
                                <?= nl2br(htmlspecialchars($t['content'])) ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- Tab 4: Queue & History -->
    <?php if ($tab === 'queue'): ?>
        <div class="crm-card">
            <div class="crm-card-header">
                <div>
                    <h2>Antrean & Riwayat Pengiriman</h2>
                    <p class="crm-card-subtitle">Daftar pesan terjadwal dan riwayat pesan follow-up yang telah diproses.</p>
                </div>
                <div class="crm-header-actions">
                    <form action="index.php?page=automation-followup" method="POST" style="margin: 0;" onsubmit="return confirm('Bersihkan semua antrean bentrok yang terjadwal di jam bersamaan?');">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
                        <input type="hidden" name="action" value="clean_duplicate_queues">
                        <input type="hidden" name="tab" value="queue">
                        <button type="submit" class="btn-secondary" style="color: #dc2626; border-color: #fca5a5; background: #fff5f5; font-size: 0.75rem; height: 32px; padding: 0 0.65rem;" title="Batalkan antrean spesifik duplikat yang bentrok di jam yang sama">
                            <i class="fa-solid fa-broom"></i> Bersihkan Bentrok
                        </button>
                    </form>
                    <a href="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? ('?page=automation-followup&tab=queue')) ?>" class="btn-secondary crm-btn-refresh" title="Muat ulang data terbaru tanpa mengubah filter">
                        <i class="fa-solid fa-arrows-rotate"></i> Refresh
                    </a>
                </div>
            </div>

            <!-- Queue Filter & Search Sub-Bar -->
            <div class="crm-filter-toolbar" style="justify-content: space-between;">
                <div class="crm-filter-group">
                    <span class="crm-filter-label">
                        <i class="fa-solid fa-filter"></i> Status:
                    </span>
                    <?php $qSearch = ($search !== '') ? '&search=' . urlencode($search) : ''; ?>
                    <a href="?page=automation-followup&tab=queue<?= $qSearch ?>" class="crm-filter-chip <?= $filterStatus === 'all' ? 'active' : '' ?>">
                        Semua
                    </a>
                    <a href="?page=automation-followup&tab=queue&qstatus=pending<?= $qSearch ?>" class="crm-filter-chip <?= $filterStatus === 'pending' ? 'active success-chip' : '' ?>">
                        <i class="fa-solid fa-clock"></i> Terjadwal (Pending)
                        <?php if ($statPending > 0): ?>
                            <span class="crm-chip-count <?= $filterStatus === 'pending' ? 'active-count' : '' ?>"><?= number_format($statPending) ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="?page=automation-followup&tab=queue&qstatus=sent<?= $qSearch ?>" class="crm-filter-chip <?= $filterStatus === 'sent' ? 'active' : '' ?>">
                        <i class="fa-solid fa-circle-check"></i> Terkirim
                    </a>
                    <a href="?page=automation-followup&tab=queue&qstatus=cancelled<?= $qSearch ?>" class="crm-filter-chip <?= $filterStatus === 'cancelled' ? 'active' : '' ?>">
                        <i class="fa-solid fa-ban"></i> Batal
                    </a>
                </div>

                <!-- Search form on right -->
                <form method="GET" action="index.php" class="crm-search-form">
                    <input type="hidden" name="page" value="automation-followup">
                    <input type="hidden" name="tab" value="queue">
                    <input type="hidden" name="qstatus" value="<?= htmlspecialchars($filterStatus) ?>">
                    <div class="crm-search-input-wrap">
                        <i class="fa-solid fa-magnifying-glass"></i>
                        <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Cari kontak antrean..." class="form-control crm-search-input">
                    </div>
                    <button type="submit" class="btn-secondary crm-btn-search">Cari</button>
                    <?php if ($search !== ''): ?>
                        <a href="?page=automation-followup&tab=queue&qstatus=<?= urlencode($filterStatus) ?>" class="btn-secondary crm-btn-clear" title="Reset pencarian"><i class="fa-solid fa-xmark"></i></a>
                    <?php endif; ?>
                </form>
            </div>

            <div class="crm-table-container">
                <table class="crm-table">
                    <thead>
                        <tr>
                            <th>Kontak</th>
                            <th>Template</th>
                            <th>Jadwal</th>
                            <th>Status</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($pagedQueue)): ?>
                            <tr>
                                <td colspan="5" style="text-align: center; color: #64748b; padding: 2.5rem 1rem;">
                                    <i class="fa-solid fa-inbox" style="font-size: 2rem; color: #cbd5e1; margin-bottom: 0.5rem; display: block;"></i>
                                    <div>Tidak ada antrean dalam filter ini.</div>
                                    <?php if ($search !== '' || $filterStatus !== 'all'): ?>
                                        <div style="margin-top: 0.75rem;">
                                            <a href="?page=automation-followup&tab=queue&qstatus=all" class="btn-secondary" style="font-size: 0.75rem; display: inline-flex; align-items: center; gap: 0.35rem;">
                                                <i class="fa-solid fa-rotate-left"></i> Reset Filter Antrean
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($pagedQueue as $q): ?>
                                <tr id="row-queue-<?= (int)$q['id'] ?>">
                                    <td>
                                        <div class="crm-contact-cell">
                                            <div class="crm-avatar">
                                                <?= htmlspecialchars(mb_strtoupper(mb_substr($q['nama'] ?: 'C', 0, 1))) ?>
                                            </div>
                                            <div class="crm-contact-info">
                                                <span class="crm-contact-name"><?= htmlspecialchars($q['nama'] ?: 'Calon Peserta') ?></span>
                                                <div class="crm-contact-wa-wrap">
                                                    <a href="https://wa.me/<?= htmlspecialchars(crmProspectNormalizeNumber((string)$q['nowa'])) ?>" target="_blank" rel="noopener noreferrer" class="crm-contact-wa" title="Buka obrolan di WhatsApp">
                                                        <i class="fa-brands fa-whatsapp"></i> <span><?= htmlspecialchars($q['nowa']) ?></span>
                                                    </a>
                                                    <button type="button" class="btn-copy-wa" onclick="crmCopyWaNumber('<?= htmlspecialchars(crmProspectNormalizeNumber((string)$q['nowa'])) ?>', this)" title="Salin nomor WhatsApp">
                                                        <i class="fa-regular fa-copy"></i>
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <div style="display: flex; flex-direction: column; gap: 0.25rem;">
                                            <div>
                                                <span class="crm-queue-step-tag">
                                                    <i class="fa-solid fa-layer-group" style="color: #0284c7;"></i>
                                                    <?= htmlspecialchars(crmAutomationGetStepNumber((string)($q['template_name'] ?? $q['rule_name'] ?? ''))) ?>
                                                </span>
                                            </div>
                                            <strong style="color: #1e293b; font-size: 0.8rem;"><?= htmlspecialchars($q['template_name'] ?? $q['rule_name'] ?? 'Tahfidz Private') ?></strong>
                                        </div>
                                    </td>
                                    <td>
                                        <div style="display: flex; flex-direction: column; gap: 0.25rem;">
                                            <span style="font-size: 0.8rem; color: #0f172a; font-weight: 600;">
                                                <i class="fa-regular fa-calendar" style="color: #64748b;"></i> <?= date('d/m/Y H:i', strtotime($q['scheduled_at'])) ?>
                                            </span>
                                            <?php if ($q['status'] === 'pending'): ?>
                                                <div>
                                                    <span class="crm-countdown-tag">
                                                        <i class="fa-regular fa-clock"></i> <?= htmlspecialchars(crmAutomationRelativeTime((string)$q['scheduled_at'])) ?>
                                                    </span>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if ($q['status'] === 'pending'): ?>
                                            <?php if (($q['trigger_source'] ?? '') === 'auto_webhook'): ?>
                                                <span class="badge-status badge-sent" style="background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0;"><i class="fa-solid fa-bolt"></i> Terjadwal (Otomatis)</span>
                                            <?php else: ?>
                                                <span class="badge-status badge-pending"><i class="fa-solid fa-clock"></i> Terjadwal (Manual)</span>
                                            <?php endif; ?>
                                        <?php elseif ($q['status'] === 'sent'): ?>
                                            <span class="badge-status badge-sent"><i class="fa-solid fa-circle-check"></i> Terkirim</span>
                                        <?php elseif (str_starts_with((string)$q['status'], 'cancelled')): ?>
                                            <span class="badge-status badge-cancelled" title="<?= htmlspecialchars((string)($q['error_message'] ?? '')) ?>">
                                                <i class="fa-solid fa-ban"></i> Batal (<?= htmlspecialchars(str_replace('cancelled_', '', $q['status'])) ?>)
                                            </span>
                                            <?php if (!empty($q['error_message'])): ?>
                                                <div style="font-size: 0.7rem; color: #64748b; margin-top: 0.15rem;"><?= htmlspecialchars($q['error_message']) ?></div>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="badge-status badge-failed" title="<?= htmlspecialchars((string)($q['error_message'] ?? '')) ?>">
                                                <i class="fa-solid fa-triangle-exclamation"></i> Gagal
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($q['status'] === 'pending'): ?>
                                            <div style="display: flex; gap: 0.35rem; align-items: center;">
                                                <form action="index.php?page=automation-followup" method="POST" style="margin: 0;">
                                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                                    <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
                                                    <input type="hidden" name="action" value="send_now">
                                                    <input type="hidden" name="tab" value="queue">
                                                    <input type="hidden" name="queue_id" value="<?= (int)$q['id'] ?>">
                                                    <button type="submit" class="btn-primary" style="padding: 0.25rem 0.55rem; font-size: 0.72rem; height: 28px;" title="Kirim pesan ini sekarang tanpa menunggu jadwal">
                                                        <i class="fa-solid fa-paper-plane"></i> Kirim
                                                    </button>
                                                </form>
                                                <form action="index.php?page=automation-followup" method="POST" style="margin: 0;" onsubmit="return confirm('Batalkan pengiriman pesan ini?');">
                                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                                                    <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
                                                    <input type="hidden" name="action" value="cancel_queue">
                                                    <input type="hidden" name="tab" value="queue">
                                                    <input type="hidden" name="queue_id" value="<?= (int)$q['id'] ?>">
                                                    <button type="submit" class="btn-danger" style="padding: 0.25rem 0.55rem; font-size: 0.72rem; height: 28px;" title="Batalkan jadwal pesan ini">
                                                        <i class="fa-solid fa-xmark"></i> Batal
                                                    </button>
                                                </form>
                                            </div>
                                        <?php else: ?>
                                            <span style="color: #94a3b8; font-size: 0.75rem;">Selesai</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $queuePaginationParams = ['page' => 'automation-followup', 'tab' => 'queue', 'qstatus' => $filterStatus];
            if ($search !== '') {
                $queuePaginationParams['search'] = $search;
            }
            ?>
            <?= crmRenderPagination($pageQueue, $totalPagesQueue, $totalQueue, $perPage, $queuePaginationParams) ?>
        </div>
    <?php endif; ?>

    <!-- Modal Pengaturan Jam Istirahat Malam -->
    <div id="sleepSettingsModal" hidden style="position:fixed;inset:0;z-index:9999;background:rgba(15,23,42,.45);padding:20px;align-items:center;justify-content:center">
        <div style="width:min(480px,100%);background:#fff;border-radius:18px;padding:24px;box-shadow:0 20px 60px rgba(15,23,42,.2)">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px">
                <div style="display:flex;align-items:center;gap:10px">
                    <div style="width:34px;height:34px;border-radius:8px;background:#e0f2fe;color:#0284c7;display:flex;align-items:center;justify-content:center;font-size:16px">
                        <i class="fa-solid fa-moon"></i>
                    </div>
                    <div>
                        <h3 style="margin:0;font-size:16px;color:#1e293b">Pengaturan Jam Istirahat Malam</h3>
                        <small style="color:#64748b;font-size:11px">Pesan tidak akan dikirim saat jam istirahat</small>
                    </div>
                </div>
                <button type="button" id="btnCloseSleepModal" style="border:0;background:#f1f5f9;border-radius:8px;width:32px;height:32px;cursor:pointer;font-size:16px">×</button>
            </div>

            <form action="index.php?page=automation-followup" method="POST">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="action" value="save_sleep_settings">
                <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">
                <input type="hidden" name="return_url" value="<?= $currentUrl ?>">

                <div style="margin-bottom:16px">
                    <label style="display:inline-flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:#334155;cursor:pointer">
                        <input type="checkbox" name="sleep_hours_enabled" value="1" <?= $sleepSettings['enabled'] ? 'checked' : '' ?> style="width:16px;height:16px;accent-color:#166534">
                        Aktifkan Jam Istirahat
                    </label>
                    <small style="display:block;color:#64748b;font-size:11px;margin-top:4px;padding-left:24px">
                        Pesan malam otomatis dialihkan ke pagi hari.
                    </small>
                </div>

                <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:20px">
                    <div>
                        <label style="display:block;font-size:11px;font-weight:700;color:#475569;margin-bottom:4px">Mulai Istirahat</label>
                        <input type="time" name="sleep_start" value="<?= htmlspecialchars($sleepSettings['start']) ?>" required style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px">
                        <small style="color:#94a3b8;font-size:10px">Default: 21:30 WIB</small>
                    </div>
                    <div>
                        <label style="display:block;font-size:11px;font-weight:700;color:#475569;margin-bottom:4px">Selesai Istirahat</label>
                        <input type="time" name="sleep_end" value="<?= htmlspecialchars($sleepSettings['end']) ?>" required style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px">
                        <small style="color:#94a3b8;font-size:10px">Default: 07:30 WIB</small>
                    </div>
                </div>

                <div style="display:flex;justify-content:flex-end;gap:8px">
                    <button type="button" id="btnCancelSleepModal" style="background:#f1f5f9;border:0;padding:8px 16px;border-radius:8px;font-size:12px;font-weight:600;color:#475569;cursor:pointer">Batal</button>
                    <button type="submit" class="btn-primary" style="padding:8px 18px;font-size:12px;border-radius:8px">
                        <i class="fa-solid fa-floppy-disk"></i> Simpan
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Smart Schedule Modal (Anti-Salah Tindakan) -->
    <div id="smartScheduleModal" class="crm-smart-modal-backdrop" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="smartModalTitle">
        <div class="crm-smart-modal-box">
            <div class="crm-smart-modal-header">
                <div>
                    <h3 class="crm-smart-modal-title" id="smartModalTitle">
                        <i class="fa-solid fa-shield-halved" style="color: #166534;"></i>
                        <span>Konfirmasi Penjadwalan Alur</span>
                    </h3>
                    <p class="crm-smart-modal-subtitle">Sistem memeriksa status kontak agar alur pesan follow-up tepat sasaran.</p>
                </div>
                <button type="button" class="crm-smart-modal-close" onclick="closeSmartScheduleModal()" aria-label="Tutup">&times;</button>
            </div>

            <!-- Contact Card -->
            <div class="smart-contact-card">
                <div class="smart-contact-left">
                    <div style="width: 38px; height: 38px; border-radius: 50%; background: #e2e8f0; display: flex; align-items: center; justify-content: center; font-size: 1rem; color: #475569;">
                        <i class="fa-solid fa-user"></i>
                    </div>
                    <div class="smart-contact-meta">
                        <span class="smart-contact-name" id="smartContactNama">-</span>
                        <a href="#" target="_blank" rel="noopener" class="smart-contact-phone" id="smartContactNowa">
                            <i class="fa-brands fa-whatsapp"></i> <span>-</span>
                        </a>
                    </div>
                </div>
                <div id="smartContactBadge"></div>
            </div>

            <!-- Dynamic Context Alert -->
            <div id="smartModalAlert"></div>

            <!-- Step Selection Form -->
            <form id="smartScheduleForm" action="index.php?page=automation-followup" method="POST" style="margin: 0; display: flex; flex-direction: column; gap: 1rem;">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
                <input type="hidden" name="action" value="schedule_sequence">
                <input type="hidden" name="template_id" value="0">
                <input type="hidden" name="nowa" id="smartFormNowa" value="">
                <input type="hidden" name="nama" id="smartFormNama" value="">
                <input type="hidden" name="workflow_type" id="smartWorkflowType" value="closing_today">

                <!-- Workflow Type Switcher -->
                <div class="smart-workflow-tabs">
                    <button type="button" class="smart-workflow-tab active" id="tabWorkflowClosing" onclick="switchWorkflowMode('closing_today')">
                        <i class="fa-solid fa-bolt" style="color:#d97706;"></i>
                        <span>Alur Closing Hari Ini</span>
                        <span class="smart-badge-closing">Ditutup Hari Ini</span>
                    </button>
                    <button type="button" class="smart-workflow-tab tab-standard" id="tabWorkflowStandard" onclick="switchWorkflowMode('standard')">
                        <i class="fa-solid fa-calendar-days"></i>
                        <span>Alur Standar (7 Hari)</span>
                    </button>
                </div>

                <!-- SECTION 1: Closing Hari Ini -->
                <div class="smart-closing-section" id="smartClosingSection">
                    <div class="smart-step-label">
                        <span><i class="fa-solid fa-clock"></i> Pilih Jadwal Hubungi Hari Ini:</span>
                        <span style="font-weight: 600; font-size: 0.72rem; color: #d97706;"><i class="fa-solid fa-shield-halved"></i> Anti-Ban Spintax Aktif</span>
                    </div>
                    <div class="smart-closing-list">
                        <label class="smart-closing-option active" id="closeOptAll" onclick="selectClosingOption('all')">
                            <input type="radio" name="closing_option" value="all" class="smart-closing-radio" checked>
                            <div class="smart-step-body">
                                <div class="smart-step-title">
                                    <span>☀️ ⛅ 🌙 Paket Lengkap (Siang, Sore, Malam)</span>
                                    <span class="smart-step-tag-rec">Rekomendasi</span>
                                </div>
                                <div class="smart-step-desc">Otomatis jadwalkan 3 pengingat di jam strategis (Siang 11.30, Sore 16.30, Malam 20.15 WIB) sebelum penutupan.</div>
                            </div>
                        </label>

                        <label class="smart-closing-option" id="closeOptStep1" onclick="selectClosingOption('step1')">
                            <input type="radio" name="closing_option" value="step1" class="smart-closing-radio">
                            <div class="smart-step-body">
                                <div class="smart-step-title">
                                    <span>☀️ Hanya Siang &mdash; Reminder Penutupan & Kuota (~11.30 WIB)</span>
                                </div>
                                <div class="smart-step-desc">Mengabarkan pendaftaran resmi ditutup hari ini & kuota pengajar hampir habis.</div>
                            </div>
                        </label>

                        <label class="smart-closing-option" id="closeOptStep2" onclick="selectClosingOption('step2')">
                            <input type="radio" name="closing_option" value="step2" class="smart-closing-radio">
                            <div class="smart-step-body">
                                <div class="smart-step-title">
                                    <span>⛅ Hanya Sore &mdash; Tanya Kendala & Amankan Slot (~16.30 WIB)</span>
                                </div>
                                <div class="smart-step-desc">Menanyakan kendala pendaftaran dan amankan slot ustadz sebelum dialihkan ke antrean lain.</div>
                            </div>
                        </label>

                        <label class="smart-closing-option" id="closeOptStep3" onclick="selectClosingOption('step3')">
                            <input type="radio" name="closing_option" value="step3" class="smart-closing-radio">
                            <div class="smart-step-body">
                                <div class="smart-step-title">
                                    <span>🌙 Hanya Malam &mdash; Final Call Penutupan Pukul 23.59 (~20.15 WIB)</span>
                                </div>
                                <div class="smart-step-desc">Konfirmasi kesempatan terakhir sebelum pendaftaran ditutup resmi pukul 23.59 WIB.</div>
                            </div>
                        </label>

                        <label class="smart-closing-option" id="closeOptCustom" onclick="selectClosingOption('custom')">
                            <input type="radio" name="closing_option" value="custom" class="smart-closing-radio">
                            <div class="smart-step-body" style="width: 100%;">
                                <div class="smart-step-title">
                                    <span>⏰ Atur Jam Spesifik Hari Ini</span>
                                </div>
                                <div class="smart-step-desc" style="margin-bottom: 0.35rem;">Tentukan jam pengiriman hari ini beserta pesan yang dipilih:</div>
                                <div style="display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
                                    <input type="time" name="custom_time" id="smartCustomTime" class="form-control" style="width: 110px; padding: 0.25rem 0.5rem; font-size: 0.78rem;" value="<?= date('H:i', strtotime('+30 minutes')) ?>" onchange="selectClosingOption('custom')">
                                    <select name="custom_step" id="smartCustomStep" class="form-control" style="width: 190px; padding: 0.25rem 0.5rem; font-size: 0.78rem;" onchange="selectClosingOption('custom')">
                                        <option value="1">Pesan 1 (Siang - Kuota)</option>
                                        <option value="2">Pesan 2 (Sore - Kendala)</option>
                                        <option value="3">Pesan 3 (Malam - Final Call)</option>
                                    </select>
                                </div>
                            </div>
                        </label>
                    </div>

                    <!-- Anti-Ban Spintax Live Preview -->
                    <div class="smart-spintax-preview-box">
                        <div class="smart-preview-header">
                            <span><i class="fa-solid fa-wand-magic-sparkles" style="color:#d97706;"></i> Contoh Variasi Pesan Anti-Banned:</span>
                            <button type="button" class="btn-reroll-spintax" onclick="rerollSpintaxPreview()">
                                <i class="fa-solid fa-dice"></i> Acak Variasi
                            </button>
                        </div>
                        <div class="smart-preview-text" id="smartSpintaxSample">Memuat variasi pesan...</div>
                        <div class="smart-preview-badge">
                            <i class="fa-solid fa-shield-check"></i> Setiap pesan digenerate dinamis dengan ratusan variasi kata agar aman dari deteksi spam WhatsApp.
                        </div>
                    </div>
                </div>

                <!-- SECTION 2: Standard 6-Step Workflow -->
                <div class="smart-step-section" id="smartStepSection" style="display: none;">
                    <div class="smart-step-label">
                        <span><i class="fa-solid fa-route"></i> Pilih Tahap Mulai Follow-Up:</span>
                        <span style="font-weight: 500; font-size: 0.72rem; color: #64748b;">Akan dijadwalkan hingga Tahap 6</span>
                    </div>
                    <div class="smart-step-list">
                        <label class="smart-step-option" id="stepOpt1" onclick="selectSmartStep(1)">
                            <input type="radio" name="start_step" value="1" class="smart-step-radio" checked>
                            <div class="smart-step-body">
                                <div class="smart-step-title">
                                    <span>Tahap 1 &mdash; Instant Welcome (2 Menit)</span>
                                    <span class="smart-step-tag-rec" id="recBadge1" style="display:none;">Rekomendasi</span>
                                </div>
                                <div class="smart-step-desc">Sapaan awal ramah & kualifikasi kebutuhan (Cocok untuk prospek baru).</div>
                            </div>
                        </label>

                        <label class="smart-step-option" id="stepOpt2" onclick="selectSmartStep(2)">
                            <input type="radio" name="start_step" value="2" class="smart-step-radio">
                            <div class="smart-step-body">
                                <div class="smart-step-title">
                                    <span>Tahap 2 &mdash; Follow Up 2 (45 Menit)</span>
                                    <span class="smart-step-tag-rec" id="recBadge2" style="display:none;">Rekomendasi</span>
                                </div>
                                <div class="smart-step-desc">Penawaran solusi program privat intensif & fleksibel.</div>
                            </div>
                        </label>

                        <label class="smart-step-option" id="stepOpt3" onclick="selectSmartStep(3)">
                            <input type="radio" name="start_step" value="3" class="smart-step-radio">
                            <div class="smart-step-body">
                                <div class="smart-step-title">
                                    <span>Tahap 3 &mdash; Follow Up 3 (4 Jam)</span>
                                    <span class="smart-step-tag-rec" id="recBadge3" style="display:none;">Rekomendasi</span>
                                </div>
                                <div class="smart-step-desc">Tanya kendala santai & konsultasi jadwal/usia peserta (Ideal jika pernah membalas).</div>
                            </div>
                        </label>

                        <label class="smart-step-option" id="stepOpt4" onclick="selectSmartStep(4)">
                            <input type="radio" name="start_step" value="4" class="smart-step-radio">
                            <div class="smart-step-body">
                                <div class="smart-step-title">
                                    <span>Tahap 4 &mdash; Follow Up 4 (H+1 Pagi)</span>
                                    <span class="smart-step-tag-rec" id="recBadge4" style="display:none;">Rekomendasi</span>
                                </div>
                                <div class="smart-step-desc">Reminder sopan & penawaran slot jam favorit.</div>
                            </div>
                        </label>

                        <label class="smart-step-option" id="stepOpt5" onclick="selectSmartStep(5)">
                            <input type="radio" name="start_step" value="5" class="smart-step-radio">
                            <div class="smart-step-body">
                                <div class="smart-step-title">
                                    <span>Tahap 5 &mdash; Follow Up 5 (H+3 Pagi)</span>
                                    <span class="smart-step-tag-rec" id="recBadge5" style="display:none;">Rekomendasi</span>
                                </div>
                                <div class="smart-step-desc">Social proof & testimoni keberhasilan peserta Jawwada.</div>
                            </div>
                        </label>

                        <label class="smart-step-option" id="stepOpt6" onclick="selectSmartStep(6)">
                            <input type="radio" name="start_step" value="6" class="smart-step-radio">
                            <div class="smart-step-body">
                                <div class="smart-step-title">
                                    <span>Tahap 6 &mdash; Follow Up 6 (H+7 Siang)</span>
                                    <span class="smart-step-tag-rec" id="recBadge6" style="display:none;">Rekomendasi</span>
                                </div>
                                <div class="smart-step-desc">Pesan penutup silaturahmi & izin simpan nomor.</div>
                            </div>
                        </label>
                    </div>
                </div>

                <div class="crm-smart-modal-footer">
                    <button type="button" class="btn-cancel" onclick="closeSmartScheduleModal()">Batal</button>
                    <a href="#" id="smartDirectWaBtn" target="_blank" rel="noopener" class="btn-chat-wa" style="display:none;">
                        <i class="fa-brands fa-whatsapp"></i> Chat WhatsApp Manual
                    </a>
                    <button type="submit" id="smartSubmitBtn" class="btn-primary" style="padding: 0.5rem 1.1rem; background: #d97706; border-color: #b45309;">
                        <i class="fa-solid fa-calendar-check"></i>
                        <span id="smartSubmitText">Jadwalkan Alur Closing Hari Ini</span>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Global Loader (Anti-Freeze Feedback) -->
    <div id="crmGlobalLoader" class="crm-global-loader" style="display: none;" role="status" aria-live="polite">
        <div class="crm-loader-card">
            <div class="crm-spinner-ring"></div>
            <div class="crm-loader-content">
                <h4 class="crm-loader-title" id="crmLoaderTitle">Memproses Permintaan...</h4>
                <p class="crm-loader-subtitle" id="crmLoaderSubtitle">Mohon tunggu sebentar, sistem sedang memperbarui data.</p>
            </div>
        </div>
    </div>

    <script>
    var sleepModal = document.getElementById('sleepSettingsModal');
    var btnOpenSleep = document.getElementById('btnOpenSleepModal');
    var btnCloseSleep = document.getElementById('btnCloseSleepModal');
    var btnCancelSleep = document.getElementById('btnCancelSleepModal');

    if (btnOpenSleep && sleepModal) {
        btnOpenSleep.addEventListener('click', function() {
            sleepModal.style.display = 'flex';
            sleepModal.removeAttribute('hidden');
        });
    }
    function hideSleepModal() {
        if (sleepModal) {
            sleepModal.style.display = 'none';
            sleepModal.setAttribute('hidden', '');
        }
    }
    if (btnCloseSleep) btnCloseSleep.addEventListener('click', hideSleepModal);
    if (btnCancelSleep) btnCancelSleep.addEventListener('click', hideSleepModal);
    function insertTplVar(variable) {
        var el = document.getElementById('tplContent');
        if (!el) return;
        var start = el.selectionStart || 0;
        var end = el.selectionEnd || 0;
        var val = el.value;
        el.value = val.substring(0, start) + variable + val.substring(end);
        el.focus();
        el.selectionStart = el.selectionEnd = start + variable.length;
        updateTplCharCount();
    }

    function updateTplCharCount() {
        var el = document.getElementById('tplContent');
        var counter = document.getElementById('tplCharCount');
        if (el && counter) {
            counter.textContent = el.value.length;
        }
    }

    function copyTplContent(btn, text) {
        if (!navigator.clipboard) {
            var temp = document.createElement('textarea');
            temp.value = text;
            document.body.appendChild(temp);
            temp.select();
            document.execCommand('copy');
            document.body.removeChild(temp);
        } else {
            navigator.clipboard.writeText(text);
        }
        var orig = btn.innerHTML;
        btn.innerHTML = '<i class="fa-solid fa-check" style="color: #166534;"></i> <span>Tersalin!</span>';
        setTimeout(function() {
            btn.innerHTML = orig;
        }, 1800);
    }

    function editRule(data) {
        var ruleId = document.getElementById('ruleId');
        var ruleName = document.getElementById('ruleName');
        var ruleKw = document.getElementById('ruleKw');
        var ruleCat = document.getElementById('ruleCategory');
        var ruleActive = document.getElementById('ruleActive');
        var heading = document.getElementById('ruleFormHeading');
        var btn = document.getElementById('ruleSubmitBtn');
        var cancelBtn = document.getElementById('ruleCancelBtn');
        var card = document.getElementById('ruleFormCard');

        if (ruleId) ruleId.value = data.id;
        if (ruleName) ruleName.value = data.name;
        if (ruleKw) ruleKw.value = data.trigger_keyword;
        if (ruleCat) ruleCat.value = data.category || 'general';
        if (ruleActive) ruleActive.checked = (parseInt(data.is_active, 10) === 1);
        if (heading) heading.textContent = 'Edit Pola Pemicu: ' + data.name;
        if (btn) btn.innerHTML = '<i class="fa-solid fa-check"></i> <span>Perbarui Pola</span>';
        if (cancelBtn) cancelBtn.style.display = 'inline-flex';

        if (card) {
            card.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    function cancelEditRule() {
        var ruleId = document.getElementById('ruleId');
        var ruleName = document.getElementById('ruleName');
        var ruleKw = document.getElementById('ruleKw');
        var ruleCat = document.getElementById('ruleCategory');
        var ruleActive = document.getElementById('ruleActive');
        var heading = document.getElementById('ruleFormHeading');
        var btn = document.getElementById('ruleSubmitBtn');
        var cancelBtn = document.getElementById('ruleCancelBtn');

        if (ruleId) ruleId.value = '0';
        if (ruleName) ruleName.value = '';
        if (ruleKw) ruleKw.value = '';
        if (ruleCat) ruleCat.value = 'general';
        if (ruleActive) ruleActive.checked = true;
        if (heading) heading.textContent = 'Tambah / Edit Pola Chat Masuk (Pemicu Alur Otomatis)';
        if (btn) btn.innerHTML = '<i class="fa-solid fa-floppy-disk"></i> <span>Simpan Pola Pemicu</span>';
        if (cancelBtn) cancelBtn.style.display = 'none';
    }

    function editTemplate(data) {
        var tplId = document.getElementById('tplId');
        var tplName = document.getElementById('tplName');
        var tplDesc = document.getElementById('tplDesc');
        var tplContent = document.getElementById('tplContent');
        var heading = document.getElementById('tplFormHeading');
        var btn = document.getElementById('tplSubmitBtn');
        var cancelBtn = document.getElementById('tplCancelBtn');
        var card = document.getElementById('tplFormCard');

        if (tplId) tplId.value = data.id;
        if (tplName) tplName.value = data.name;
        if (tplDesc) tplDesc.value = data.description || '';
        if (tplContent) tplContent.value = data.content || '';
        if (heading) heading.textContent = 'Edit Template: ' + data.name;
        if (btn) btn.innerHTML = '<i class="fa-solid fa-check"></i> <span>Perbarui Template</span>';
        if (cancelBtn) cancelBtn.style.display = 'inline-flex';

        updateTplCharCount();

        if (card) {
            card.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    function cancelEditTemplate() {
        var tplId = document.getElementById('tplId');
        var tplName = document.getElementById('tplName');
        var tplDesc = document.getElementById('tplDesc');
        var tplContent = document.getElementById('tplContent');
        var heading = document.getElementById('tplFormHeading');
        var btn = document.getElementById('tplSubmitBtn');
        var cancelBtn = document.getElementById('tplCancelBtn');

        if (tplId) tplId.value = '0';
        if (tplName) tplName.value = '';
        if (tplDesc) tplDesc.value = '';
        if (tplContent) tplContent.value = '';
        if (heading) heading.textContent = 'Buat / Edit Template Follow-Up';
        if (btn) btn.innerHTML = '<i class="fa-solid fa-floppy-disk"></i> <span>Simpan Template</span>';
        if (cancelBtn) cancelBtn.style.display = 'none';

        updateTplCharCount();
    }

    function crmCopyWaNumber(nowa, btn) {
        if (!nowa || btn.classList.contains('copied')) return;
        var origHtml = btn.innerHTML;
        var feedback = function() {
            btn.innerHTML = '<i class="fa-solid fa-check" style="color: #10b981;"></i>';
            btn.classList.add('copied');
            setTimeout(function() {
                btn.innerHTML = origHtml;
                btn.classList.remove('copied');
            }, 1500);
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(nowa).then(feedback).catch(function() {
                fallbackCopy(nowa, feedback);
            });
        } else {
            fallbackCopy(nowa, feedback);
        }
    }

    function fallbackCopy(text, callback) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try {
            document.execCommand('copy');
            if (callback) callback();
        } catch (e) {}
        document.body.removeChild(ta);
    }

    // Helper Format WA & HTML Escape
    function normalizeWaNumber(phone) {
        if (!phone) return '';
        var clean = phone.replace(/\D/g, '');
        if (clean.startsWith('0')) {
            clean = '62' + clean.substring(1);
        } else if (clean.startsWith('8')) {
            clean = '62' + clean;
        }
        return clean;
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // Template Spintax Anti-Ban Client-Side Resolver
    var closingSpintaxTemplates = {
        1: "{Assalamu'alaikum|Bismillah, assalamu'alaikum|Salam silaturahim} {Bapak/Ibu|Kak} {nama}.. 🙏\n\n{Sekadar mengingatkan|Menginfokan kembali|Izin memberikan info penting}, pendaftaran program privat tahfidz/tahsin Jawwada untuk periode ini {resmi ditutup hari ini|terakhir dibuka hari ini|berakhir malam ini pukul 23.59 WIB}.\n\n{Saat ini kuota pengajar kami tersisa sangat terbatas|Slot bimbingan ustadz/ustadzah pilihan tinggal beberapa kursi lagi}. {Apakah ingin dibantu amankan jadwal belajarnya hari ini?|Boleh kami bantu proses pendaftarannya sebelum kuota ditutup?|Apakah ada info jadwal atau program yang ingin dikonfirmasi terlebih dahulu?}\n\n{Terima kasih banyak|Jazakumullah khairan} atas perhatiannya.. 😊",
        2: "{Assalamu'alaikum|Bismillah, selamat sore} {Bapak/Ibu|Kak} {nama}.. 🙏\n\n{Menyambung informasi sebelumnya|Semoga aktivitas sore ini berkah}, pendaftaran program Al-Qur'an Jawwada {akan segera ditutup beberapa jam lagi|sisa waktu pendaftaran tinggal hari ini}.\n\n{Apakah ada kendala saat pendaftaran|Apakah ada hal yang masih ingin ditanyakan mengenai jadwal atau teknis belajar|Boleh kami tahu apakah ada kendala dalam proses registrasi kemarin}?\n\n{Jika ingin kami bantu amankan slot sebelum dialihkan ke antrean lain, silakan balas pesan ini ya|Slot pengajar favorit masih kami tahan untuk Bapak/Ibu/Kakak hingga malam ini, silakan kabari jika ingin dikunci}.\n\n{Jazakumullah khairan|Terima kasih banyak}.. 🌿",
        3: "{Bismillah, assalamu'alaikum|Assalamu'alaikum warahmatullah} {Bapak/Ibu|Kak} {nama}.. 🙏\n\n{Mohon maaf mengganggu waktu istirahatnya sebentar|Izin menyampaikan kabar penting di malam ini}.\n\nPukul 23.59 WIB malam ini pendaftaran bimbingan privat Qur'an Jawwada {resmi ditutup total|akan ditutup untuk periode batch ini}.\n\n{Apakah berkenan bergabung di periode ini|Apakah slot bimbingannya ingin difinalisasi malam ini|Masih ada kesempatan beberapa jam terakhir untuk mengamankan slot bimbingan}?\n\n{Cukup balas pesan ini jika ingin dibantu proses cepatnya|Silakan konfirmasi jika ingin kami bantu aktivasi jadwalnya malam ini}.\n\n{Jazakumullahu khairan katsiran|Terima kasih banyak atas kepercayaannya}.. 🌙"
    };

    function resolveSpintaxText(text) {
        if (!text) return '';
        var regex = /\{([^{}]+)\}/;
        while (regex.test(text)) {
            text = text.replace(regex, function(match, group) {
                var choices = group.split('|');
                return choices[Math.floor(Math.random() * choices.length)];
            });
        }
        return text;
    }

    function rerollSpintaxPreview() {
        var previewEl = document.getElementById('smartSpintaxSample');
        if (!previewEl) return;

        var formNama = document.getElementById('smartFormNama');
        var rawName = formNama && formNama.value ? formNama.value.trim() : '';
        var nama = rawName || 'Bapak/Ibu/Kakak';

        var activeRadio = document.querySelector('input[name=closing_option]:checked');
        var optVal = activeRadio ? activeRadio.value : 'all';

        var stepNum = 1;
        var timeBadge = '☀️ Siang (~11.30 WIB)';
        if (optVal === 'step1') {
            stepNum = 1;
            timeBadge = '☀️ Siang (~11.30 WIB)';
        } else if (optVal === 'step2') {
            stepNum = 2;
            timeBadge = '⛅ Sore (~16.30 WIB)';
        } else if (optVal === 'step3') {
            stepNum = 3;
            timeBadge = '🌙 Malam (~20.15 WIB)';
        } else if (optVal === 'custom') {
            var customStep = document.getElementById('smartCustomStep');
            stepNum = customStep ? parseInt(customStep.value, 10) : 1;
            var customTime = document.getElementById('smartCustomTime');
            var jam = customTime ? customTime.value : '';
            timeBadge = '⏰ Custom Jam ' + (jam || 'Hari Ini');
        } else {
            // Paket Lengkap: acak salah satu untuk melihat variasi
            var steps = [1, 2, 3];
            stepNum = steps[Math.floor(Math.random() * steps.length)];
            if (stepNum === 1) timeBadge = '☀️ Paket Lengkap &bull; Contoh Siang (~11.30 WIB)';
            else if (stepNum === 2) timeBadge = '⛅ Paket Lengkap &bull; Contoh Sore (~16.30 WIB)';
            else timeBadge = '🌙 Paket Lengkap &bull; Contoh Malam (~20.15 WIB)';
        }

        var rawTpl = closingSpintaxTemplates[stepNum] || closingSpintaxTemplates[1];
        var rendered = resolveSpintaxText(rawTpl).replace(/\{nama\}/g, nama);

        previewEl.style.opacity = '0.35';
        setTimeout(function() {
            var badgeHtml = '<div style="font-size:0.7rem;font-weight:700;color:#92400e;margin-bottom:0.35rem;text-transform:uppercase;letter-spacing:0.5px;"><i class="fa-solid fa-clock"></i> ' + escapeHtml(timeBadge) + '</div>';
            previewEl.innerHTML = badgeHtml + escapeHtml(rendered).replace(/\n/g, '<br>');
            previewEl.style.opacity = '1';
        }, 100);
    }

    function switchWorkflowMode(mode) {
        var modal = document.getElementById('smartScheduleModal');
        var workflowInput = document.getElementById('smartWorkflowType');
        var tabClosing = document.getElementById('tabWorkflowClosing');
        var tabStandard = document.getElementById('tabWorkflowStandard');
        var closingSec = document.getElementById('smartClosingSection');
        var stepSec = document.getElementById('smartStepSection');
        var submitBtn = document.getElementById('smartSubmitBtn');
        var submitText = document.getElementById('smartSubmitText');

        if (workflowInput) workflowInput.value = mode;

        var isScheduled = modal ? (modal.getAttribute('data-is-scheduled') === '1') : false;
        var isReplied = modal ? (modal.getAttribute('data-is-replied') === '1') : false;

        if (mode === 'closing_today') {
            if (tabClosing) tabClosing.classList.add('active');
            if (tabStandard) tabStandard.classList.remove('active');
            if (closingSec) closingSec.style.display = 'block';
            if (stepSec) stepSec.style.display = 'none';
            if (submitBtn) {
                submitBtn.style.background = '#d97706';
                submitBtn.style.borderColor = '#b45309';
            }
            if (submitText) {
                submitText.textContent = isScheduled ? 'Reset & Jadwalkan Closing Hari Ini' : 'Jadwalkan Alur Closing Hari Ini';
            }
            rerollSpintaxPreview();
        } else {
            if (tabClosing) tabClosing.classList.remove('active');
            if (tabStandard) tabStandard.classList.add('active');
            if (closingSec) closingSec.style.display = 'none';
            if (stepSec) stepSec.style.display = 'block';
            if (submitBtn) {
                submitBtn.style.background = '#166534';
                submitBtn.style.borderColor = '#14532d';
            }
            if (submitText) {
                submitText.textContent = isReplied ? 'Jadwalkan Mulai Tahap 3' : (isScheduled ? 'Reset & Jadwalkan Ulang Alur' : 'Jadwalkan Alur Standar (6 Tahap)');
            }
        }
    }

    function selectClosingOption(opt) {
        var options = ['all', 'step1', 'step2', 'step3', 'custom'];
        options.forEach(function(key) {
            var elId = 'closeOpt' + key.charAt(0).toUpperCase() + key.slice(1);
            var el = document.getElementById(elId);
            var radio = document.querySelector('input[name=closing_option][value="' + key + '"]');
            if (key === opt) {
                if (el) el.classList.add('active');
                if (radio) radio.checked = true;
            } else {
                if (el) el.classList.remove('active');
                if (radio) radio.checked = false;
            }
        });
        rerollSpintaxPreview();
    }

    // Smart Pop-up Modal (Anti-Salah Tindakan)
    function openSmartScheduleModal(btn) {
        var modal = document.getElementById('smartScheduleModal');
        if (!modal) return;

        var nowa = btn.getAttribute('data-nowa') || '';
        var nama = btn.getAttribute('data-nama') || 'Prospek';
        var isScheduled = btn.getAttribute('data-scheduled') === '1';
        var qStatus = btn.getAttribute('data-qstatus') || '';
        var category = btn.getAttribute('data-category') || 'Umum';
        var isPaid = btn.getAttribute('data-paid') === '1';
        var lastMsg = btn.getAttribute('data-lastmsg') || '';
        var isReplied = (qStatus === 'replied' || qStatus === 'cancelled_replied');

        // Simpan status ke dataset modal
        modal.setAttribute('data-is-scheduled', isScheduled ? '1' : '0');
        modal.setAttribute('data-is-replied', isReplied ? '1' : '0');

        // Isi form hidden fields
        var formNowa = document.getElementById('smartFormNowa');
        var formNama = document.getElementById('smartFormNama');
        if (formNowa) formNowa.value = nowa;
        if (formNama) formNama.value = nama;

        // Tampilkan info kontak
        var nameEl = document.getElementById('smartContactNama');
        if (nameEl) nameEl.textContent = nama ? nama : 'Tanpa Nama';

        var cleanWa = normalizeWaNumber(nowa);
        var phoneLink = document.getElementById('smartContactNowa');
        if (phoneLink) {
            phoneLink.href = 'https://wa.me/' + cleanWa;
            var phoneText = phoneLink.querySelector('span');
            if (phoneText) phoneText.textContent = nowa;
        }

        // Tampilkan badge kategori dan status antrean kontak
        var badgeContainer = document.getElementById('smartContactBadge');
        if (badgeContainer) {
            var badgeHtml = '<span class="crm-cat-pill" style="font-size:0.7rem;padding:0.2rem 0.55rem;">' + escapeHtml(category) + '</span>';
            if (isScheduled) {
                badgeHtml += ' <span class="badge-status badge-pending" style="font-size:0.7rem;"><i class="fa-solid fa-calendar-check"></i> Terjadwal</span>';
            } else if (qStatus === 'sent') {
                badgeHtml += ' <span class="badge-status badge-sent" style="font-size:0.7rem;"><i class="fa-solid fa-check-double"></i> Terkirim</span>';
            } else if (qStatus.indexOf('cancelled') !== -1) {
                badgeHtml += ' <span class="badge-status badge-cancelled" style="font-size:0.7rem;">' + escapeHtml(qStatus.replace('cancelled_', '')) + '</span>';
            } else {
                badgeHtml += ' <span class="badge-status badge-unscheduled" style="font-size:0.7rem;"><i class="fa-regular fa-circle-dot"></i> Belum Terjadwal</span>';
            }
            badgeContainer.innerHTML = badgeHtml;
        }

        // Tombol WhatsApp manual
        var directWaBtn = document.getElementById('smartDirectWaBtn');
        if (directWaBtn) {
            directWaBtn.href = 'https://wa.me/' + cleanWa;
            directWaBtn.style.display = 'inline-flex';
        }

        var alertContainer = document.getElementById('smartModalAlert');
        var stepSection = document.getElementById('smartStepSection');
        var closingSection = document.getElementById('smartClosingSection');
        var tabsContainer = document.querySelector('.smart-workflow-tabs');
        var submitBtn = document.getElementById('smartSubmitBtn');

        // Reset badge rekomendasi standar
        for (var i = 1; i <= 6; i++) {
            var recEl = document.getElementById('recBadge' + i);
            if (recEl) recEl.style.display = 'none';
        }

        if (isPaid) {
            // Kasus 1: Sudah Lunas / Peserta Terdaftar
            alertContainer.innerHTML = '<div class="smart-alert smart-alert-danger">' +
                '<i class="fa-solid fa-circle-xmark smart-alert-icon"></i>' +
                '<div><strong>Peserta Sudah Terdaftar (Lunas Finance)!</strong>' +
                '<p>Kontak ini sudah tercatat sebagai peserta aktif Jawwada. Alur follow-up promosi dinonaktifkan agar tidak mengganggu proses belajar peserta.</p></div>' +
                '</div>';
            if (tabsContainer) tabsContainer.style.display = 'none';
            if (closingSection) closingSection.style.display = 'none';
            if (stepSection) stepSection.style.display = 'none';
            if (submitBtn) submitBtn.style.display = 'none';
        } else if (isReplied) {
            // Kasus 2: Kontak Sudah Pernah Membalas Pesan (Anti-Salah Tindakan)
            if (tabsContainer) tabsContainer.style.display = 'flex';
            var quoteHtml = lastMsg ? '<div style="margin-top:0.35rem;padding:0.35rem 0.6rem;background:rgba(254,243,199,0.7);border-radius:6px;font-style:italic;font-size:0.75rem;color:#78350f;">&ldquo;' + escapeHtml(lastMsg) + '&rdquo;</div>' : '';
            alertContainer.innerHTML = '<div class="smart-alert smart-alert-warning">' +
                '<i class="fa-solid fa-triangle-exclamation smart-alert-icon"></i>' +
                '<div><strong>Perhatian: Prospek Pernah Membalas / Chat Balik!</strong>' +
                '<p>Antrean lama otomatis dihentikan karena prospek sudah merespons.' + quoteHtml + '</p>' +
                '<p style="margin-top:0.35rem;font-weight:600;">Karena hari ini pendaftaran ditutup: Gunakan <strong>Alur Closing Hari Ini (Sore / Malam)</strong> untuk menanyakan kendala atau chat langsung via WA.</p></div>' +
                '</div>';
            if (submitBtn) submitBtn.style.display = 'inline-flex';
            var rec3 = document.getElementById('recBadge3');
            if (rec3) rec3.style.display = 'inline-block';
            selectSmartStep(3);
            switchWorkflowMode('closing_today');
            selectClosingOption('step2'); // Tanya kendala sore sangat relevan untuk yg pernah balas
        } else if (isScheduled) {
            // Kasus 3: Sedang memiliki antrean pending aktif
            if (tabsContainer) tabsContainer.style.display = 'flex';
            alertContainer.innerHTML = '<div class="smart-alert smart-alert-info">' +
                '<i class="fa-solid fa-circle-info smart-alert-icon"></i>' +
                '<div><strong>Kontak Sedang Memiliki Antrean Aktif</strong>' +
                '<p>Prospek ini sedang menunggu jadwal kirim follow up. Menjadwalkan alur baru akan <strong>mereset antrean pending lama</strong> dan menggantinya dengan jadwal yang Anda pilih di bawah.</p></div>' +
                '</div>';
            if (submitBtn) submitBtn.style.display = 'inline-flex';
            var rec2 = document.getElementById('recBadge2');
            if (rec2) rec2.style.display = 'inline-block';
            selectSmartStep(2);
            switchWorkflowMode('closing_today');
            selectClosingOption('all');
        } else {
            // Kasus 4: Prospek Baru / Belum Terjadwal
            if (tabsContainer) tabsContainer.style.display = 'flex';
            alertContainer.innerHTML = '<div class="smart-alert smart-alert-neutral">' +
                '<i class="fa-solid fa-calendar-check smart-alert-icon" style="color:#d97706;"></i>' +
                '<div><strong>Hari Ini Pendaftaran Ditutup &mdash; Siap Dijadwalkan!</strong>' +
                '<p>Gunakan <strong>Alur Closing Hari Ini</strong> untuk menjadwalkan 3 pengingat strategis (Siang, Sore, Malam) dengan Anti-Ban Spintax berbobot tinggi. Antrean otomatis berhenti saat prospek merespons atau lunas.</p></div>' +
                '</div>';
            if (submitBtn) submitBtn.style.display = 'inline-flex';
            var rec1 = document.getElementById('recBadge1');
            if (rec1) rec1.style.display = 'inline-block';
            selectSmartStep(1);
            switchWorkflowMode('closing_today');
            selectClosingOption('all');
        }

        modal.style.display = 'flex';
    }

    function closeSmartScheduleModal() {
        var modal = document.getElementById('smartScheduleModal');
        if (modal) modal.style.display = 'none';
    }

    function selectSmartStep(stepNum) {
        stepNum = parseInt(stepNum, 10) || 1;
        for (var i = 1; i <= 6; i++) {
            var opt = document.getElementById('stepOpt' + i);
            if (!opt) continue;
            var radio = opt.querySelector('input[type=radio]');
            if (i === stepNum) {
                opt.classList.add('active');
                if (radio) radio.checked = true;
            } else {
                opt.classList.remove('active');
                if (radio) radio.checked = false;
            }
        }
    }

    // Global Loader Feedback (Anti-Freeze)
    function showCrmLoader(title, subtitle) {
        var loader = document.getElementById('crmGlobalLoader');
        if (!loader) return;
        var titleEl = document.getElementById('crmLoaderTitle');
        var subtitleEl = document.getElementById('crmLoaderSubtitle');
        if (titleEl && title) titleEl.textContent = title;
        if (subtitleEl && subtitle) subtitleEl.textContent = subtitle;
        loader.style.display = 'flex';
    }

    function hideCrmLoader() {
        var loader = document.getElementById('crmGlobalLoader');
        if (loader) loader.style.display = 'none';
    }

    // Tutup modal dengan tombol Escape atau klik di luar box
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            closeSmartScheduleModal();
            hideSleepModal();
        }
    });

    var smartBackdrop = document.getElementById('smartScheduleModal');
    if (smartBackdrop) {
        smartBackdrop.addEventListener('click', function(e) {
            if (e.target === smartBackdrop) {
                closeSmartScheduleModal();
            }
        });
    }

    // Loading Animation on Any Form Submit (Anti-Freeze Feedback) + Preserve Scroll
    document.addEventListener('submit', function(e) {
        if (e.defaultPrevented) return;
        var form = e.target;
        if (!form || !form.closest('.crm-auto-workspace')) return;

        try {
            sessionStorage.setItem('crm_scroll_y', window.scrollY.toString());
        } catch (err) {}

        // Tentukan pesan kontekstual berdasarkan action form
        var actionInput = form.querySelector('input[name=action]');
        var actionVal = actionInput ? actionInput.value : '';

        var loaderTitle = 'Memproses Permintaan...';
        var loaderSubtitle = 'Mohon tunggu sebentar, sistem sedang memperbarui data.';

        if (actionVal === 'schedule_sequence') {
            loaderTitle = 'Menjadwalkan Alur Follow-Up...';
            loaderSubtitle = 'Sistem sedang mendaftarkan urutan pesan follow-up ke database antrean...';
        } else if (actionVal === 'send_prospect_now') {
            loaderTitle = 'Mengirim Pesan Segera...';
            loaderSubtitle = 'Sistem sedang memproses pengiriman pesan follow-up...';
        } else if (actionVal === 'toggle_finance_status') {
            loaderTitle = 'Memperbarui Status Finance...';
            loaderSubtitle = 'Menyinkronkan status data pembayaran prospek...';
        } else if (actionVal === 'stop_prospect' || actionVal === 'cancel_queue') {
            loaderTitle = 'Membatalkan Antrean...';
            loaderSubtitle = 'Sedang menghentikan dan membersihkan jadwal pesan...';
        } else if (actionVal === 'save_template') {
            loaderTitle = 'Menyimpan Template...';
            loaderSubtitle = 'Menyimpan konten dan variabel template ke database...';
        } else if (actionVal === 'save_rule') {
            loaderTitle = 'Menyimpan Pola Pemicu...';
            loaderSubtitle = 'Menyimpan konfigurasi kata kunci pemicu...';
        } else if (actionVal === 'save_sleep_settings') {
            loaderTitle = 'Menyimpan Jam Istirahat...';
            loaderSubtitle = 'Memperbarui konfigurasi jam istirahat malam...';
        } else if (actionVal === 'clean_conflicts') {
            loaderTitle = 'Membersihkan Jadwal Bentrok...';
            loaderSubtitle = 'Menyesuaikan jadwal antrean yang bertumpuk...';
        } else if (form.classList.contains('crm-search-form')) {
            loaderTitle = 'Mencari Data...';
            loaderSubtitle = 'Menyaring daftar prospek dan antrean follow-up...';
        }

        showCrmLoader(loaderTitle, loaderSubtitle);

        // Debounce submit button to avoid double-clicks and animate spinner
        var submitBtn = form.querySelector('button[type=submit]');
        if (submitBtn && !submitBtn.disabled) {
            setTimeout(function() {
                try {
                    submitBtn.disabled = true;
                    submitBtn.style.opacity = '0.7';
                    var icon = submitBtn.querySelector('i');
                    if (icon) {
                        icon.className = 'fa-solid fa-spinner fa-spin';
                    }
                } catch (err) {}
            }, 10);
        }
    });

    document.addEventListener('DOMContentLoaded', function() {
        updateTplCharCount();

        // Restore scroll position or smooth scroll to targeted anchor
        if (window.location.hash) {
            try {
                var targetEl = document.querySelector(window.location.hash);
                if (targetEl) {
                    targetEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                sessionStorage.removeItem('crm_scroll_y');
            } catch (err) {}
        } else {
            try {
                var savedY = sessionStorage.getItem('crm_scroll_y');
                if (savedY !== null) {
                    window.scrollTo({ top: parseInt(savedY, 10), behavior: 'instant' });
                    sessionStorage.removeItem('crm_scroll_y');
                }
            } catch (err) {}
        }
    });
    </script>
</div>

<div id="crmSaveContactModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.5);z-index:9999;align-items:center;justify-content:center;padding:16px;">
    <div style="background:#fff;border-radius:14px;max-width:420px;width:100%;padding:20px;box-shadow:0 20px 25px -5px rgba(0,0,0,0.15);">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
            <h3 style="margin:0;font-size:16px;color:#0f172a;">Simpan ke Google Contacts</h3>
            <button type="button" onclick="crmCloseSaveContactModal()" style="border:none;background:none;font-size:18px;cursor:pointer;color:#64748b;">&times;</button>
        </div>
        <form action="index.php?page=automation-followup" method="POST">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="return_url" value="<?= $currentUrl ?>">
            <input type="hidden" name="action" value="save_google_contact">
            <input type="hidden" name="nowa" id="gcModalNowa" value="">
            <input type="hidden" name="nama" id="gcModalNama" value="">
            <input type="hidden" name="label_mode" id="gcModalLabelMode" value="wa_default">

            <div style="font-size:12px;color:#64748b;margin-bottom:10px;line-height:1.6;">
                Nomor: <strong id="gcModalPhoneDisplay" style="color:#0f172a;"></strong><br>
                Nama WA: <strong id="gcModalWaDisplay" style="color:#0f172a;"></strong><br>
                Nama default: <strong id="gcModalDefDisplay" style="color:#0f172a;"></strong>
                <span id="gcModalSavedWrap" style="display:none;"><br>Tersimpan sekarang: <strong id="gcModalSavedDisplay" style="color:#166534;"></strong></span>
            </div>

            <div style="margin-bottom:10px;">
                <label for="gcModalCustomLabel" style="display:block;font-size:12px;font-weight:600;color:#334155;margin-bottom:4px;">Nama / Label Kontak (maks. 32 karakter)</label>
                <input type="text" id="gcModalCustomLabel" name="custom_label" maxlength="32" oninput="crmSetSaveContactMode('custom')" placeholder="mis. Irta P1 DES/26" style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;box-sizing:border-box;">
                <div style="font-size:11px;color:#64748b;margin-top:4px;">Nomor urut (P1, P2, ...) dipastikan server saat disimpan sesuai urutan kontak.</div>
            </div>

            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px;">
                <button type="button" data-gc-mode="wa_default" onclick="crmApplySaveContactMode('wa_default')" style="padding:5px 10px;border-radius:6px;border:1px solid #cbd5e1;background:#f8fafc;color:#334155;font-size:11px;font-weight:600;cursor:pointer;">Nama WA + Default</button>
                <button type="button" data-gc-mode="wa" onclick="crmApplySaveContactMode('wa')" style="padding:5px 10px;border-radius:6px;border:1px solid #cbd5e1;background:#f8fafc;color:#334155;font-size:11px;font-weight:600;cursor:pointer;">Gunakan Nama WA</button>
                <button type="button" data-gc-mode="default" onclick="crmApplySaveContactMode('default')" style="padding:5px 10px;border-radius:6px;border:1px solid #cbd5e1;background:#f8fafc;color:#334155;font-size:11px;font-weight:600;cursor:pointer;">Gunakan Nama Default</button>
            </div>

            <div style="display:flex;justify-content:flex-end;gap:8px;">
                <button type="button" onclick="crmCloseSaveContactModal()" style="padding:8px 14px;border-radius:8px;border:1px solid #cbd5e1;background:#fff;font-size:13px;cursor:pointer;">Batal</button>
                <button type="submit" id="gcModalSubmit" style="padding:8px 14px;border-radius:8px;border:none;background:#166534;color:#fff;font-size:13px;font-weight:600;cursor:pointer;">Simpan Kontak</button>
            </div>
        </form>
    </div>
</div>
<script>
var crmSaveContactState = { nama: '', def: '' };
function crmCleanWaName(nama) {
    var clean = String(nama || '').replace(/\s+/g, ' ').trim();
    var placeholders = ['kak', 'tanpa nama', 'unknown', 'calon peserta', '-'];
    return placeholders.indexOf(clean.toLowerCase()) !== -1 ? '' : clean;
}
function crmComposeContactLabel(mode) {
    var nama = crmSaveContactState.nama;
    var def = crmSaveContactState.def;
    var max = 32;
    var label = def;
    if (mode === 'wa') {
        label = nama || def;
    } else if (mode === 'wa_default') {
        if (nama && def) {
            var room = max - Array.from(def).length - 1;
            label = room >= 1 ? Array.from(nama).slice(0, room).join('').replace(/\s+$/, '') + ' ' + def : def;
        } else {
            label = nama || def;
        }
    }
    return Array.from(label).slice(0, max).join('').replace(/\s+$/, '');
}
function crmSetSaveContactMode(mode) {
    document.getElementById('gcModalLabelMode').value = mode;
    var buttons = document.querySelectorAll('#crmSaveContactModal [data-gc-mode]');
    for (var i = 0; i < buttons.length; i++) {
        var active = buttons[i].getAttribute('data-gc-mode') === mode;
        buttons[i].style.background = active ? '#f0fdf4' : '#f8fafc';
        buttons[i].style.borderColor = active ? '#86efac' : '#cbd5e1';
        buttons[i].style.color = active ? '#166534' : '#334155';
    }
}
function crmApplySaveContactMode(mode) {
    document.getElementById('gcModalCustomLabel').value = crmComposeContactLabel(mode);
    crmSetSaveContactMode(mode);
}
function crmOpenSaveContactModal(btn) {
    var nowa = btn.getAttribute('data-nowa') || '';
    var nama = btn.getAttribute('data-nama') || '';
    var saved = btn.getAttribute('data-saved') || '';
    crmSaveContactState.nama = crmCleanWaName(nama);
    crmSaveContactState.def = btn.getAttribute('data-def') || '';
    document.getElementById('gcModalNowa').value = nowa;
    document.getElementById('gcModalNama').value = crmSaveContactState.nama;
    document.getElementById('gcModalPhoneDisplay').textContent = nowa || '-';
    document.getElementById('gcModalWaDisplay').textContent = crmSaveContactState.nama || '-';
    document.getElementById('gcModalDefDisplay').textContent = crmSaveContactState.def || '-';
    document.getElementById('gcModalSavedDisplay').textContent = saved;
    document.getElementById('gcModalSavedWrap').style.display = saved ? 'inline' : 'none';
    var submitBtn = document.getElementById('gcModalSubmit');
    submitBtn.disabled = false;
    submitBtn.textContent = 'Simpan Kontak';
    // Bawaan: Nama WA + Nama Default, mis. "Irta P1 DES/26".
    crmApplySaveContactMode('wa_default');
    document.getElementById('crmSaveContactModal').style.display = 'flex';
}
function crmCloseSaveContactModal() {
    document.getElementById('crmSaveContactModal').style.display = 'none';
}
document.addEventListener('DOMContentLoaded', function () {
    var modal = document.getElementById('crmSaveContactModal');
    var form = modal ? modal.querySelector('form') : null;
    if (!form) { return; }
    form.addEventListener('submit', function () {
        // Cegah klik ganda selagi menunggu jawaban Google.
        var submitBtn = document.getElementById('gcModalSubmit');
        setTimeout(function () {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Menyimpan...';
        }, 0);
    });
});
</script>
