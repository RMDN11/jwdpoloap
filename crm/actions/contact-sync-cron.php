<?php
declare(strict_types=1);

// Skrip runner cron sinkronisasi kontak Google Contacts
// Dapat dijalankan melalui CLI crontab cPanel:
//   php /path/to/crm/actions/contact-sync-cron.php
// Atau via URL cPanel dengan token:
//   curl https://domain.com/crm/actions/contact-sync-cron.php?cron_token=jwd_auto_cron

$isCli = (php_sapi_name() === 'cli');
$cronToken = (string)($_GET['cron_token'] ?? '');

$expectedToken = defined('CRM_CRON_TOKEN') ? CRM_CRON_TOKEN : 'jwd_auto_cron';

if (!$isCli && $cronToken !== $expectedToken) {
    http_response_code(403);
    exit('Akses cron ditolak. Token tidak valid.');
}

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../config/google-contacts.php';
require_once __DIR__ . '/../lib/google-contacts-client.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    exit('Koneksi basis data tidak tersedia.');
}

date_default_timezone_set('Asia/Jakarta');

$summary = crmContactSyncProcessPendingQueue($conn);

$now = date('Y-m-d H:i:s');
$skippedSuffix = isset($summary['skipped']) ? ' (Skipped: ' . $summary['skipped'] . ')' : '';
$output = sprintf(
    "[CRM_CONTACT_SYNC] %s - Processed: %d, Synced: %d, AlreadyExists: %d, Failed: %d%s\n",
    $now,
    (int)($summary['processed'] ?? 0),
    (int)($summary['synced'] ?? 0),
    (int)($summary['already_exists'] ?? 0),
    (int)($summary['failed'] ?? 0),
    $skippedSuffix
);

if ($isCli) {
    echo $output;
} else {
    header('Content-Type: text/plain; charset=utf-8');
    echo $output;
}
