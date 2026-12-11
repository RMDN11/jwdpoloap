<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/google-contacts.php';
require_once __DIR__ . '/../lib/google-contacts-client.php';

try {
    if (!crmContactSyncEnsureTables($conn)) {
        $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Gagal menyiapkan tabel Google Contacts.'];
        header('Location: index.php?page=google-contacts');
        exit;
    }

$isExportGet = ($_SERVER['REQUEST_METHOD'] === 'GET' && (string)($_GET['export'] ?? '') === 'vcf');
$action = $isExportGet ? 'export_vcf' : (string)($_POST['gc_action'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!crmVerifyCsrf((string)($_POST['csrf_token'] ?? ''))) {
        $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Sesi CSRF tidak valid. Silakan muat ulang halaman.'];
        header('Location: index.php?page=google-contacts');
        exit;
    }
}

if ($action === 'export_vcf') {
    $statusFilter = (string)($_GET['status'] ?? $_POST['status'] ?? 'all');
    if (!isset(crmContactSyncStatusGroups()[$statusFilter])) {
        $statusFilter = 'all';
    }

    // Ekspor mengikuti log: hanya prospek pendaftaran.
    $rows = crmContactSyncFetchProspectRows($conn, $statusFilter, 2000)['rows'];

    $vcf = crmContactSyncBuildVcard($rows);
    $filename = 'crm-contacts-' . date('Y-m-d') . '.vcf';
    header('Content-Type: text/vcard; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($vcf));
    echo $vcf;
    exit;
}

if ($action === 'save_config') {
    $enabled = isset($_POST['enabled']) ? 1 : 0;
    $bridgeUrl = trim((string)($_POST['bridge_url'] ?? ''));
    $bridgeSecret = trim((string)($_POST['bridge_secret'] ?? ''));

    $ok = crmContactSyncSaveConfig($conn, [
        'enabled' => $enabled,
        'bridge_url' => $bridgeUrl,
        'bridge_secret' => $bridgeSecret,
    ]);
    $_SESSION['crm_flash'] = $ok
        ? ['type' => 'success', 'message' => 'Konfigurasi Google Contacts berhasil disimpan.']
        : ['type' => 'error', 'message' => 'Gagal menyimpan konfigurasi Google Contacts.'];
} elseif ($action === 'test_connection') {
    $result = crmContactSyncTestConnection($conn);
    $_SESSION['crm_flash'] = !empty($result['ok'])
        ? ['type' => 'success', 'message' => 'Koneksi Bridge berhasil: ' . (string)($result['status'] ?? 'OK')
            . ((int)($result['bridge_version'] ?? 1) < 2 ? ' (skrip bridge versi lama, salin ulang kode terbaru agar nama kontak bisa diperbarui).' : '')]
        : ['type' => 'error', 'message' => 'Koneksi Bridge gagal: ' . (string)($result['error'] ?? 'Unknown error')];
} elseif ($action === 'retry_one') {
    $id = (int)($_POST['sync_id'] ?? 0);
    if ($id > 0) {
        $proc = crmContactSyncRetryById($conn, $id);
        $_SESSION['crm_flash'] = !empty($proc['ok'])
            ? ['type' => 'success', 'message' => 'Retry berhasil: kontak tersinkronisasi.']
            : ['type' => 'error', 'message' => 'Retry gagal: ' . (string)($proc['error'] ?? 'Unknown error')];
    } else {
        $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'ID kontak tidak valid.'];
    }
} elseif ($action === 'retry_failed') {
    // Reset hanya baris gagal milik prospek pendaftaran, termasuk hitungan percobaannya,
    // supaya tidak tertahan di batas 5 percobaan.
    $failedRows = crmContactSyncFetchProspectRows($conn, 'failed', 2000)['rows'];
    $failedIds = array_values(array_filter(array_map(static fn(array $r): int => (int)($r['id'] ?? 0), $failedRows)));
    if ($failedIds !== []) {
        $conn->query(
            "UPDATE crm_google_contacts
             SET status = 'pending', attempts = 0, last_error = NULL, next_retry_at = NULL, updated_at = NOW()
             WHERE status = 'failed' AND id IN (" . implode(',', $failedIds) . ')'
        );
    }
    $proc = crmContactSyncProcessPendingQueue($conn, 25);
    $synced = (int)($proc['synced'] ?? 0) + (int)($proc['already_exists'] ?? 0);
    $left = max(0, count($failedIds) - (int)($proc['processed'] ?? 0));
    if (isset($proc['skipped']) && $proc['skipped'] !== 'time_budget') {
        $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Retry belum berjalan: '
            . ($proc['skipped'] === 'lock_busy' ? 'proses sinkronisasi lain sedang berjalan, coba lagi sebentar.' : 'auto-save nonaktif atau bridge belum dikonfigurasi.')];
    } else {
        $_SESSION['crm_flash'] = ['type' => ($proc['failed'] ?? 0) > 0 ? 'error' : 'success', 'message' => sprintf(
            'Retry selesai: %d tersimpan, %d gagal%s.',
            $synced,
            (int)($proc['failed'] ?? 0),
            $left > 0 ? ", {$left} sisanya dilanjutkan otomatis oleh cron" : ''
        )];
    }
} elseif ($action === 'backfill') {
    $limit = max(1, min(500, (int)($_POST['limit'] ?? 100)));
    // Backfill hanya untuk prospek pendaftaran (nomor yang punya antrean Automation Follow Up).
    $bf = crmContactSyncBackfillBatch($conn, $limit, 0, crmContactSyncProspectNumberSet($conn) ?? []);
    $proc = crmContactSyncProcessPendingQueue($conn, 25);
    $_SESSION['crm_flash'] = ['type' => 'success', 'message' => sprintf(
        'Backfill prospek selesai: %d diantrekan, %d dilewati. Sync batch: %d tersimpan, %d gagal.',
        $bf['queued'] ?? 0,
        $bf['skipped'] ?? 0,
        (int)($proc['synced'] ?? 0) + (int)($proc['already_exists'] ?? 0),
        $proc['failed'] ?? 0
    )];
}
} catch (\Throwable $e) {
    $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Error: ' . $e->getMessage()];
}

header('Location: index.php?page=google-contacts');
exit;
