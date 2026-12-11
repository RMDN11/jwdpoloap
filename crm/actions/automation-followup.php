<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/automation-followup.php';
require_once __DIR__ . '/../lib/automation-engine.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !crmVerifyCsrf($_POST['csrf'] ?? null)) {
    http_response_code(403);
    exit('Permintaan tidak valid.');
}

crmAutomationEnsureTables($conn);

$action = trim((string)($_POST['action'] ?? ''));
$tab = trim((string)($_POST['tab'] ?? 'rules'));
$returnUrl = trim((string)($_POST['return_url'] ?? ''));

function crmAutoRedirect(string $tab = 'rules', ?string $returnUrl = null, ?string $anchor = null): void
{
    $basePrefix = str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/actions/') ? '../' : '';
    $target = $basePrefix . 'index.php?page=automation-followup&tab=' . urlencode($tab);
    if (!empty($returnUrl)) {
        $parsed = parse_url($returnUrl);
        $path = $parsed['path'] ?? '';
        $query = !empty($parsed['query']) ? '?' . $parsed['query'] : '';
        if (str_contains($path, 'index.php') || $path === '' || str_starts_with($path, '?')) {
            if (empty($query) && str_starts_with($path, '?')) {
                $query = $path;
            }
            if (!empty($query) && str_contains($query, 'page=automation-followup')) {
                $target = $basePrefix . 'index.php' . $query;
            }
        }
    }

    if (!empty($anchor)) {
        $cleanAnchor = ltrim($anchor, '#');
        $base = explode('#', $target)[0];
        $target = $base . '#' . $cleanAnchor;
    }

    if ($basePrefix !== '') {
        header('Location: ' . $target);
    } else {
        header('Location: index.php?page=automation-followup' . substr($target, strlen('index.php?page=automation-followup')));
    }
    exit;
}

switch ($action) {
    case 'save_rule':
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $keyword = trim((string)($_POST['trigger_keyword'] ?? ''));
        $category = trim((string)($_POST['category'] ?? 'general'));
        $templateId = (int)($_POST['template_id'] ?? 0);
        $delayMinutes = max(1, (int)($_POST['delay_minutes'] ?? 10));
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        if ($templateId <= 0) {
            // Default ke template pertama yang tersedia
            $resFirstTpl = $conn->query("SELECT id FROM crm_automation_templates ORDER BY id ASC LIMIT 1");
            if ($resFirstTpl && ($rowFt = $resFirstTpl->fetch_assoc())) {
                $templateId = (int)$rowFt['id'];
            } else {
                $templateId = 1;
            }
        }

        if ($name === '' || $keyword === '') {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Nama program/label dan kata kunci pemicu wajib diisi.'];
            crmAutoRedirect('rules', $returnUrl);
        }

        if ($category === '') {
            $category = 'general';
        }

        $savedRuleId = $ruleId;
        if ($ruleId > 0) {
            $stmt = $conn->prepare("UPDATE crm_automation_rules SET name = ?, trigger_keyword = ?, category = ?, template_id = ?, delay_minutes = ?, is_active = ? WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param('sssiiii', $name, $keyword, $category, $templateId, $delayMinutes, $isActive, $ruleId);
                $stmt->execute();
                $stmt->close();
                $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Pola pemicu automasi follow-up berhasil diperbarui.'];
            }
        } else {
            $stmt = $conn->prepare("INSERT INTO crm_automation_rules (name, trigger_keyword, trigger_condition, category, template_id, delay_minutes, is_active) VALUES (?, ?, 'contains', ?, ?, ?, ?)");
            if ($stmt) {
                $stmt->bind_param('sssiii', $name, $keyword, $category, $templateId, $delayMinutes, $isActive);
                $stmt->execute();
                $savedRuleId = (int)$conn->insert_id;
                $stmt->close();
                $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Pola pemicu automasi baru berhasil ditambahkan.'];
            }
        }
        $anchor = $savedRuleId > 0 ? "row-rule-{$savedRuleId}" : null;
        crmAutoRedirect('rules', $returnUrl, $anchor);
        break;

    case 'delete_rule':
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        if ($ruleId > 0) {
            $stmt = $conn->prepare("DELETE FROM crm_automation_rules WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param('i', $ruleId);
                $stmt->execute();
                $stmt->close();
                $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Pola pemicu berhasil dihapus.'];
            }
        }
        crmAutoRedirect('rules', $returnUrl);
        break;

    case 'toggle_rule':
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        if ($ruleId > 0) {
            $stmt = $conn->prepare("UPDATE crm_automation_rules SET is_active = (1 - is_active) WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param('i', $ruleId);
                $stmt->execute();
                $stmt->close();
                $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Status aktif pola pemicu berhasil diubah.'];
            }
        }
        crmAutoRedirect('rules', $returnUrl, $ruleId > 0 ? "row-rule-{$ruleId}" : null);
        break;

    case 'save_template':
        $templateId = (int)($_POST['template_id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $content = trim((string)($_POST['content'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));

        if ($name === '' || $content === '') {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Nama dan konten template wajib diisi.'];
            crmAutoRedirect('templates', $returnUrl);
        }

        $savedTplId = $templateId;
        if ($templateId > 0) {
            $stmt = $conn->prepare("UPDATE crm_automation_templates SET name = ?, content = ?, description = ? WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param('sssi', $name, $content, $description, $templateId);
                $stmt->execute();
                $stmt->close();
                $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Template follow-up berhasil diperbarui.'];
            }
        } else {
            $stmt = $conn->prepare("INSERT INTO crm_automation_templates (name, content, description) VALUES (?, ?, ?)");
            if ($stmt) {
                $stmt->bind_param('sss', $name, $content, $description);
                $stmt->execute();
                $savedTplId = (int)$conn->insert_id;
                $stmt->close();
                $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Template follow-up baru berhasil disimpan.'];
            }
        }
        $anchor = $savedTplId > 0 ? "row-tpl-{$savedTplId}" : null;
        crmAutoRedirect('templates', $returnUrl, $anchor);
        break;

    case 'delete_template':
        $templateId = (int)($_POST['template_id'] ?? 0);
        if ($templateId > 0) {
            // Cek apakah template sedang digunakan di rules
            $check = $conn->prepare("SELECT id FROM crm_automation_rules WHERE template_id = ? LIMIT 1");
            if ($check) {
                $check->bind_param('i', $templateId);
                $check->execute();
                $inUse = $check->get_result()->num_rows > 0;
                $check->close();

                if ($inUse) {
                    $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Template tidak dapat dihapus karena masih digunakan dalam aturan aktif.'];
                    crmAutoRedirect('templates', $returnUrl, "row-tpl-{$templateId}");
                }
            }

            $stmt = $conn->prepare("DELETE FROM crm_automation_templates WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param('i', $templateId);
                $stmt->execute();
                $stmt->close();
                $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Template follow-up berhasil dihapus.'];
            }
        }
        crmAutoRedirect('templates', $returnUrl);
        break;

    case 'cancel_queue':
        $queueId = (int)($_POST['queue_id'] ?? 0);
        if ($queueId > 0) {
            crmAutomationCancelQueueItem($conn, $queueId, 'cancelled_manual');
            $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Antrean berhasil dibatalkan secara manual.'];
        }
        crmAutoRedirect('queue', $returnUrl, $queueId > 0 ? "row-queue-{$queueId}" : null);
        break;

    case 'queue_prospect':
        $nowa = trim((string)($_POST['nowa'] ?? ''));
        $nama = trim((string)($_POST['nama'] ?? ''));
        if (in_array(strtolower($nama), ['kak', 'unknown', 'tanpa nama', 'null', 'calon peserta', 'peserta'], true)) {
            $nama = null;
        }
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        $templateId = (int)($_POST['template_id'] ?? 0);
        $delayMinutes = max(0, (int)($_POST['delay_minutes'] ?? 0));
        $prospectAnchor = $nowa !== '' ? 'row-p-' . preg_replace('/\D/', '', $nowa) : null;

        if ($nowa === '') {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Nomor WhatsApp tidak valid.'];
            crmAutoRedirect('prospects', $returnUrl);
        }

        if (crmAutomationIsOperationalNumber($nowa)) {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => "Nomor {$nowa} adalah nomor operasional internal Jawwada, tidak dapat dimasukkan ke antrean follow-up."];
            crmAutoRedirect('prospects', $returnUrl, $prospectAnchor);
        }

        if (crmAutomationHasReceivedPayment($conn, $nowa)) {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Kontak ini sudah menerima pesan payment Finance, tidak dapat dimasukkan antrean.'];
            crmAutoRedirect('prospects', $returnUrl, $prospectAnchor);
        }

        $queueId = crmAutomationRegisterQueue($conn, $nowa, $nama, $ruleId, $delayMinutes, true, $templateId);
        if ($queueId > 0) {
            $_SESSION['crm_flash'] = ['type' => 'success', 'message' => "Kontak {$nowa} berhasil dijadwalkan ke antrean follow-up."];
        } else {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Gagal menjadwalkan kontak (nomor diblokir atau tidak valid).'];
        }
        crmAutoRedirect('prospects', $returnUrl, $prospectAnchor);
        break;

    case 'schedule_sequence':
    case 'queue_sequence':
        $nowa = trim((string)($_POST['nowa'] ?? ''));
        $nama = trim((string)($_POST['nama'] ?? ''));
        if (in_array(strtolower($nama), ['kak', 'unknown', 'tanpa nama', 'null', 'calon peserta', 'peserta'], true)) {
            $nama = null;
        }
        $templateId = (int)($_POST['template_id'] ?? 0);
        $startStep = max(1, min(6, (int)($_POST['start_step'] ?? 1)));
        $prospectAnchor = $nowa !== '' ? 'row-p-' . preg_replace('/\D/', '', $nowa) : null;

        if ($nowa === '') {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Nomor WhatsApp tidak valid.'];
            crmAutoRedirect('prospects', $returnUrl);
        }

        if (crmAutomationIsOperationalNumber($nowa)) {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => "Nomor {$nowa} adalah nomor operasional internal Jawwada, tidak dapat dijadwalkan follow-up."];
            crmAutoRedirect('prospects', $returnUrl, $prospectAnchor);
        }

        if (crmAutomationHasReceivedPayment($conn, $nowa)) {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Kontak ini sudah menerima pesan payment Finance / terdaftar sebagai peserta, tidak dapat dimasukkan alur follow-up.'];
            crmAutoRedirect('prospects', $returnUrl, $prospectAnchor);
        }

        $workflowType = trim((string)($_POST['workflow_type'] ?? 'standard'));

        if ($workflowType === 'closing_today') {
            $closingOption = trim((string)($_POST['closing_option'] ?? 'all'));
            $customTime = trim((string)($_POST['custom_time'] ?? ''));
            $customStep = max(1, min(3, (int)($_POST['custom_step'] ?? 1)));
            $res = crmAutomationScheduleClosingSequence($conn, $nowa, $nama, $closingOption, $customTime, $customStep, 'manual_closing');
        } else {
            $keyword = trim((string)($_POST['keyword'] ?? ''));
            if ($keyword === '') {
                $keyword = 'Bismillah, kak mau tanya detail program Tahfidz Private Online Jawwada';
            }
            $res = crmAutomationScheduleSequence($conn, $nowa, $nama, $templateId, $keyword, 'manual', $startStep);
        }

        if (!empty($res['success'])) {
            $_SESSION['crm_flash'] = ['type' => 'success', 'message' => $res['message']];
        } else {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Gagal menjadwalkan alur: ' . ($res['message'] ?? 'Nomor diblokir atau aturan belum tersedia.')];
        }
        crmAutoRedirect('prospects', $returnUrl, $prospectAnchor);
        break;

    case 'stop_prospect':
        $nowa = trim((string)($_POST['nowa'] ?? ''));
        $prospectAnchor = $nowa !== '' ? 'row-p-' . preg_replace('/\D/', '', $nowa) : null;
        if ($nowa === '') {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Nomor WhatsApp tidak valid.'];
            crmAutoRedirect('prospects', $returnUrl);
        }

        $cancelledCount = crmAutomationCancelAllPendingForContact($conn, $nowa, 'cancelled_manual');
        $_SESSION['crm_flash'] = ['type' => 'success', 'message' => "Follow-up kontak {$nowa} berhasil dihentikan ({$cancelledCount} antrean dibatalkan)."];
        crmAutoRedirect('prospects', $returnUrl, $prospectAnchor);
        break;

    case 'send_prospect_now':
        $nowa = trim((string)($_POST['nowa'] ?? ''));
        $nama = trim((string)($_POST['nama'] ?? ''));
        if (in_array(strtolower($nama), ['kak', 'unknown', 'tanpa nama', 'null', 'calon peserta', 'peserta'], true)) {
            $nama = null;
        }
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        $templateId = (int)($_POST['template_id'] ?? 0);
        $prospectAnchor = $nowa !== '' ? 'row-p-' . preg_replace('/\D/', '', $nowa) : null;

        if ($nowa === '') {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Nomor WhatsApp tidak valid.'];
            crmAutoRedirect('prospects', $returnUrl);
        }

        if (crmAutomationIsOperationalNumber($nowa)) {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => "Nomor {$nowa} adalah nomor operasional internal Jawwada, tidak dapat dikirim follow-up."];
            crmAutoRedirect('prospects', $returnUrl, $prospectAnchor);
        }

        if (crmAutomationHasReceivedPayment($conn, $nowa)) {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Kontak ini sudah menerima pesan payment Finance.'];
            crmAutoRedirect('prospects', $returnUrl, $prospectAnchor);
        }

        $queueId = crmAutomationRegisterQueue($conn, $nowa, $nama, $ruleId, 0, true, $templateId);
        if ($queueId > 0) {
            [$apiUrl, $apiToken] = crmAutomationGetApiCredentials();
            $res = crmAutomationDispatchSingle($conn, $queueId, $apiUrl, $apiToken);
            if ($res['status'] === 'sent') {
                $_SESSION['crm_flash'] = ['type' => 'success', 'message' => "Pesan follow-up berhasil langsung dikirim ke {$nowa}."];
            } else {
                $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Pengiriman gagal: ' . ($res['reason'] ?? '')];
            }
        } else {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Gagal membuat antrean untuk kontak (nomor diblokir atau nomor operasional).'];
        }
        crmAutoRedirect('prospects', $returnUrl, $prospectAnchor);
        break;

    case 'toggle_finance_status':
    case 'set_finance_status':
        $nowa = trim((string)($_POST['nowa'] ?? ''));
        $targetStatus = trim((string)($_POST['status'] ?? 'paid'));
        $prospectAnchor = $nowa !== '' ? 'row-p-' . preg_replace('/\D/', '', $nowa) : null;

        if ($nowa === '') {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Nomor WhatsApp tidak valid.'];
            crmAutoRedirect('prospects', $returnUrl);
        }

        if ($targetStatus !== 'unpaid') {
            $targetStatus = 'paid';
        }

        $ok = crmAutomationSetFinanceStatus($conn, $nowa, $targetStatus);
        if ($ok) {
            $label = ($targetStatus === 'paid') ? 'Sudah Diisi Finance' : 'Belum Diisi Finance';
            $_SESSION['crm_flash'] = ['type' => 'success', 'message' => "Status finance kontak {$nowa} berhasil diubah menjadi: {$label}."];
        } else {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Gagal mengubah status finance kontak.'];
        }

        crmAutoRedirect('prospects', $returnUrl, $prospectAnchor);
        break;

    case 'send_now':
        $queueId = (int)($_POST['queue_id'] ?? 0);
        if ($queueId > 0) {
            [$apiUrl, $apiToken] = crmAutomationGetApiCredentials();
            $res = crmAutomationDispatchSingle($conn, $queueId, $apiUrl, $apiToken);
            if ($res['status'] === 'sent') {
                $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Pesan follow-up otomatis berhasil dikirimkan ke kontak.'];
            } elseif ($res['status'] === 'cancelled') {
                $_SESSION['crm_flash'] = ['type' => 'info', 'message' => 'Pengiriman dibatalkan otomatis karena: ' . ($res['reason'] ?? 'kondisi henti terpenuhi')];
            } else {
                $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Pengiriman gagal: ' . ($res['reason'] ?? 'terjadi kendala jaringan/API.')];
            }
        }
        crmAutoRedirect('queue', $returnUrl, $queueId > 0 ? "row-queue-{$queueId}" : null);
        break;

    case 'clean_duplicate_queues':
        // 1. Batalkan semua antrean pending yang memuat template minat spesifik
        $conn->query("
            UPDATE crm_automation_queue q
            LEFT JOIN crm_automation_rules r ON r.id = q.rule_id
            LEFT JOIN crm_automation_templates t ON t.id = q.template_id
            SET q.status = 'cancelled_duplicate_specific',
                q.error_message = 'Dibatalkan: hanya Follow Up 1 General yang dijalankan dalam alur sequence'
            WHERE q.status = 'pending'
              AND (
                r.name LIKE '%Cilik%' OR r.name LIKE '%Pemula%' OR r.name LIKE '%Lanjutan%'
                OR t.name LIKE '%Cilik%' OR t.name LIKE '%Pemula%' OR t.name LIKE '%Lanjutan%'
              )
        ");

        // 2. Batalkan antrean pending yang bentrok pada jam dan menit yang sama
        $conn->query("
            UPDATE crm_automation_queue q
            JOIN (
                SELECT MIN(id) AS keep_id, nowa, DATE_FORMAT(scheduled_at, '%Y-%m-%d %H:%i') AS sched_slot
                FROM crm_automation_queue
                WHERE status = 'pending'
                GROUP BY nowa, DATE_FORMAT(scheduled_at, '%Y-%m-%d %H:%i')
                HAVING COUNT(*) > 1
            ) dup ON dup.nowa = q.nowa 
                 AND DATE_FORMAT(q.scheduled_at, '%Y-%m-%d %H:%i') = dup.sched_slot 
                 AND q.id > dup.keep_id
            SET q.status = 'cancelled_same_time_dup',
                q.error_message = 'Dibatalkan otomatis: jadwal bentrok/bersamaan dengan antrean lain'
            WHERE q.status = 'pending'
        ");

        $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Pembersihan selesai: antrean spesifik dan antrean yang bentrok pada jam yang sama berhasil dibatalkan.'];
        crmAutoRedirect('queue', $returnUrl);
        break;

    case 'save_google_contact':
        require_once __DIR__ . '/../config/google-contacts.php';
        require_once __DIR__ . '/../lib/google-contacts-client.php';

        $nowa = trim((string)($_POST['nowa'] ?? ''));
        $nama = trim((string)($_POST['nama'] ?? ''));
        $customLabel = trim((string)($_POST['custom_label'] ?? ''));
        $labelMode = trim((string)($_POST['label_mode'] ?? ''));
        if (!in_array($labelMode, ['default', 'wa', 'wa_default', 'custom'], true)) {
            $labelMode = $customLabel !== '' ? 'custom' : 'default';
        }
        if ($nowa === '') {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Nomor WhatsApp pendaftar tidak boleh kosong.'];
            crmAutoRedirect('prospects', $returnUrl);
        }

        try {
            crmContactSyncEnsureTables($conn);
            // Simpan manual tetap jalan walau toggle auto-save dimatikan.
            $manualCfg = crmContactSyncGetConfig($conn);
            $manualCfg['enabled'] = 1;

            $enq = crmContactSyncEnqueue($conn, $nowa, $nama !== '' ? $nama : null, 'automation_followup');
            $enqStatus = (string)($enq['status'] ?? 'error');
            $syncId = (int)($enq['id'] ?? 0);
            if (!in_array($enqStatus, ['queued', 'already_queued'], true) || $syncId <= 0) {
                $reason = $enqStatus === 'invalid_phone'
                    ? 'nomor WhatsApp tidak valid (' . $nowa . ')'
                    : (string)($enq['error'] ?? 'gagal membuat antrean kontak');
                $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Kontak tidak dapat disimpan: ' . $reason];
                crmAutoRedirect('prospects', $returnUrl);
            }

            // Label default selalu dari nomor urut asli kontak ini (mis. P7 DES/26), bukan tebakan browser.
            $defaultLabel = crmContactSyncFormatLabel((int)($enq['seq_no'] ?? 0), (string)($enq['period_key'] ?? ''));
            $newLabel = crmContactSyncComposeLabel($labelMode, $nama, $defaultLabel, $customLabel);
            if ($newLabel === '') {
                $newLabel = $defaultLabel;
            }

            $prevLabel = (string)($enq['contact_label'] ?? '');
            $prevStatus = (string)($enq['sync_status'] ?? 'pending');
            $alreadyInGoogle = in_array($prevStatus, ['synced', 'already_exists'], true);
            $displayName = $newLabel;

            if ($alreadyInGoogle && $prevLabel === $newLabel) {
                $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Kontak sudah tersimpan di Google Contacts sebagai "' . $displayName . '".'];
                crmAutoRedirect('prospects', $returnUrl);
            }

            if ($manualCfg['bridge_url'] === '' || $manualCfg['bridge_secret'] === '') {
                $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Bridge Google Contacts belum dikonfigurasi. Isi URL dan Secret di More -> Google Contacts dulu.'];
                crmAutoRedirect('prospects', $returnUrl);
            }

            // Tandai sebagai simpan manual dan antrekan ulang dari awal (hitungan percobaan direset).
            $stmtLbl = $conn->prepare(
                "UPDATE crm_google_contacts
                 SET contact_label = ?, push_name = COALESCE(NULLIF(?, ''), push_name), source = 'automation_followup',
                     status = 'pending', attempts = 0, last_error = NULL, next_retry_at = NULL, updated_at = NOW()
                 WHERE id = ?"
            );
            if (!$stmtLbl) {
                throw new RuntimeException('Gagal menyiapkan pembaruan label kontak');
            }
            $stmtLbl->bind_param('ssi', $newLabel, $nama, $syncId);
            $stmtLbl->execute();
            $stmtLbl->close();

            $disp = crmContactSyncDispatchRow($conn, [
                'id' => $syncId,
                'nowa' => (string)($enq['nowa'] ?? ''),
                'contact_label' => $newLabel,
                'push_name' => $nama,
                'source' => 'automation_followup',
                'status' => 'pending',
                'attempts' => 0,
            ], $manualCfg);

            if (!empty($disp['ok'])) {
                $oldBridgeNoRename = ($disp['bridge_status'] ?? '') === 'already_exists'
                    && (int)($disp['bridge_version'] ?? 1) < 2;
                if ($oldBridgeNoRename) {
                    $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Nomor ini sudah ada di Google Contacts. Label di CRM diset "' . $displayName
                        . '", tetapi nama di Google belum ikut berubah karena skrip bridge masih versi lama (perbarui di More -> Google Contacts).'];
                } else {
                    $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Kontak "' . $displayName . '" berhasil disimpan ke Google Contacts.'];
                }
            } else {
                $syncErr = (string)($disp['error'] ?? '');
                $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Kontak "' . $displayName . '" masuk antrean dan akan dicoba ulang otomatis, namun sinkronisasi ke Google Contacts belum berhasil'
                    . ($syncErr !== '' ? ': ' . $syncErr : '. Cek konfigurasi di More -> Google Contacts.')];
            }
        } catch (\Throwable $e) {
            $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Gagal menyimpan kontak: ' . $e->getMessage()];
        }
        crmAutoRedirect('prospects', $returnUrl);
        break;

    case 'save_sleep_settings':
        $enabled = isset($_POST['sleep_hours_enabled']) ? '1' : '0';
        $start = trim((string)($_POST['sleep_start'] ?? '21:30'));
        $end = trim((string)($_POST['sleep_end'] ?? '07:30'));

        $stmtMeta = $conn->prepare("INSERT INTO crm_automation_meta (meta_key, meta_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)");
        if ($stmtMeta) {
            $k1 = 'sleep_hours_enabled'; $stmtMeta->bind_param('ss', $k1, $enabled); $stmtMeta->execute();
            $k2 = 'sleep_start'; $stmtMeta->bind_param('ss', $k2, $start); $stmtMeta->execute();
            $k3 = 'sleep_end'; $stmtMeta->bind_param('ss', $k3, $end); $stmtMeta->execute();
            $stmtMeta->close();
        }
        $_SESSION['crm_flash'] = ['type' => 'success', 'message' => 'Pengaturan jam istirahat malam berhasil disimpan.'];
        crmAutoRedirect($tab, $returnUrl);
        break;

    default:
        crmAutoRedirect('rules', $returnUrl);
        break;
}
