<?php
declare(strict_types=1);

/**
 * AJAX halaman Peserta Baru. Dipanggil dari index.php setelah bootstrap
 * (sesi + login sudah divalidasi di sana).
 *
 *   POST index.php?page=peserta-baru&ajax_action=save_contact
 *        csrf, wa, name
 */

require_once __DIR__ . '/../config/google-contacts.php';
require_once __DIR__ . '/../lib/google-contacts-client.php';
require_once __DIR__ . '/../lib/peserta-baru.php';

header('Content-Type: application/json; charset=utf-8');

$pbJson = static function (array $data, int $code = 200): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if (empty($_SESSION['logged_in'])) {
    $pbJson(['status' => 'error', 'message' => 'Sesi berakhir. Muat ulang halaman.'], 401);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $pbJson(['status' => 'error', 'message' => 'Metode tidak diizinkan.'], 405);
}

if (!crmVerifyCsrf((string)($_POST['csrf'] ?? ''))) {
    $pbJson(['status' => 'error', 'message' => 'Sesi CSRF tidak valid. Muat ulang halaman.'], 403);
}

if ((string)($_GET['ajax_action'] ?? '') !== 'save_contact') {
    $pbJson(['status' => 'error', 'message' => 'Aksi tidak dikenal.'], 400);
}

$wa = crmPbNormalizePhone((string)($_POST['wa'] ?? ''));
$name = crmPbCollapse((string)($_POST['name'] ?? ''));
if (mb_strlen($name) > 120) {
    $name = rtrim(mb_substr($name, 0, 120));
}

if ($wa === '') {
    $pbJson(['status' => 'error', 'message' => 'Nomor WhatsApp tidak valid.'], 422);
}
if ($name === '') {
    $pbJson(['status' => 'error', 'message' => 'Nama kontak kosong.'], 422);
}

@set_time_limit(60);

try {
    $config = crmContactSyncGetConfig($conn);
} catch (Throwable $e) {
    $pbJson(['status' => 'error', 'message' => 'Konfigurasi Google Contacts tidak terbaca.'], 500);
}

$bridgeUrl = trim((string)($config['bridge_url'] ?? ''));
$bridgeSecret = trim((string)($config['bridge_secret'] ?? ''));
if ($bridgeUrl === '' || $bridgeSecret === '') {
    $pbJson([
        'status' => 'error',
        'message' => 'Bridge Google Contacts belum diatur. Isi dulu di menu More → Google Contacts.',
    ], 409);
}

try {
    $res = crmContactSyncCallBridge($bridgeUrl, $bridgeSecret, 'upsert_contact', [
        'phonePlus' => crmContactSyncFormatPhonePlus($wa),
        'nowa' => $wa,
        'label' => $name,
        'note' => 'Peserta baru (antrean belum ada kelas)',
        'groupName' => CRM_PB_CONTACT_GROUP,
        // Kalau nomor sudah ada di Google Contacts, namanya diperbarui mengikuti nama ini.
        'forceLabel' => true,
    ], 40);
} catch (Throwable $e) {
    $pbJson(['status' => 'error', 'message' => 'Gagal menghubungi bridge: ' . crmContactSyncTruncateDiagnostic($e->getMessage())], 502);
}

if (empty($res['ok'])) {
    $pbJson(['status' => 'error', 'message' => (string)($res['error'] ?? 'Bridge gagal tanpa pesan.')], 502);
}

$bridgeStatus = (string)($res['status'] ?? 'ok');
$labels = [
    'created' => 'Tersimpan sebagai kontak baru',
    'updated' => 'Sudah ada, nama diperbarui',
    'already_exists' => 'Sudah ada dengan nama yang sama',
];
$message = $labels[$bridgeStatus] ?? 'Tersimpan';
if ((int)($res['bridge_version'] ?? 1) < 2) {
    $message .= ' (skrip bridge versi lama: nama kontak yang sudah ada tidak bisa diubah, salin ulang kode bridge terbaru)';
}

$pbJson(['status' => 'success', 'result' => $bridgeStatus, 'message' => $message]);
