<?php
declare(strict_types=1);

foreach ([
    __DIR__ . '/chat-routing.php',
    __DIR__ . '/chat-directory.php',
    __DIR__ . '/automation-followup.php',
] as $gcDepFile) {
    if (is_file($gcDepFile)) {
        require_once $gcDepFile;
    }
}

/**
 * Normalize a raw WhatsApp phone/JID into digits-only 62... format (9-15 digits).
 * Rejects @lid and @g.us JIDs and out-of-range lengths.
 */
function crmContactSyncNormalizePhone(string $raw): string
{
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return '';
    }

    $lower = strtolower($trimmed);
    if (str_ends_with($lower, '@lid') || str_ends_with($lower, '@g.us')) {
        return '';
    }

    $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
    if ($digits === '') {
        return '';
    }

    if (str_starts_with($digits, '620')) {
        $digits = '62' . substr($digits, 3);
    } elseif (str_starts_with($digits, '0')) {
        $digits = '62' . substr($digits, 1);
    }

    $len = strlen($digits);
    if ($len < 9 || $len > 15) {
        return '';
    }

    return $digits;
}

/**
 * Format a normalized phone number with a leading '+' prefix.
 */
function crmContactSyncFormatPhonePlus(string $normalized): string
{
    $normalized = trim($normalized);
    if ($normalized === '') {
        return '';
    }

    return str_starts_with($normalized, '+') ? $normalized : '+' . $normalized;
}

/**
 * Return the YYYYMM period key in Asia/Jakarta timezone.
 */
function crmContactSyncPeriodKey(?int $timestamp = null): string
{
    $dt = (new DateTimeImmutable('@' . ($timestamp ?? time())))
        ->setTimezone(new DateTimeZone('Asia/Jakarta'));

    return $dt->format('Ym');
}

/**
 * Format a contact display label as "P{N} {BULAN}/{YY}" using Indonesian 3-letter months.
 */
function crmContactSyncFormatLabel(int $seqNo, string $periodKey): string
{
    static $months = [
        '01' => 'JAN',
        '02' => 'FEB',
        '03' => 'MAR',
        '04' => 'APR',
        '05' => 'MEI',
        '06' => 'JUN',
        '07' => 'JUL',
        '08' => 'AGU',
        '09' => 'SEP',
        '10' => 'OKT',
        '11' => 'NOV',
        '12' => 'DES',
    ];

    $yy = substr($periodKey, 2, 2);
    $mm = substr($periodKey, 4, 2);
    $month = $months[$mm] ?? $mm;

    return "P{$seqNo} {$month}/{$yy}";
}

/**
 * Build common Indonesian phone format variants for DB lookup.
 *
 * @return list<string>
 */
function crmContactSyncPhoneVariants(string $nowa): array
{
    return array_values(array_unique(array_filter([
        $nowa,
        str_starts_with($nowa, '62') ? '0' . substr($nowa, 2) : '',
        '+' . $nowa,
    ])));
}

/**
 * Check whether a normalized phone number already exists in the peserta table.
 */
function crmContactSyncIsExistingPeserta(mysqli $conn, string $nowa): bool
{
    $variants = crmContactSyncPhoneVariants($nowa);
    if ($variants === []) {
        return false;
    }

    try {
        $tableCheck = $conn->query("SHOW TABLES LIKE 'peserta'");
        if (!$tableCheck instanceof mysqli_result || $tableCheck->num_rows === 0) {
            return false;
        }

        $placeholders = implode(',', array_fill(0, count($variants), '?'));
        $stmt = $conn->prepare("SELECT 1 FROM peserta WHERE nowa IN ({$placeholders}) LIMIT 1");
        if (!$stmt) {
            return false;
        }

        $types = str_repeat('s', count($variants));
        $stmt->bind_param($types, ...$variants);
        $stmt->execute();
        $result = $stmt->get_result();
        $exists = $result instanceof mysqli_result && $result->num_rows > 0;
        $stmt->close();

        return $exists;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Evaluate whether an inbound WhatsApp payload is eligible for Google Contacts auto-save.
 *
 * @return array{eligible: bool, reason: string, nowa: string}
 */
function crmContactSyncEvaluateEligibility(mysqli $conn, array $payload, array $config): array
{
    if (empty($config['enabled'])) {
        return ['eligible' => false, 'reason' => 'disabled', 'nowa' => ''];
    }

    if (!empty($payload['is_from_me'])) {
        return ['eligible' => false, 'reason' => 'from_me', 'nowa' => ''];
    }

    if (!empty($payload['is_group'])) {
        return ['eligible' => false, 'reason' => 'group', 'nowa' => ''];
    }

    $rawPhone = (string)($payload['phone'] ?? $payload['nowa'] ?? $payload['from'] ?? $payload['remote_jid'] ?? '');
    $nowa = crmContactSyncNormalizePhone($rawPhone);
    if ($nowa === '') {
        return ['eligible' => false, 'reason' => 'invalid_phone', 'nowa' => ''];
    }

    $isOperational = function_exists('crmAutomationIsOperationalNumber') && crmAutomationIsOperationalNumber($nowa);
    $isInternal = function_exists('crmChatRoutingIsInternalNumber') && crmChatRoutingIsInternalNumber($nowa);
    if ($isOperational || $isInternal) {
        return ['eligible' => false, 'reason' => 'internal_or_operational', 'nowa' => $nowa];
    }

    try {
        if (function_exists('crmChatIsTeacherNumber') && crmChatIsTeacherNumber($conn, $nowa)) {
            return ['eligible' => false, 'reason' => 'teacher', 'nowa' => $nowa];
        }
    } catch (Throwable) {
        // Degrade gracefully if teacher tables are unavailable or connection is stubbed.
    }

    try {
        if (function_exists('crmAutomationIsBlocked') && crmAutomationIsBlocked($conn, $nowa)) {
            return ['eligible' => false, 'reason' => 'blocked', 'nowa' => $nowa];
        }
    } catch (Throwable) {
        // Degrade gracefully if blocked_peserta table is unavailable or connection is stubbed.
    }

    if (!empty($config['skip_existing_peserta']) && crmContactSyncIsExistingPeserta($conn, $nowa)) {
        return ['eligible' => false, 'reason' => 'existing_peserta', 'nowa' => $nowa];
    }

    return ['eligible' => true, 'reason' => 'ok', 'nowa' => $nowa];
}

/**
 * Ensure Google Contacts sync tables exist (cached per connection within the request).
 */
function crmContactSyncEnsureTables(mysqli $conn): bool
{
    static $ensuredConnIds = [];
    $connId = spl_object_id($conn);
    if (isset($ensuredConnIds[$connId])) {
        return true;
    }

    $ddl = [
        "CREATE TABLE IF NOT EXISTS crm_contact_sequences (
            period_key VARCHAR(6) NOT NULL PRIMARY KEY,
            last_seq INT UNSIGNED NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS crm_google_contacts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            nowa VARCHAR(20) NOT NULL,
            period_key VARCHAR(6) NOT NULL,
            seq_no INT UNSIGNED NOT NULL,
            contact_label VARCHAR(32) NOT NULL,
            push_name VARCHAR(120) NULL,
            source VARCHAR(32) NOT NULL DEFAULT 'webhook',
            status VARCHAR(24) NOT NULL DEFAULT 'pending',
            google_resource_name VARCHAR(128) NULL,
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            last_error TEXT NULL,
            next_retry_at DATETIME NULL,
            synced_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_nowa (nowa),
            UNIQUE KEY uniq_period_seq (period_key, seq_no),
            INDEX idx_status_created (status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS crm_contact_sync_config (
            config_key VARCHAR(64) NOT NULL PRIMARY KEY,
            config_value TEXT NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    try {
        foreach ($ddl as $sql) {
            if ($conn->query($sql) === false) {
                return false;
            }
        }

        $colCheck = $conn->query("SHOW COLUMNS FROM crm_google_contacts LIKE 'next_retry_at'");
        if ($colCheck instanceof mysqli_result) {
            $hasCol = $colCheck->num_rows > 0;
            $colCheck->free();
            if (!$hasCol) {
                $conn->query('ALTER TABLE crm_google_contacts ADD COLUMN next_retry_at DATETIME NULL AFTER last_error');
            }
        }
    } catch (Throwable) {
        return false;
    }

    $ensuredConnIds[$connId] = true;
    return true;
}

/**
 * Return the default Google Contacts sync configuration.
 *
 * @return array{
 *   enabled: int,
 *   bridge_url: string,
 *   bridge_secret: string,
 *   contact_group_name: string,
 *   skip_existing_peserta: int,
 *   max_batch_per_run: int,
 *   fast_dispatch: int
 * }
 */
function crmContactSyncDefaultConfig(): array
{
    return [
        'enabled' => 0,
        'bridge_url' => '',
        'bridge_secret' => '',
        'contact_group_name' => 'CRM Prospek',
        'skip_existing_peserta' => 0,
        'max_batch_per_run' => 20,
        'fast_dispatch' => 1,
    ];
}

/**
 * Normalize raw configuration input against defaults or an existing base config.
 */
function crmContactSyncNormalizeConfigInput(array $input, ?array $base = null): array
{
    $cfg = $base ?? crmContactSyncDefaultConfig();

    foreach (['enabled', 'skip_existing_peserta', 'fast_dispatch'] as $boolKey) {
        if (array_key_exists($boolKey, $input)) {
            $cfg[$boolKey] = filter_var($input[$boolKey], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }
    }

    if (array_key_exists('bridge_url', $input)) {
        $cfg['bridge_url'] = trim((string)$input['bridge_url']);
    }

    if (array_key_exists('bridge_secret', $input)) {
        $cfg['bridge_secret'] = trim((string)$input['bridge_secret']);
    }

    if (array_key_exists('contact_group_name', $input)) {
        $groupName = trim((string)$input['contact_group_name']);
        $cfg['contact_group_name'] = $groupName !== '' ? $groupName : 'CRM Prospek';
    }

    if (array_key_exists('max_batch_per_run', $input)) {
        $batch = (int)$input['max_batch_per_run'];
        $cfg['max_batch_per_run'] = max(1, min(200, $batch > 0 ? $batch : 20));
    }

    return $cfg;
}

/**
 * Load Google Contacts sync configuration from DB merged with defaults.
 */
function crmContactSyncGetConfig(mysqli $conn): array
{
    $defaults = crmContactSyncDefaultConfig();
    crmContactSyncEnsureTables($conn);

    try {
        $res = $conn->query('SELECT config_key, config_value FROM crm_contact_sync_config');
        if (!$res instanceof mysqli_result) {
            return $defaults;
        }

        $raw = [];
        while ($row = $res->fetch_assoc()) {
            if (isset($row['config_key'])) {
                $raw[(string)$row['config_key']] = $row['config_value'] ?? '';
            }
        }
        $res->free();

        return crmContactSyncNormalizeConfigInput($raw, $defaults);
    } catch (Throwable) {
        return $defaults;
    }
}

/**
 * Persist Google Contacts sync configuration key-value pairs.
 */
function crmContactSyncSaveConfig(mysqli $conn, array $input): bool
{
    if (!crmContactSyncEnsureTables($conn)) {
        return false;
    }

    $current = crmContactSyncGetConfig($conn);
    $normalized = crmContactSyncNormalizeConfigInput($input, $current);

    try {
        $stmt = $conn->prepare(
            'INSERT INTO crm_contact_sync_config (config_key, config_value, updated_at)
             VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE config_value = VALUES(config_value), updated_at = NOW()'
        );
        if (!$stmt) {
            return false;
        }

        foreach ($normalized as $key => $value) {
            $keyStr = (string)$key;
            $valStr = (string)$value;
            $stmt->bind_param('ss', $keyStr, $valStr);
            if (!$stmt->execute()) {
                $stmt->close();
                return false;
            }
        }
        $stmt->close();
        return true;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Atomically allocate the next 1-based sequence number for a YYYYMM period key.
 */
function crmContactSyncAllocateSequence(mysqli $conn, string $periodKey): int
{
    $stmt = $conn->prepare(
        'INSERT INTO crm_contact_sequences (period_key, last_seq, updated_at)
         VALUES (?, LAST_INSERT_ID(1), NOW())
         ON DUPLICATE KEY UPDATE last_seq = LAST_INSERT_ID(last_seq + 1), updated_at = NOW()'
    );
    if (!$stmt) {
        throw new RuntimeException('Failed to prepare sequence allocation statement');
    }

    $stmt->bind_param('s', $periodKey);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Failed to execute sequence allocation statement');
    }
    $stmt->close();

    $res = $conn->query('SELECT LAST_INSERT_ID() AS seq_no');
    if (!$res instanceof mysqli_result) {
        throw new RuntimeException('Failed to read LAST_INSERT_ID() for contact sequence');
    }

    $row = $res->fetch_assoc();
    $res->free();
    $seqNo = (int)($row['seq_no'] ?? 0);
    if ($seqNo <= 0) {
        throw new RuntimeException('Allocated contact sequence must be positive');
    }

    return $seqNo;
}

/**
 * Look up an existing queued/synced contact row by normalized phone number.
 */
function crmContactSyncFindByPhone(mysqli $conn, string $nowa): ?array
{
    $stmt = $conn->prepare(
        'SELECT id, nowa, period_key, seq_no, contact_label, status
         FROM crm_google_contacts
         WHERE nowa = ?
         LIMIT 1'
    );
    if (!$stmt) {
        return null;
    }

    $stmt->bind_param('s', $nowa);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res instanceof mysqli_result ? $res->fetch_assoc() : null;
    $stmt->close();

    return is_array($row) ? $row : null;
}

/**
 * Safely read the last insert ID from mysqli without failing on stubbed test connections.
 */
function crmContactSyncReadInsertId(mysqli $conn): int
{
    try {
        return (int)$conn->insert_id;
    } catch (Throwable) {
        return 0;
    }
}

/**
 * Enqueue a phone number for Google Contacts sync with atomic sequence allocation and idempotency.
 */
function crmContactSyncEnqueue(
    mysqli $conn,
    string $rawPhone,
    ?string $pushName = null,
    string $source = 'webhook',
    ?int $timestamp = null
): array {
    $nowa = crmContactSyncNormalizePhone($rawPhone);
    if ($nowa === '') {
        return ['status' => 'invalid_phone', 'nowa' => ''];
    }

    crmContactSyncEnsureTables($conn);

    $existing = crmContactSyncFindByPhone($conn, $nowa);
    if ($existing !== null) {
        return [
            'status' => 'already_queued',
            'id' => (int)($existing['id'] ?? 0),
            'nowa' => (string)$existing['nowa'],
            'period_key' => (string)$existing['period_key'],
            'seq_no' => (int)$existing['seq_no'],
            'contact_label' => (string)$existing['contact_label'],
            'sync_status' => (string)($existing['status'] ?? 'pending'),
        ];
    }

    $periodKey = crmContactSyncPeriodKey($timestamp);
    $cleanPushName = $pushName !== null ? trim($pushName) : null;
    if ($cleanPushName === '') {
        $cleanPushName = null;
    } elseif ($cleanPushName !== null && strlen($cleanPushName) > 120) {
        $cleanPushName = substr($cleanPushName, 0, 120);
    }

    $cleanSource = trim($source);
    $cleanSource = $cleanSource !== '' ? substr($cleanSource, 0, 32) : 'webhook';

    $conn->begin_transaction();
    try {
        $seqNo = crmContactSyncAllocateSequence($conn, $periodKey);
        $label = crmContactSyncFormatLabel($seqNo, $periodKey);

        $stmt = $conn->prepare(
            "INSERT INTO crm_google_contacts
             (nowa, period_key, seq_no, contact_label, push_name, source, status)
             VALUES (?, ?, ?, ?, ?, ?, 'pending')"
        );
        if (!$stmt) {
            throw new RuntimeException('Failed to prepare crm_google_contacts insert');
        }

        $stmt->bind_param('ssisss', $nowa, $periodKey, $seqNo, $label, $cleanPushName, $cleanSource);
        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Failed to insert crm_google_contacts row');
        }
        $stmt->close();

        $insertId = crmContactSyncReadInsertId($conn);
        $conn->commit();

        return [
            'status' => 'queued',
            'id' => $insertId,
            'nowa' => $nowa,
            'period_key' => $periodKey,
            'seq_no' => $seqNo,
            'contact_label' => $label,
            'sync_status' => 'pending',
        ];
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable) {
            // Ignore rollback error if connection already closed.
        }

        $raceExisting = crmContactSyncFindByPhone($conn, $nowa);
        if ($raceExisting !== null) {
            return [
                'status' => 'already_queued',
                'id' => (int)($raceExisting['id'] ?? 0),
                'nowa' => (string)$raceExisting['nowa'],
                'period_key' => (string)$raceExisting['period_key'],
                'seq_no' => (int)$raceExisting['seq_no'],
                'contact_label' => (string)$raceExisting['contact_label'],
                'sync_status' => (string)($raceExisting['status'] ?? 'pending'),
            ];
        }

        return [
            'status' => 'error',
            'nowa' => $nowa,
            'error' => $e->getMessage(),
        ];
    }
}

/**
 * Evaluate an inbound webhook payload and enqueue the contact if eligible.
 */
function crmContactSyncEnqueueFromWebhook(mysqli $conn, array $payload): array
{
    crmContactSyncEnsureTables($conn);
    $config = crmContactSyncGetConfig($conn);
    $eval = crmContactSyncEvaluateEligibility($conn, $payload, $config);
    if (!$eval['eligible']) {
        return [
            'status' => 'skipped',
            'reason' => $eval['reason'],
            'nowa' => $eval['nowa'],
        ];
    }

    // Hanya prospek pendaftaran (yang tampil di Automation Follow Up) yang disimpan otomatis,
    // supaya antrean kontak tidak menumpuk dari semua chat masuk.
    $requireProspect = !empty($payload['require_prospect']);
    if ($requireProspect
        && !crmContactSyncIsRegistrationProspect($conn, $eval['nowa'], (string)($payload['message'] ?? ''))) {
        return [
            'status' => 'skipped',
            'reason' => 'not_prospect',
            'nowa' => $eval['nowa'],
        ];
    }

    $rawPushName = $payload['push_name'] ?? $payload['pushName'] ?? $payload['sender_name'] ?? $payload['nama'] ?? null;
    $pushName = $rawPushName !== null && trim((string)$rawPushName) !== '' ? (string)$rawPushName : null;
    $timestamp = isset($payload['timestamp']) && is_numeric($payload['timestamp']) ? (int)$payload['timestamp'] : null;

    return crmContactSyncEnqueue(
        $conn,
        $eval['nowa'],
        $pushName,
        $requireProspect ? 'webhook_prospect' : 'webhook',
        $timestamp
    );
}

/**
 * Sources that always count as registration prospects in the Google Contacts log.
 *
 * @return list<string>
 */
function crmContactSyncProspectSources(): array
{
    return ['automation_followup', 'webhook_prospect'];
}

/**
 * Load the normalized set of numbers that have an Automation Follow Up queue entry.
 * Returns null when the queue table cannot be read (callers then skip prospect filtering).
 *
 * @return array<string, true>|null
 */
function crmContactSyncProspectNumberSet(mysqli $conn): ?array
{
    try {
        $res = $conn->query('SELECT DISTINCT nowa FROM crm_automation_queue');
        if (!$res instanceof mysqli_result) {
            return null;
        }

        $set = [];
        while ($row = $res->fetch_assoc()) {
            $norm = crmContactSyncNormalizePhone((string)($row['nowa'] ?? ''));
            if ($norm !== '') {
                $set[$norm] = true;
            }
        }
        $res->free();

        return $set;
    } catch (Throwable) {
        return null;
    }
}

/**
 * Whether a crm_google_contacts row belongs to a registration prospect.
 *
 * @param array<string, true>|null $prospectSet
 */
function crmContactSyncIsProspectRow(array $row, ?array $prospectSet): bool
{
    if ($prospectSet === null) {
        return true;
    }

    if (in_array((string)($row['source'] ?? ''), crmContactSyncProspectSources(), true)) {
        return true;
    }

    $norm = crmContactSyncNormalizePhone((string)($row['nowa'] ?? ''));

    return $norm !== '' && isset($prospectSet[$norm]);
}

/**
 * Whether an inbound number/message is a registration prospect: the message matches an active
 * follow-up trigger, or the number already has an Automation Follow Up queue entry.
 */
function crmContactSyncIsRegistrationProspect(mysqli $conn, string $nowa, string $message = ''): bool
{
    try {
        if (trim($message) !== ''
            && function_exists('crmAutomationFindMatchingTrigger')
            && crmAutomationFindMatchingTrigger($conn, $message)) {
            return true;
        }
    } catch (Throwable) {
        // Lanjut ke pengecekan antrean.
    }

    $norm = crmContactSyncNormalizePhone($nowa);
    if ($norm === '') {
        return false;
    }

    try {
        $variants = crmContactSyncPhoneVariants($norm);
        $placeholders = implode(',', array_fill(0, count($variants), '?'));
        $stmt = $conn->prepare("SELECT 1 FROM crm_automation_queue WHERE nowa IN ({$placeholders}) LIMIT 1");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param(str_repeat('s', count($variants)), ...$variants);
        $stmt->execute();
        $res = $stmt->get_result();
        $found = $res instanceof mysqli_result && $res->num_rows > 0;
        $stmt->close();

        return $found;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Status groups used by the Google Contacts log filter.
 *
 * @return array<string, list<string>>
 */
function crmContactSyncStatusGroups(): array
{
    return [
        'all' => [],
        'pending' => ['pending', 'syncing'],
        'synced' => ['synced', 'already_exists'],
        'failed' => ['failed'],
    ];
}

/**
 * Fetch crm_google_contacts rows limited to registration prospects, with per-group counts.
 *
 * @return array{rows: list<array<string, mixed>>, counts: array{total: int, synced: int, pending: int, failed: int}}
 */
function crmContactSyncFetchProspectRows(mysqli $conn, string $statusFilter = 'all', int $limit = 100): array
{
    $groups = crmContactSyncStatusGroups();
    if (!isset($groups[$statusFilter])) {
        $statusFilter = 'all';
    }
    $wanted = $groups[$statusFilter];
    $counts = ['total' => 0, 'synced' => 0, 'pending' => 0, 'failed' => 0];
    $rows = [];

    $prospectSet = crmContactSyncProspectNumberSet($conn);
    $res = $conn->query('SELECT * FROM crm_google_contacts ORDER BY id DESC LIMIT 20000');
    if (!$res instanceof mysqli_result) {
        return ['rows' => $rows, 'counts' => $counts];
    }

    while ($row = $res->fetch_assoc()) {
        if (!crmContactSyncIsProspectRow($row, $prospectSet)) {
            continue;
        }

        $status = (string)($row['status'] ?? 'pending');
        $counts['total']++;
        foreach (['synced', 'pending', 'failed'] as $groupKey) {
            if (in_array($status, $groups[$groupKey], true)) {
                $counts[$groupKey]++;
            }
        }

        if (count($rows) < $limit && ($wanted === [] || in_array($status, $wanted, true))) {
            $rows[] = $row;
        }
    }
    $res->free();

    return ['rows' => $rows, 'counts' => $counts];
}

/**
 * Compose the Google Contacts label for a manual save.
 *
 * Modes: default ("P1 DES/26"), wa (WhatsApp name), wa_default ("Irta P1 DES/26"), custom (typed text).
 */
function crmContactSyncComposeLabel(string $mode, string $waName, string $defaultLabel, string $customLabel = '', int $maxLength = 32): string
{
    $clean = static function (string $value): string {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    };

    $name = $clean($waName);
    if (in_array(mb_strtolower($name), ['kak', 'tanpa nama', 'unknown', 'calon peserta', '-'], true)) {
        $name = '';
    }
    $default = $clean($defaultLabel);
    $custom = $clean($customLabel);

    $label = match ($mode) {
        'wa' => $name !== '' ? $name : $default,
        'wa_default' => (static function () use ($name, $default, $maxLength): string {
            if ($name === '') {
                return $default;
            }
            $room = $maxLength - mb_strlen($default) - 1;
            if ($room < 1) {
                return $default;
            }
            return rtrim(mb_substr($name, 0, $room)) . ' ' . $default;
        })(),
        'custom' => $custom !== '' ? $custom : $default,
        default => $default,
    };

    return rtrim(mb_substr($label, 0, $maxLength));
}

/**
 * Predict the default label the next new contact would get in the current period (display only).
 */
function crmContactSyncPeekNextDefaultLabel(mysqli $conn): string
{
    $periodKey = crmContactSyncPeriodKey();
    $lastSeq = 0;
    try {
        $stmt = $conn->prepare('SELECT last_seq FROM crm_contact_sequences WHERE period_key = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('s', $periodKey);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res instanceof mysqli_result ? $res->fetch_assoc() : null;
            $stmt->close();
            $lastSeq = (int)($row['last_seq'] ?? 0);
        }
    } catch (Throwable) {
        $lastSeq = 0;
    }

    return crmContactSyncFormatLabel($lastSeq + 1, $periodKey);
}

/**
 * Backfill a batch of historical crm_conversations rows into crm_google_contacts.
 *
 * Uses a monotonic `c.id > $afterId` cursor so leading skipped rows never starve subsequent batches.
 *
 * @return array{scanned: int, queued: int, already_queued: int, skipped: int, errors: int, last_id: int}
 */
function crmContactSyncBackfillBatch(mysqli $conn, int $limit = 50, int $afterId = 0, ?array $prospectSet = null): array
{
    crmContactSyncEnsureTables($conn);
    $limit = max(1, min(500, $limit));
    $lastId = max(0, $afterId);
    $chunkSize = max(50, min(200, $limit * 2));
    $config = crmContactSyncGetConfig($conn);
    $evalConfig = array_merge($config, ['enabled' => 1]);

    $summary = [
        'scanned' => 0,
        'queued' => 0,
        'already_queued' => 0,
        'skipped' => 0,
        'errors' => 0,
        'last_id' => $lastId,
    ];

    $stmt = $conn->prepare(
        'SELECT c.id, c.nowa, c.nama, c.created_at
         FROM crm_conversations c
         LEFT JOIN crm_google_contacts g ON g.nowa = c.nowa
         WHERE c.id > ? AND g.id IS NULL
         ORDER BY c.id ASC
         LIMIT ?'
    );
    if (!$stmt) {
        return $summary;
    }

    while ($summary['queued'] < $limit) {
        $stmt->bind_param('ii', $lastId, $chunkSize);
        if (!$stmt->execute()) {
            break;
        }
        $res = $stmt->get_result();
        $rows = $res instanceof mysqli_result ? $res->fetch_all(MYSQLI_ASSOC) : [];
        if ($rows === []) {
            break;
        }

        $prevLastId = $lastId;
        foreach ($rows as $row) {
            $rowId = (int)($row['id'] ?? 0);
            if ($rowId > $lastId) {
                $lastId = $rowId;
            }

            $summary['scanned']++;
            $rawPhone = (string)($row['nowa'] ?? '');
            if ($prospectSet !== null && !isset($prospectSet[crmContactSyncNormalizePhone($rawPhone)])) {
                $summary['skipped']++;
                continue;
            }
            $eval = crmContactSyncEvaluateEligibility($conn, ['phone' => $rawPhone], $evalConfig);
            if (!$eval['eligible']) {
                $summary['skipped']++;
                continue;
            }

            $ts = !empty($row['created_at']) ? strtotime((string)$row['created_at']) : false;
            $timestamp = ($ts !== false && $ts > 0) ? $ts : null;
            $pushName = isset($row['nama']) && trim((string)$row['nama']) !== '' ? trim((string)$row['nama']) : null;

            $result = crmContactSyncEnqueue($conn, $eval['nowa'], $pushName, 'backfill', $timestamp);
            if ($result['status'] === 'queued') {
                $summary['queued']++;
            } elseif ($result['status'] === 'already_queued') {
                $summary['already_queued']++;
            } else {
                $summary['errors']++;
            }

            if ($summary['queued'] >= $limit) {
                break;
            }
        }

        if ($lastId <= $prevLastId || count($rows) < $chunkSize) {
            break;
        }
    }

    $stmt->close();
    $summary['last_id'] = $lastId;

    return $summary;
}

/**
 * Escape text values for vCard 3.0 / RFC 6350 properties.
 */
function crmContactSyncEscapeVcardText(string $value): string
{
    $normalized = str_replace(["\r\n", "\r"], "\n", $value);
    $escaped = str_replace('\\', '\\\\', $normalized);
    $escaped = str_replace([';', ','], ['\\;', '\\,'], $escaped);

    return str_replace("\n", '\\n', $escaped);
}

/**
 * Build a vCard 3.0 payload for one or more contact rows.
 */
function crmContactSyncBuildVcard(array $contacts): string
{
    $cards = [];

    foreach ($contacts as $contact) {
        $label = trim((string)($contact['contact_label'] ?? ''));
        $nowa = crmContactSyncNormalizePhone((string)($contact['nowa'] ?? ''));
        if ($label === '' || $nowa === '') {
            continue;
        }

        $escapedLabel = crmContactSyncEscapeVcardText($label);
        $lines = [
            'BEGIN:VCARD',
            'VERSION:3.0',
            'FN:' . $escapedLabel,
            'N:;' . $escapedLabel . ';;;',
            'TEL;TYPE=CELL:' . crmContactSyncFormatPhonePlus($nowa),
        ];

        $pushName = trim((string)($contact['push_name'] ?? ''));
        if ($pushName !== '') {
            $lines[] = 'NOTE:' . crmContactSyncEscapeVcardText('Nama WhatsApp: ' . $pushName);
        }

        $lines[] = 'END:VCARD';
        $cards[] = implode("\r\n", $lines);
    }

    return $cards === [] ? '' : implode("\r\n", $cards) . "\r\n";
}
