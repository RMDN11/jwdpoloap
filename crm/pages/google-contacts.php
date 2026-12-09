<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/google-contacts.php';
require_once __DIR__ . '/../lib/google-contacts-client.php';

$crmTitle = 'Google Contacts';

$cfg = ['enabled' => 0, 'bridge_url' => '', 'bridge_secret' => ''];
$counts = [
    'total' => 0,
    'synced' => 0,
    'pending' => 0,
    'failed' => 0,
    'skipped' => 0,
];
$gcLoadError = '';
try {
    crmGoogleContactsEnsureSchema($conn);
    $cfg = crmGoogleContactsGetConfig($conn);
    $countRes = $conn->query("SELECT sync_status, COUNT(*) AS cnt FROM crm_contact_sync GROUP BY sync_status");
    if ($countRes) {
        while ($row = $countRes->fetch_assoc()) {
            $st = (string)($row['sync_status'] ?? '');
            $cnt = (int)($row['cnt'] ?? 0);
            $counts['total'] += $cnt;
            if (isset($counts[$st])) {
                $counts[$st] = $cnt;
            }
        }
    }
} catch (\Throwable $e) {
    $gcLoadError = $e->getMessage();
}

$statusFilter = (string)($_GET['status'] ?? 'all');
$allowedStatuses = ['all', 'pending', 'processing', 'synced', 'failed', 'skipped'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = 'all';
}

$logs = [];
try {
    $sql = "SELECT * FROM crm_contact_sync";
    if ($statusFilter !== 'all') {
        $sql .= " WHERE sync_status = '" . $conn->real_escape_string($statusFilter) . "'";
    }
    $sql .= " ORDER BY id DESC LIMIT 100";

    $logRes = $conn->query($sql);
    if ($logRes) {
        while ($row = $logRes->fetch_assoc()) {
            $logs[] = $row;
        }
    }
} catch (\Throwable $e) {
    if ($gcLoadError === '') {
        $gcLoadError = $e->getMessage();
    }
}

$bridgeCodePath = dirname(__DIR__, 2) . '/docs/google-apps-script/crm-contacts-bridge.gs';
$bridgeCode = file_exists($bridgeCodePath) ? (string)file_get_contents($bridgeCodePath) : '';
$csrf = crmCsrfToken();
?>

<section class="page-head">
    <span class="eyebrow">Integrasi</span>
    <h1>Google Contacts Auto-Save</h1>
    <p>Simpan otomatis nomor WhatsApp baru ke Google Contacts akun <strong>hanrmdn11@gmail.com</strong> dengan label bulanan.</p>
</section>

<?php if ($gcLoadError !== ''): ?>
    <div class="crm-flash error" style="margin-bottom:14px;">
        <i class="fa-solid fa-circle-exclamation"></i>
        <span><?= htmlspecialchars($gcLoadError) ?></span>
    </div>
<?php endif; ?>

<div class="gc-grid">
    <div class="gc-stat-card"><span>Total Antrean</span><strong><?= $counts['total'] ?></strong></div>
    <div class="gc-stat-card"><span>Synced</span><strong><?= $counts['synced'] ?></strong></div>
    <div class="gc-stat-card"><span>Pending</span><strong><?= $counts['pending'] ?></strong></div>
    <div class="gc-stat-card"><span>Failed</span><strong><?= $counts['failed'] ?></strong></div>
    <div class="gc-stat-card"><span>Skipped</span><strong><?= $counts['skipped'] ?></strong></div>
</div>

<div class="gc-card">
    <h2>Konfigurasi Bridge</h2>
    <form method="post" action="index.php?page=google-contacts">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <input type="hidden" name="gc_action" value="save_config">

        <div class="gc-form-row">
            <label>
                <input type="checkbox" name="enabled" value="1" <?= !empty($cfg['enabled']) ? 'checked' : '' ?>>
                Aktifkan Auto-Save Google Contacts
            </label>
        </div>

        <div class="gc-form-row">
            <label for="bridge_url">Apps Script Web App URL</label>
            <input type="url" id="bridge_url" name="bridge_url" value="<?= htmlspecialchars((string)($cfg['bridge_url'] ?? '')) ?>" placeholder="https://script.google.com/macros/s/.../exec">
        </div>

        <div class="gc-form-row">
            <label for="bridge_secret">Bridge Secret Token</label>
            <input type="password" id="bridge_secret" name="bridge_secret" value="<?= htmlspecialchars((string)($cfg['bridge_secret'] ?? '')) ?>" placeholder="Token rahasia sesuai Script Properties">
        </div>

        <div class="gc-actions-bar">
            <button type="submit" class="gc-btn gc-btn-primary"><i class="fa-solid fa-floppy-disk"></i> Simpan Konfigurasi</button>
        </div>
    </form>

    <div class="gc-actions-bar" style="margin-top: 10px;">
        <form method="post" action="index.php?page=google-contacts" style="display:inline;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="gc_action" value="test_connection">
            <button type="submit" class="gc-btn"><i class="fa-solid fa-plug"></i> Test Koneksi</button>
        </form>

        <form method="post" action="index.php?page=google-contacts" style="display:inline;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="gc_action" value="retry_failed">
            <button type="submit" class="gc-btn"><i class="fa-solid fa-rotate-right"></i> Retry Failed</button>
        </form>

        <form method="post" action="index.php?page=google-contacts" style="display:inline-flex; gap:6px; align-items:center;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="gc_action" value="backfill">
            <input type="number" name="limit" value="100" min="1" max="500" style="width:80px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:8px;">
            <button type="submit" class="gc-btn"><i class="fa-solid fa-database"></i> Backfill Kontak Lama</button>
        </form>

        <a class="gc-btn" href="index.php?page=google-contacts&export=vcf&status=<?= urlencode($statusFilter) ?>">
            <i class="fa-solid fa-file-export"></i> Export .vcf
        </a>
    </div>
</div>

<div class="gc-card">
    <h2>Panduan Setup Google Apps Script (hanrmdn11@gmail.com)</h2>
    <ol style="margin: 0 0 12px 18px; padding: 0; font-size: 13px; line-height: 1.6;">
        <li>Login ke <strong>hanrmdn11@gmail.com</strong>, buka <em>script.google.com</em>, buat project baru, lalu tempel kode dari <code>docs/google-apps-script/crm-contacts-bridge.gs</code>.</li>
        <li>Aktifkan service <strong>People API</strong> di menu <em>Services</em>, lalu tambahkan Script Property <code>BRIDGE_SECRET</code> dengan token acak yang sama seperti di form di atas.</li>
        <li>Klik <strong>Deploy &rarr; New deployment &rarr; Web app</strong> (Execute as: <em>Me</em>, Who has access: <em>Anyone</em>), lalu salin URL Web App ke kolom <em>Apps Script Web App URL</em>.</li>
    </ol>
    <?php if ($bridgeCode !== ''): ?>
        <details>
            <summary style="cursor:pointer; font-size:13px; font-weight:600;">Lihat Kode crm-contacts-bridge.gs</summary>
            <pre class="gc-code-box"><?= htmlspecialchars($bridgeCode) ?></pre>
        </details>
    <?php endif; ?>
</div>

<div class="gc-card">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
        <h2 style="margin:0;">Log Sinkronisasi Kontak</h2>
        <div class="gc-actions-bar">
            <?php foreach ($allowedStatuses as $st): ?>
                <a class="gc-btn <?= $statusFilter === $st ? 'gc-btn-primary' : '' ?>" href="index.php?page=google-contacts&status=<?= urlencode($st) ?>">
                    <?= htmlspecialchars(ucfirst($st)) ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="gc-table-wrap">
        <table class="gc-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Nama / Label</th>
                    <th>Nomor</th>
                    <th>Status</th>
                    <th>Error</th>
                    <th>Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr><td colspan="6" style="color:#64748b;">Belum ada data sinkronisasi.</td></tr>
                <?php else: ?>
                    <?php foreach ($logs as $row): ?>
                        <?php $st = (string)($row['sync_status'] ?? 'pending'); ?>
                        <tr>
                            <td>#<?= (int)$row['id'] ?></td>
                            <td>
                                <strong><?= htmlspecialchars((string)($row['contact_name'] ?? '')) ?></strong><br>
                                <small style="color:#64748b;"><?= htmlspecialchars((string)($row['label_name'] ?? '')) ?></small>
                            </td>
                            <td><?= htmlspecialchars((string)($row['phone_e164'] ?? '')) ?></td>
                            <td><span class="gc-badge gc-badge-<?= htmlspecialchars($st) ?>"><?= htmlspecialchars($st) ?></span></td>
                            <td style="max-width:240px; word-break:break-word; color:#991b1b;"><?= htmlspecialchars((string)($row['last_error'] ?? '')) ?></td>
                            <td>
                                <?php if (in_array($st, ['failed', 'pending'], true)): ?>
                                    <form method="post" action="index.php?page=google-contacts" style="display:inline;">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                                        <input type="hidden" name="gc_action" value="retry_one">
                                        <input type="hidden" name="sync_id" value="<?= (int)$row['id'] ?>">
                                        <button type="submit" class="gc-btn">Retry</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
