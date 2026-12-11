<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/reminder-retention.php';

$crmTitle = 'Retention Rate';

if (isset($_GET['reset']) && (string)$_GET['reset'] === '1') {
    unset(
        $_SESSION['crm_retention_previous_source'],
        $_SESSION['crm_retention_current_source'],
        $_SESSION['crm_retention_ak'],
        $_SESSION['crm_retention_analyze']
    );
    header('Location: index.php?page=reminder-retention');
    exit;
}

$hasGetPrev = isset($_GET['previous_source']);
$hasGetCurr = isset($_GET['current_source']);

$previousSource = trim((string)(
    $hasGetPrev
        ? ($_GET['previous_source'] ?? '')
        : ($_SESSION['crm_retention_previous_source'] ?? '')
));

$currentSource = trim((string)(
    $hasGetCurr
        ? ($_GET['current_source'] ?? '')
        : ($_SESSION['crm_retention_current_source'] ?? '')
));

$selectedAk = trim((string)(
    isset($_GET['ak'])
        ? ($_GET['ak'] ?? '')
        : ($_SESSION['crm_retention_ak'] ?? '')
));

if (isset($_GET['analyze'])) {
    $analyze = (string)$_GET['analyze'] === '1';
} else {
    $analyze = ($previousSource !== '' && $currentSource !== '' && (string)($_SESSION['crm_retention_analyze'] ?? '1') === '1');
}

if ($previousSource !== '') {
    $_SESSION['crm_retention_previous_source'] = $previousSource;
} elseif ($hasGetPrev) {
    unset($_SESSION['crm_retention_previous_source']);
}

if ($currentSource !== '') {
    $_SESSION['crm_retention_current_source'] = $currentSource;
} elseif ($hasGetCurr) {
    unset($_SESSION['crm_retention_current_source']);
}

$_SESSION['crm_retention_ak'] = $selectedAk;
$_SESSION['crm_retention_analyze'] = $analyze ? '1' : '0';

$currentRetentionParams = [
    'page' => 'reminder-retention',
    'previous_source' => $previousSource,
    'current_source' => $currentSource,
    'ak' => $selectedAk,
    'analyze' => $analyze ? '1' : '0',
];
if (!empty($_GET['open_groups'])) {
    $currentRetentionParams['open_groups'] = (string)$_GET['open_groups'];
}
$currentRetentionUrl = 'index.php?' . http_build_query($currentRetentionParams);

$threshold = 70.0;

$csvImports = [];
$paymentSources = [];
$analysis = null;
$analysisError = '';
$historyMap = [];
$previousRecords = [];
$allPreviousRecords = [];
$currentRecords = [];

try {
    $csvImports = crmReminderCsvList();
} catch (Throwable $e) {
    error_log('CRM retention CSV source list failed: ' . $e->getMessage());
}

try {
    $result = $conn->query(
        "SELECT bulan_pembayaran, MAX(id) AS last_id
         FROM pembayaran
         WHERE bulan_pembayaran IS NOT NULL
           AND bulan_pembayaran <> ''
         GROUP BY bulan_pembayaran
         ORDER BY last_id DESC"
    );
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $paymentSources[] = (string)$row['bulan_pembayaran'];
        }
    }
} catch (Throwable $e) {
    error_log('CRM retention payment source list failed: ' . $e->getMessage());
}

$sourceLabel = static function (string $source) use ($csvImports): string {
    [$type, $value] = crmRetentionParseSourceKey($source);

    if ($type === 'csv') {
        foreach ($csvImports as $item) {
            if ((string)($item['file'] ?? '') === $value) {
                return 'CSV · ' . (string)($item['label'] ?? $value);
            }
        }
        return 'CSV · ' . $value;
    }

    if ($type === 'payment') {
        return 'Pembayaran · ' . $value;
    }

    return 'Sumber belum dipilih';
};

$formatRate = static function (float $rate): string {
    $rounded = round($rate, 1);
    return (abs($rounded - round($rounded)) < 0.001)
        ? number_format($rounded, 0, ',', '.')
        : number_format($rounded, 1, ',', '.');
};

$formatHistory = static function (array $history): string {
    $count = (int)($history['count'] ?? 0);
    $lastAt = (string)($history['last_at'] ?? '');
    $lastTemplate = trim((string)($history['last_template'] ?? ''));

    if ($count < 1 || $lastAt === '') {
        return 'Belum pernah dihubungi';
    }

    $timestamp = strtotime($lastAt);
    if (!$timestamp) {
        return $count . 'x';
    }

    $label = date('Y-m-d', $timestamp) === date('Y-m-d')
        ? 'Hari ini ' . date('H:i', $timestamp)
        : date('d/m/Y H:i', $timestamp);

    $result = $count . 'x · ' . $label;
    if ($lastTemplate !== '') {
        $result .= ' · Template: ' . $lastTemplate;
    }
    return $result;
};

if ($analyze) {
    if ($previousSource === '' || $currentSource === '') {
        $analysisError = 'Pilih sumber batch sebelumnya dan batch sekarang terlebih dahulu.';
    } elseif ($previousSource === $currentSource) {
        // Comparing a source with itself is valid, but it is usually accidental.
        // Keep it allowed because the result is deterministic and harmless.
    }

    if ($analysisError === '') {
        try {
            $previousRecords = crmRetentionLoadSource($conn, $previousSource);
            $allPreviousRecords = $previousRecords;
            $currentRecords = crmRetentionLoadSource($conn, $currentSource);

            if ($selectedAk !== '') {
                $akKey = crmRetentionNormalizeGroup($selectedAk);

                $previousRecords = array_filter(
                    $previousRecords,
                    static fn(array $record): bool => (string)($record['group_key'] ?? '') === $akKey
                );

                // AK is the cohort's grouping from the previous batch.
                // Do not filter the current batch by AK: a participant may
                // continue while moving to another AK.
                $previousRecords = array_values($previousRecords);
            }

            $analysis = crmRetentionCompare($previousRecords, $currentRecords);

            // History is optional UI metadata. If log_wa has a problem,
            // retention numbers must still render.
            try {
                $historyMap = crmRetentionLoadHistory($conn, $analysis['not_continued']);
            } catch (Throwable $historyError) {
                error_log('CRM retention history read failed: ' . $historyError->getMessage());
                $historyMap = [];
            }
        } catch (Throwable $e) {
            error_log('CRM retention analysis failed: ' . $e->getMessage());
            $analysisError = 'Analisis retention gagal diproses. Periksa sumber yang dipilih dan coba lagi.';
            $analysis = null;
            $previousRecords = [];
            $allPreviousRecords = [];
            $currentRecords = [];
            $historyMap = [];
        }
    }
}

$akOptions = [];
if ($analysis !== null) {
    foreach ($allPreviousRecords as $record) {
        $key = (string)($record['group_key'] ?? '');
        if ($key === '') continue;
        $akOptions[$key] = crmRetentionDisplayGroup((string)($record['group'] ?? ''));
    }
    uasort($akOptions, static fn(string $a, string $b): int => strcasecmp($a, $b));
}

$templates = [];
try {
    $result = $conn->query("SELECT id, category, title, content FROM wa_templates ORDER BY category, title");
    if ($result) {
        $templates = $result->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $e) {
    error_log('CRM retention template list failed: ' . $e->getMessage());
}

$returnQuery = http_build_query([
    'previous_source' => $previousSource,
    'current_source' => $currentSource,
    'ak' => $selectedAk,
    'analyze' => '1',
]);

$openGroups = [];
if (isset($_GET['open_groups']) && is_scalar($_GET['open_groups'])) {
    $decodedOpenGroups = json_decode((string)$_GET['open_groups'], true);
    if (is_array($decodedOpenGroups)) {
        foreach ($decodedOpenGroups as $group) {
            $groupKey = crmRetentionNormalizeGroup((string)$group);
            if ($groupKey !== '') {
                $openGroups[$groupKey] = true;
            }
        }
    }
}

$rate = (float)($analysis['rate'] ?? 0.0);
$rateClass = $rate >= $threshold ? 'good' : 'bad';
?>
<section class="retention-page">
    <div class="retention-topbar">
        <a class="reminder-back-btn" href="?page=reminder" title="Kembali ke Reminder" aria-label="Kembali ke Reminder">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
        </a>
    </div>

    <section class="retention-hero">
        <div>
            <span class="reminder-kicker">Workspace Reminder</span>
            <h1>Retention Rate</h1>
            <p>Ukur berapa banyak peserta dari batch sebelumnya yang kembali lanjut di batch sekarang.</p>
            <div class="crm-workspace-header-actions" style="margin-top:12px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <a class="crm-btn-refresh" href="<?= htmlspecialchars($currentRetentionUrl) ?>" title="Segarkan data terbaru tanpa mengubah pilihan batch" style="display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:999px;font-size:13px;font-weight:600;background:#fff;border:1px solid #d1d5db;color:#374151;text-decoration:none;">
                    <i class="fa-solid fa-arrows-rotate"></i> Refresh
                </a>
                <?php if ($previousSource !== '' || $currentSource !== ''): ?>
                    <a class="crm-btn-reset" href="index.php?page=reminder-retention&reset=1" title="Reset pilihan batch" style="display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:999px;font-size:13px;font-weight:600;background:#fff;border:1px solid #e5e7eb;color:#6b7280;text-decoration:none;">
                        <i class="fa-solid fa-rotate-left"></i> Reset
                    </a>
                <?php endif; ?>
            </div>
        </div>
        <div class="retention-rule">
            <strong>Rumus</strong>
            <span>Lanjut ÷ total batch sebelumnya × 100%</span>
            <small>Peserta Baru tidak masuk perhitungan retention.</small>
        </div>
    </section>

    <section class="reminder-card retention-source-card">
        <div class="reminder-card-head">
            <div>
                <span class="reminder-kicker">Sumber analisis</span>
                <h2>Bandingkan dua batch</h2>
            </div>
            <?php if ($analysis !== null): ?>
                <span class="retention-source-badge"><i class="fa-solid fa-check"></i> Analisis aktif</span>
            <?php endif; ?>
        </div>

        <form method="get" class="retention-source-form">
            <input type="hidden" name="page" value="reminder-retention">
            <input type="hidden" name="analyze" value="1">
            <input type="hidden" name="open_groups" value="<?= htmlspecialchars((string)($_GET['open_groups'] ?? '[]'), ENT_QUOTES) ?>">

            <label>
                <span>Batch sebelumnya</span>
                <select name="previous_source" required>
                    <option value="">Pilih sumber...</option>
                    <?php foreach ($csvImports as $item):
                        $value = crmRetentionSourceKey('csv', (string)$item['file']);
                    ?>
                        <option value="<?= htmlspecialchars($value, ENT_QUOTES) ?>" <?= $previousSource === $value ? 'selected' : '' ?>>
                            CSV · <?= htmlspecialchars((string)$item['label']) ?> · <?= (int)($item['matched_count'] ?? 0) ?> cocok
                        </option>
                    <?php endforeach; ?>
                    <?php foreach ($paymentSources as $item):
                        $value = crmRetentionSourceKey('payment', $item);
                    ?>
                        <option value="<?= htmlspecialchars($value, ENT_QUOTES) ?>" <?= $previousSource === $value ? 'selected' : '' ?>>
                            Pembayaran · <?= htmlspecialchars($item) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <span class="retention-arrow" aria-hidden="true"><i class="fa-solid fa-arrow-right"></i></span>

            <label>
                <span>Batch sekarang</span>
                <select name="current_source" required>
                    <option value="">Pilih sumber...</option>
                    <?php foreach ($csvImports as $item):
                        $value = crmRetentionSourceKey('csv', (string)$item['file']);
                    ?>
                        <option value="<?= htmlspecialchars($value, ENT_QUOTES) ?>" <?= $currentSource === $value ? 'selected' : '' ?>>
                            CSV · <?= htmlspecialchars((string)$item['label']) ?> · <?= (int)($item['matched_count'] ?? 0) ?> cocok
                        </option>
                    <?php endforeach; ?>
                    <?php foreach ($paymentSources as $item):
                        $value = crmRetentionSourceKey('payment', $item);
                    ?>
                        <option value="<?= htmlspecialchars($value, ENT_QUOTES) ?>" <?= $currentSource === $value ? 'selected' : '' ?>>
                            Pembayaran · <?= htmlspecialchars($item) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>
                <span>AK</span>
                <select name="ak">
                    <option value="">Semua AK</option>
                    <?php foreach ($akOptions as $key => $label): ?>
                        <option value="<?= htmlspecialchars($label, ENT_QUOTES) ?>" <?= crmRetentionNormalizeGroup($selectedAk) === $key ? 'selected' : '' ?>>
                            <?= htmlspecialchars($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <button class="retention-analyze-btn" type="submit">
                <i class="fa-solid fa-chart-simple"></i>
                Analisis
            </button>
        </form>

        <div class="retention-source-note">
            <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
            <span>CSV hanya dibaca dari file server. Payment dibaca dari tabel <code>pembayaran</code>. Identitas retention dicocokkan berdasarkan nama peserta yang sudah dinormalisasi. Data CSV tanpa tutor (antrean) tidak masuk penghitungan.</span>
        </div>

        <?php if ($analysisError !== ''): ?>
            <div class="retention-alert error">
                <i class="fa-solid fa-circle-exclamation"></i>
                <span><?= htmlspecialchars($analysisError) ?></span>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($analysis !== null): ?>
        <section class="retention-summary-grid">
            <article class="retention-summary-card">
                <span class="retention-summary-icon blue"><i class="fa-solid fa-users"></i></span>
                <div><strong><?= (int)$analysis['previous_count'] ?></strong><small>Batch sebelumnya</small></div>
            </article>
            <article class="retention-summary-card">
                <span class="retention-summary-icon purple"><i class="fa-solid fa-user-group"></i></span>
                <div><strong><?= (int)$analysis['current_count'] ?></strong><small>Batch sekarang</small></div>
            </article>
            <article class="retention-summary-card">
                <span class="retention-summary-icon green"><i class="fa-solid fa-user-check"></i></span>
                <div><strong><?= (int)$analysis['continued_count'] ?></strong><small>Lanjut</small></div>
            </article>
            <article class="retention-summary-card <?= $rateClass ?>">
                <span class="retention-summary-icon <?= $rateClass ?>"><i class="fa-solid fa-chart-line"></i></span>
                <div><strong><?= $formatRate($rate) ?>%</strong><small>Retention Rate · batas <?= $formatRate($threshold) ?>%</small></div>
            </article>
            <article class="retention-summary-card">
                <span class="retention-summary-icon red"><i class="fa-solid fa-user-minus"></i></span>
                <div><strong><?= (int)$analysis['not_continued_count'] ?></strong><small>Tidak lanjut</small></div>
            </article>
        </section>

        <div class="retention-followup-workspace">
        <?php if ($analysis['not_continued_count'] > 0): ?>
            <div class="retention-followup-anchor">
            <section class="reminder-card retention-compose-card">
                <div class="reminder-card-head">
                    <div>
                        <span class="reminder-kicker">Follow-up</span>
                        <h2>Hubungi peserta yang tidak lanjut</h2>
                    </div>
                    <span class="retention-selected-count" id="retentionSelectedCount">0 dipilih</span>
                </div>

                <?php if ($templates): ?>
                    <form method="post" action="actions/reminder-retention-send.php" id="retentionSendForm">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars(crmCsrfToken()) ?>">
                        <input type="hidden" name="selected" id="retentionSelectedInput" value="[]">
                        <input type="hidden" name="template_id" id="retentionTemplateId" value="<?= (int)$templates[0]['id'] ?>">
                        <input type="hidden" name="return_query" value="<?= htmlspecialchars($returnQuery, ENT_QUOTES) ?>">
                        <input type="hidden" name="open_groups" id="retentionOpenGroups" value="<?= htmlspecialchars((string)($_GET['open_groups'] ?? '[]'), ENT_QUOTES) ?>">
                        <input type="hidden" name="scroll_y" id="retentionScrollY" value="<?= (int)($_GET['scroll_y'] ?? 0) ?>">

                        <div class="retention-compose-grid">
                            <label class="reminder-field">
                                <span>Template</span>
                                <select id="retentionTemplate" name="template_id_select">
                                    <?php foreach ($templates as $template): ?>
                                        <option value="<?= (int)$template['id'] ?>"><?= htmlspecialchars((string)$template['title']) ?><?= (string)$template['category'] !== '' ? ' · ' . htmlspecialchars((string)$template['category']) : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>

                            <div class="retention-preview-box">
                                <span>Preview</span>
                                <p id="retentionPreview">Pilih peserta untuk melihat preview pesan.</p>
                            </div>

                            <button class="retention-send-btn" type="submit" id="retentionSendBtn" disabled>
                                <i class="fa-solid fa-paper-plane"></i>
                                Kirim Reminder
                            </button>
                        </div>
                        <small class="retention-compose-help">Maksimal 100 peserta per sekali kirim. Placeholder <code>{nama}</code> akan otomatis diganti nama peserta.</small>
                    </form>
                <?php else: ?>
                    <div class="retention-alert">
                        <i class="fa-solid fa-message"></i>
                        <span>Belum ada template pada <code>wa_templates</code>. Buat template dari Reminder Pembayaran terlebih dahulu.</span>
                    </div>
                <?php endif; ?>
            </section>
            </div>
        <?php endif; ?>

        <section class="reminder-card retention-detail-card">
            <div class="reminder-card-head">
                <div>
                    <span class="reminder-kicker">Breakdown</span>
                    <h2>Retention per AK</h2>
                </div>
                <span class="retention-count-note"><?= htmlspecialchars($sourceLabel($previousSource)) ?> → <?= htmlspecialchars($sourceLabel($currentSource)) ?></span>
            </div>

            <?php if (!$analysis['breakdown']): ?>
                <div class="reminder-empty">
                    <i class="fa-solid fa-chart-simple"></i>
                    <strong>Tidak ada peserta pada filter ini</strong>
                    <span>Coba ganti AK atau sumber batch.</span>
                </div>
            <?php else: ?>
                <div class="retention-breakdown-list">
                    <div class="retention-breakdown-head">
                        <span>AK</span>
                        <span>Total</span>
                        <span>Lanjut</span>
                        <span>Tidak lanjut</span>
                        <span>Retention</span>
                        <span></span>
                    </div>

                    <?php
                    try {
                        $retentionTutors = crmRetentionLoadTutors($conn);
                    } catch (Throwable $e) {
                        error_log('CRM retention tutor list failed: ' . $e->getMessage());
                        $retentionTutors = [];
                    }
                    ?>
                    <?php foreach ($analysis['breakdown'] as $item):
                        $groupKey = crmRetentionNormalizeGroup((string)$item['group']);
                        $continuedForGroup = [];
                        $notContinuedForGroup = [];

                        foreach ($analysis['continued'] as $record) {
                            if ((string)($record['group_key'] ?? '') === $groupKey) {
                                $continuedForGroup[] = $record;
                            }
                        }

                        foreach ($analysis['not_continued'] as $record) {
                            if ((string)($record['group_key'] ?? '') === $groupKey) {
                                $notContinuedForGroup[] = $record;
                            }
                        }

                        $itemClass = (float)$item['rate'] >= $threshold ? 'good' : 'bad';
                    ?>
                        <details class="retention-group" data-group-key="<?= htmlspecialchars($groupKey, ENT_QUOTES) ?>" <?= (count($analysis['breakdown']) === 1 || isset($openGroups[$groupKey])) ? 'open' : '' ?>>
                            <summary>
                                <span class="retention-group-title">
                                    <strong><?= htmlspecialchars((string)$item['group']) ?></strong>
                                </span>
                                <span class="retention-group-stat"><?= (int)$item['total'] ?></span>
                                <span class="retention-group-stat good-text">
                                    <?php if ((int)$item['continued'] < 10): ?>
                                        <span class="retention-low-continued-warning" title="Kurang dari 10 peserta lanjut"><?= (int)$item['continued'] ?></span>
                                    <?php else: ?>
                                        <?= (int)$item['continued'] ?>
                                    <?php endif; ?>
                                </span>
                                <span class="retention-group-stat bad-text"><?= (int)$item['not_continued'] ?></span>
                                <span class="retention-group-rate <?= $itemClass ?>"><?= $formatRate((float)$item['rate']) ?>%</span>
                                <i class="fa-solid fa-chevron-down retention-chevron" aria-hidden="true"></i>
                            </summary>

                            <?php
                            $tutorReminderQuery = http_build_query([
                                'page' => 'reminder-pengajar',
                                'retention_context' => '1',
                                'previous_source' => $previousSource,
                                'current_source' => $currentSource,
                                'retention_ak' => (string)$item['group'],
                                'halaqoh' => (string)$item['group'],
                            ]);
                        ?>
                        <?php
                            $groupTutors = $retentionTutors[$groupKey] ?? [];
                            $groupTutorMessage = crmRetentionBuildTutorMessage((string)$item['group'], $continuedForGroup, $notContinuedForGroup);
                        ?>
                        <div class="retention-tutor-bar">
                            <span class="retention-tutor-bar-label"><i class="fa-solid fa-chalkboard-user" aria-hidden="true"></i> Tutor</span>
                            <?php if (!$groupTutors): ?>
                                <span class="retention-tutor-empty">Tutor AK ini belum terdaftar di data pengajar.</span>
                            <?php else: ?>
                                <?php foreach ($groupTutors as $tutor):
                                    $tutorWaLink = crmRetentionWaLink(
                                        (string)$tutor['nowa'],
                                        str_replace('{nama}', (string)$tutor['nama'], $groupTutorMessage)
                                    );
                                ?>
                                    <span class="retention-tutor-chip">
                                        <strong><?= htmlspecialchars((string)$tutor['nama']) ?></strong>
                                        <?php if ($tutorWaLink !== ''): ?>
                                            <a class="retention-wa-link" href="<?= htmlspecialchars($tutorWaLink, ENT_QUOTES) ?>" target="_blank" rel="noopener noreferrer" title="Buka chat WhatsApp ke tutor ini dengan rekap retention sudah terisi">
                                                <i class="fa-brands fa-whatsapp" aria-hidden="true"></i><span>Hubungi via WA</span>
                                            </a>
                                        <?php else: ?>
                                            <small>Nomor WA tidak tersedia</small>
                                        <?php endif; ?>
                                    </span>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                        <div class="retention-detail-columns">
                                <div class="retention-detail-panel continued">
                                    <div class="retention-detail-panel-head">
                                        <div><strong>Lanjut</strong><small><?= count($continuedForGroup) ?> peserta</small></div>
                                        <span><i class="fa-solid fa-user-check"></i></span>
                                    </div>

                                    <?php if (!$continuedForGroup): ?>
                                        <div class="retention-mini-empty">Belum ada peserta yang lanjut.</div>
                                    <?php else: ?>
                                        <div class="retention-person-list">
                                            <?php foreach ($continuedForGroup as $record): ?>
                                                <div class="retention-person">
                                                    <span class="retention-person-avatar"><?= htmlspecialchars(mb_strtoupper(mb_substr((string)$record['name'], 0, 1))) ?></span>
                                                    <div>
                                                        <strong><?= htmlspecialchars((string)$record['name']) ?></strong>
                                                        <small><?= htmlspecialchars((string)$record['target_wa']) ?></small>
                                                    </div>
                                                    <span class="retention-person-status continue">Lanjut</span>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <div class="retention-detail-panel not-continued">
                                    <div class="retention-detail-panel-head">
                                        <div>
                                            <strong>Tidak lanjut</strong>
                                            <small><?= count($notContinuedForGroup) ?> peserta</small>
                                        </div>
                                        <div class="retention-detail-panel-actions">
                                            <?php if ($continuedForGroup || $notContinuedForGroup): ?>
                                                <form method="post" action="actions/reminder-retention-tutor-send.php" class="retention-send-tutor-form" data-retention-tutor-send>
                                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(crmCsrfToken()) ?>">
                                                    <input type="hidden" name="previous_source" value="<?= htmlspecialchars($previousSource, ENT_QUOTES) ?>">
                                                    <input type="hidden" name="current_source" value="<?= htmlspecialchars($currentSource, ENT_QUOTES) ?>">
                                                    <input type="hidden" name="retention_ak" value="<?= htmlspecialchars((string)$item['group'], ENT_QUOTES) ?>">
                                                    <input type="hidden" name="open_groups" data-retention-tutor-open-groups value="<?= htmlspecialchars((string)($_GET['open_groups'] ?? '[]'), ENT_QUOTES) ?>">
                                                    <input type="hidden" name="scroll_y" data-retention-tutor-scroll-y value="<?= (int)($_GET['scroll_y'] ?? 0) ?>">
                                                    <button class="retention-send-tutor-btn" type="submit" title="Kirim rekap retention (lanjut dan tidak lanjut) ke tutor lewat sistem">
                                                        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i>
                                                        <span>Kirim ke Tutor</span>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                            <button
                                                type="button"
                                                class="retention-copy-names-btn"
                                                data-copy-names
                                                title="Salin nama peserta yang tidak lanjut"
                                                aria-label="Salin nama peserta yang tidak lanjut"
                                            >
                                                <i class="fa-regular fa-copy" aria-hidden="true"></i>
                                                <span>Salin nama</span>
                                            </button>
                                            <span class="retention-detail-status-icon"><i class="fa-solid fa-user-minus"></i></span>
                                        </div>
                                    </div>

                                    <?php if (!$notContinuedForGroup): ?>
                                        <div class="retention-mini-empty">Semua peserta pada AK ini lanjut.</div>
                                    <?php else: ?>
                                        <div class="retention-person-list">
                                            <?php foreach ($notContinuedForGroup as $record):
                                                $targetWa = crmReminderCsvNormalizeWa((string)$record['target_wa']);
                                                $history = $historyMap[$targetWa] ?? [];
                                            ?>
                                                <label class="retention-person selectable<?= $targetWa === '' ? ' disabled' : '' ?>">
                                                    <input
                                                        type="checkbox"
                                                        class="retention-target"
                                                        value="<?= htmlspecialchars($targetWa, ENT_QUOTES) ?>"
                                                        data-name="<?= htmlspecialchars((string)$record['name'], ENT_QUOTES) ?>"
                                                        <?= $targetWa === '' ? 'disabled' : '' ?>
                                                    >
                                                    <span class="retention-person-avatar"><?= htmlspecialchars(mb_strtoupper(mb_substr((string)$record['name'], 0, 1))) ?></span>
                                                    <div>
                                                        <strong><?= htmlspecialchars((string)$record['name']) ?></strong>
                                                        <small><?= $targetWa !== '' ? htmlspecialchars($targetWa) : 'Nomor WA tidak tersedia' ?></small>
                                                        <?php if ($targetWa !== ''): ?>
                                                            <em><i class="fa-solid fa-rotate-left"></i> <?= htmlspecialchars($formatHistory($history)) ?></em>
                                                        <?php else: ?>
                                                            <em><i class="fa-solid fa-circle-info"></i> Tidak bisa dikirimi reminder</em>
                                                        <?php endif; ?>
                                                    </div>
                                                    <span class="retention-person-status stop">Tidak lanjut</span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </details>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        </div>

    <?php else: ?>
        <section class="reminder-card retention-empty-state">
            <span class="retention-empty-icon"><i class="fa-solid fa-chart-line"></i></span>
            <h2>Siap menghitung retention</h2>
            <p>Pilih sumber batch sebelumnya dan batch sekarang, lalu jalankan analisis. Peserta Baru tidak akan masuk ke denominator retention.</p>
            <div class="retention-empty-rules">
                <span><i class="fa-solid fa-user"></i> Cocokkan nama peserta</span>
                <span><i class="fa-solid fa-user-slash"></i> Abaikan antrean tanpa tutor</span>
                <span><i class="fa-solid fa-database"></i> Tidak membuat tabel retention</span>
            </div>
        </section>
    <?php endif; ?>
</section>

<script>
(() => {
    const form = document.getElementById('retentionSendForm');
    if (!form) return;

    /*
     * Sticky CSS bisa gagal ketika salah satu parent workspace memiliki
     * overflow/scroll context. Karena follow-up harus benar-benar tetap
     * terlihat saat scroll, gunakan fallback floating berbasis scroll.
     * Anchor tetap mempertahankan tinggi card sehingga breakdown tidak meloncat.
     */
    const followupAnchor = document.querySelector('.retention-followup-anchor');
    const followupCard = followupAnchor?.querySelector('.retention-compose-card');
    const floatingTop = () => window.innerWidth <= 760 ? 8 : 12;
    let followupStart = 0;
    let floating = false;

    const measureFollowup = () => {
        if (!followupAnchor || !followupCard) return;
        if (floating) {
            const rect = followupAnchor.getBoundingClientRect();
            followupCard.style.left = rect.left + 'px';
            followupCard.style.width = rect.width + 'px';
            followupCard.style.top = floatingTop() + 'px';
            followupAnchor.style.height = followupCard.offsetHeight + 'px';
            return;
        }

        followupCard.style.left = '';
        followupCard.style.width = '';
        followupCard.style.top = '';
        followupAnchor.style.height = '';
        followupStart = followupAnchor.getBoundingClientRect().top + window.scrollY;
    };

    const updateFollowupFloat = () => {
        if (!followupAnchor || !followupCard) return;

        const shouldFloat = window.scrollY > followupStart - floatingTop();

        if (shouldFloat !== floating) {
            floating = shouldFloat;
            followupCard.classList.toggle('is-floating', floating);

            if (floating) {
                const rect = followupAnchor.getBoundingClientRect();
                followupCard.style.left = rect.left + 'px';
                followupCard.style.width = rect.width + 'px';
                followupCard.style.top = floatingTop() + 'px';
                followupAnchor.style.height = followupCard.offsetHeight + 'px';
            } else {
                followupCard.style.left = '';
                followupCard.style.width = '';
                followupCard.style.top = '';
                followupAnchor.style.height = '';
            }
        } else if (floating) {
            const rect = followupAnchor.getBoundingClientRect();
            followupCard.style.left = rect.left + 'px';
            followupCard.style.width = rect.width + 'px';
            followupCard.style.top = floatingTop() + 'px';
            followupAnchor.style.height = followupCard.offsetHeight + 'px';
        }
    };

    measureFollowup();
    window.addEventListener('scroll', updateFollowupFloat, { passive: true });
    window.addEventListener('resize', () => {
        measureFollowup();
        updateFollowupFloat();
    });

    const templateSelect = document.getElementById('retentionTemplate');
    const templateId = document.getElementById('retentionTemplateId');
    const selectedInput = document.getElementById('retentionSelectedInput');
    const selectedCount = document.getElementById('retentionSelectedCount');
    const preview = document.getElementById('retentionPreview');
    const sendButton = document.getElementById('retentionSendBtn');
    const targets = [...document.querySelectorAll('.retention-target')];

    const templates = <?= json_encode(
        array_map(
            static fn(array $item): array => [
                'id' => (int)$item['id'],
                'content' => (string)$item['content'],
            ],
            $templates
        ),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) ?>;

    const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, char => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    }[char]));

    const getSelected = () => targets.filter(item => item.checked).slice(0, 100).map(item => ({
        name: item.dataset.name || 'Kak',
        nowa: item.value
    }));

    const getTemplate = () => templates.find(item => item.id === Number(templateSelect?.value || 0)) || null;

    const renderPreview = () => {
        const selected = getSelected();
        const template = getTemplate();

        if (!selected.length || !template) {
            preview.textContent = 'Pilih peserta untuk melihat preview pesan.';
            return;
        }

        preview.textContent = String(template.content || '')
            .replace(/\{nama\}/gi, selected[0].name)
            .replace(/\[nama\]/gi, selected[0].name);
    };

    const targetStorageKey = 'crm_retention_targets_' + encodeURIComponent(<?= json_encode($previousSource . '__' . $currentSource) ?>);
    try {
        const savedRaw = sessionStorage.getItem(targetStorageKey);
        if (savedRaw) {
            const savedTargets = JSON.parse(savedRaw);
            if (Array.isArray(savedTargets) && savedTargets.length > 0) {
                const savedSet = new Set(savedTargets.map(String));
                targets.forEach(chk => {
                    if (savedSet.has(String(chk.value))) {
                        chk.checked = true;
                    }
                });
            }
        }
    } catch (_) {}

    const sync = () => {
        const selected = getSelected();
        const checked = targets.filter(item => item.checked);

        if (checked.length > 100) {
            checked.slice(100).forEach(item => { item.checked = false; });
        }

        selectedInput.value = JSON.stringify(selected);
        selectedCount.textContent = selected.length + ' dipilih';
        sendButton.disabled = selected.length < 1 || !getTemplate();
        renderPreview();

        try {
            const checkedVals = targets.filter(t => t.checked).map(t => t.value);
            if (checkedVals.length > 0) {
                sessionStorage.setItem(targetStorageKey, JSON.stringify(checkedVals));
            } else {
                sessionStorage.removeItem(targetStorageKey);
            }
        } catch (_) {}
    };

    sync();

    const showCopyFeedback = (button, message) => {
        if (!button) return;
        const label = button.querySelector('span');
        const icon = button.querySelector('i');
        const originalLabel = label?.textContent || 'Salin nama';
        const originalIcon = icon?.className || 'fa-regular fa-copy';

        if (label) label.textContent = message;
        if (icon) icon.className = 'fa-solid fa-check';

        window.setTimeout(() => {
            if (label) label.textContent = originalLabel;
            if (icon) icon.className = originalIcon;
        }, 1400);
    };

    document.querySelectorAll('[data-copy-names]').forEach(button => {
        button.addEventListener('click', async () => {
            const panel = button.closest('.retention-detail-panel.not-continued');
            if (!panel) return;

            const names = [...panel.querySelectorAll('.retention-person strong')]
                .map(item => item.textContent.trim())
                .filter(Boolean);

            if (!names.length) {
                showCopyFeedback(button, 'Kosong');
                return;
            }

            const text = names.join('\n');

            try {
                await navigator.clipboard.writeText(text);
                showCopyFeedback(button, 'Tersalin');
            } catch (error) {
                const textarea = document.createElement('textarea');
                textarea.value = text;
                textarea.style.position = 'fixed';
                textarea.style.opacity = '0';
                document.body.appendChild(textarea);
                textarea.focus();
                textarea.select();

                try {
                    document.execCommand('copy');
                    showCopyFeedback(button, 'Tersalin');
                } catch (fallbackError) {
                    showCopyFeedback(button, 'Gagal');
                } finally {
                    textarea.remove();
                }
            }
        });
    });

    targets.forEach(item => item.addEventListener('change', sync));
    templateSelect?.addEventListener('change', () => {
        templateId.value = templateSelect.value;
        sync();
    });

    const openGroupsInput = document.getElementById('retentionOpenGroups');

    const syncOpenGroups = () => {
        const groups = [...document.querySelectorAll('.retention-group[open][data-group-key]')]
            .map(item => item.dataset.groupKey || '')
            .filter(Boolean);
        if (openGroupsInput) {
            openGroupsInput.value = JSON.stringify(groups);
        }
    };

    document.querySelectorAll('.retention-group').forEach(group => {
        group.addEventListener('toggle', syncOpenGroups);
    });

    form.addEventListener('submit', event => {
        try { sessionStorage.removeItem(targetStorageKey); } catch (_) {}
        sync();
        syncOpenGroups();

        const scrollYInput = document.getElementById('retentionScrollY');
        if (scrollYInput) {
            scrollYInput.value = String(Math.max(0, Math.round(window.scrollY || window.pageYOffset || 0)));
        }

        const selected = getSelected();

        if (!selected.length || !getTemplate()) {
            event.preventDefault();
            return;
        }

        if (selected.length > 20) {
            event.preventDefault();
            alert('⚠️ PROTEKSI ANTI-BANNED WHATSAPP:\n\nAnda memilih ' + selected.length + ' peserta. Pengiriman instan dibatasi maksimal 20 peserta per batch demi mencegah pemblokiran nomor WhatsApp.');
            return;
        }

        if (!window.confirm('Kirim reminder ke ' + selected.length + ' peserta yang dipilih?')) {
            event.preventDefault();
            return;
        }

        event.preventDefault();

        if (form.dataset.sending === '1') {
            return;
        }

        form.dataset.sending = '1';
        form.classList.add('is-sending');
        form.setAttribute('aria-busy', 'true');

        sendButton.disabled = true;
        sendButton.innerHTML = '<span class="retention-loading-spinner" aria-hidden="true"></span> Mengirim...';

        targets.forEach(item => { item.disabled = true; });
        if (templateSelect) templateSelect.disabled = true;

        const overlay = document.createElement('div');
        overlay.className = 'retention-send-overlay';
        overlay.setAttribute('role', 'status');
        overlay.setAttribute('aria-live', 'polite');
        overlay.innerHTML = `
            <div class="retention-send-loading">
                <span class="retention-loading-spinner large" aria-hidden="true"></span>
                <strong>Mengirim reminder...</strong>
                <small>Mohon tunggu, pesan sedang diproses.</small>
            </div>
        `;
        document.body.appendChild(overlay);

        // Beri browser dua frame untuk benar-benar menggambar loading state
        // sebelum navigasi POST dimulai.
        window.requestAnimationFrame(() => {
            window.requestAnimationFrame(() => {
                form.submit();
            });
        });
    });

    sync();

    const restoreScrollY = <?= (int)($_GET['scroll_y'] ?? 0) ?>;
    if (restoreScrollY > 0) {
        window.requestAnimationFrame(() => {
            window.requestAnimationFrame(() => {
                window.scrollTo(0, restoreScrollY);
                updateFollowupFloat();
            });
        });
    }
})();
</script>
<script>
(() => {
    document.querySelectorAll('[data-retention-tutor-send]').forEach(form => {
        form.addEventListener('submit', event => {
            if (form.dataset.sending === '1') {
                event.preventDefault();
                return;
            }

            const button = form.querySelector('button[type="submit"]');
            if (!window.confirm('Kirim rekap retention (peserta lanjut dan tidak lanjut) ke semua tutor AK ini sekarang?')) {
                event.preventDefault();
                return;
            }

            event.preventDefault();
            form.dataset.sending = '1';
            form.setAttribute('aria-busy', 'true');

            const openGroupsInput = form.querySelector('[data-retention-tutor-open-groups]');
            const scrollYInput = form.querySelector('[data-retention-tutor-scroll-y]');
            const groups = [...document.querySelectorAll('.retention-group[open][data-group-key]')]
                .map(item => item.dataset.groupKey || '')
                .filter(Boolean);

            if (openGroupsInput) openGroupsInput.value = JSON.stringify(groups);
            if (scrollYInput) {
                scrollYInput.value = String(Math.max(0, Math.round(window.scrollY || window.pageYOffset || 0)));
            }

            button.disabled = true;
            button.innerHTML = '<span class="retention-loading-spinner" aria-hidden="true"></span><span>Mengirim...</span>';

            const overlay = document.createElement('div');
            overlay.className = 'retention-send-overlay';
            overlay.setAttribute('role', 'status');
            overlay.setAttribute('aria-live', 'polite');
            overlay.innerHTML = `
                <div class="retention-send-loading">
                    <span class="retention-loading-spinner large" aria-hidden="true"></span>
                    <strong>Mengirim reminder tutor...</strong>
                    <small>Mohon tunggu, pesan sedang diproses.</small>
                </div>
            `;
            document.body.appendChild(overlay);

            window.requestAnimationFrame(() => {
                window.requestAnimationFrame(() => {
                    form.submit();
                });
            });
        });
    });

    if (window.history && window.history.replaceState) {
        const targetUrl = <?= json_encode($currentRetentionUrl, JSON_UNESCAPED_SLASHES) ?>;
        if (targetUrl) {
            const currentSearch = window.location.search || '';
            const targetSearch = targetUrl.substring(targetUrl.indexOf('?'));
            if (currentSearch !== targetSearch) {
                window.history.replaceState(null, '', targetUrl);
            }
        }
    }
})();
</script>
