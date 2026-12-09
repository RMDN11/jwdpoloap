<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/google-contacts.php';
require_once __DIR__ . '/../lib/google-contacts-client.php';

try {
    if (!crmGoogleContactsEnsureSchema($conn)) {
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
    $allowedStatuses = ['all', 'pending', 'processing', 'synced', 'failed', 'skipped'];
    if (!in_array($statusFilter, $allowedStatuses, true)) {
        $statusFilter = 'all';
    }

    $sql = "SELECT * FROM crm_contact_sync";
    if ($statusFilter !== 'all') {
        $sql .= " WHERE sync_status = '" . $conn->real_escape_string($statusFilter) . "'";
    }
    $sql .= " ORDER BY id DESC LIMIT 2000";

    $rows = [];
    $res = $conn->query($sql);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    }

    $vcf = crmGoogleContactsBuildVCard($rows);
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

    $ok = crmGoogleContactsSaveConfig($conn, $enabled, $bridgeUrl, $bridgeSecret);
    $_SESSION['crm_flash'] = $ok
        ? ['type' => 'success', 'message' => 'Konfigurasi Google Contacts berhasil disimpan.']
        : ['type' => 'error', 'message' => 'Gagal menyimpan konfigurasi Google Contacts.'];
} elseif ($action === 'test_connection') {
    $result = crmGoogleContactsTestConnection($conn);
    $_SESSION['crm_flash'] = !empty($result['ok'])
        ? ['type' => 'success', 'message' => 'Koneksi Bridge berhasil: ' . (string)($result['message'] ?? 'OK')]
        : ['type' => 'error', 'message' => 'Koneksi Bridge gagal: ' . (string)($result['error'] ?? 'Unknown error')];
} elseif ($action === 'retry_one') {
    $id = (int)($_POST['sync_id'] ?? 0);
    if ($id > 0) {
        $stmt = $conn->prepare("UPDATE crm_contact_sync SET sync_status = 'pending', last_error = NULL WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
        }
        $proc = crmGoogleContactsProcessPending($conn, 1);
        $_SESSION['crm_flash'] = ['type' => 'success', 'message' => sprintf('Retry diproses: %d synced, %d failed.', $proc['synced'] ?? 0, $proc['failed'] ?? 0)];
    } else {
        $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'ID kontak tidak valid.'];
    }
} elseif ($action === 'retry_failed') {
    $conn->query("UPDATE crm_contact_sync SET sync_status = 'pending', last_error = NULL WHERE sync_status = 'failed'");
    $proc = crmGoogleContactsProcessPending($conn, 25);
    $_SESSION['crm_flash'] = ['type' => 'success', 'message' => sprintf('Retry failed selesai: %d synced, %d failed.', $proc['synced'] ?? 0, $proc['failed'] ?? 0)];
} elseif ($action === 'backfill') {
    $limit = max(1, min(500, (int)($_POST['limit'] ?? 100)));
    $bf = crmGoogleContactsBackfill($conn, $limit);
    $proc = crmGoogleContactsProcessPending($conn, 25);
    $_SESSION['crm_flash'] = ['type' => 'success', 'message' => sprintf(
        'Backfill selesai: %d diantrekan, %d dilewati. Sync batch: %d synced, %d failed.',
        $bf['enqueued'] ?? 0,
        $bf['skipped'] ?? 0,
        $proc['synced'] ?? 0,
        $proc['failed'] ?? 0
    )];
}
} catch (\Throwable $e) {
    $_SESSION['crm_flash'] = ['type' => 'error', 'message' => 'Error: ' . $e->getMessage()];
}

header('Location: index.php?page=google-contacts');
exit;
