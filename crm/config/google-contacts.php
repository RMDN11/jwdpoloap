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
