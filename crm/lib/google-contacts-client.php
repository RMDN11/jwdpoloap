<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/google-contacts.php';

/**
 * Compute exponential-style retry backoff in minutes; returns 0 when max attempts (5) are exhausted.
 */
function crmContactSyncComputeBackoffMinutes(int $attempts): int
{
    return match ($attempts) {
        1 => 1,
        2 => 5,
        3 => 15,
        4 => 60,
        default => 0,
    };
}

/**
 * Normalize and truncate diagnostic response text for error reporting.
 */
function crmContactSyncTruncateDiagnostic(string $raw, int $maxLength = 220): string
{
    $clean = trim(preg_replace('/\s+/', ' ', strip_tags($raw)) ?? '');
    if ($clean === '') {
        return '(empty response)';
    }
    if (strlen($clean) > $maxLength) {
        return substr($clean, 0, $maxLength) . '...';
    }

    return $clean;
}

/**
 * Execute an HTTP POST request to the Apps Script Web App bridge via cURL.
 *
 * @return array{http_code: int, body: string, error: string}
 */
function crmContactSyncCurlTransport(string $bridgeUrl, string $jsonBody, int $timeoutSec): array
{
    if (!function_exists('curl_init')) {
        return ['http_code' => 0, 'body' => '', 'error' => 'cURL extension is not available'];
    }

    $timeout = max(1, $timeoutSec);
    $ch = curl_init($bridgeUrl);
    if ($ch === false) {
        return ['http_code' => 0, 'body' => '', 'error' => 'Failed to initialize cURL'];
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $jsonBody,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
    ]);

    $body = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    return [
        'http_code' => $httpCode,
        'body' => is_string($body) ? $body : '',
        'error' => $error,
    ];
}

/**
 * Call the Google Apps Script Web App bridge and validate the JSON response.
 *
 * @return array{ok: bool, status?: string, resource_name?: string, error?: string}
 */
function crmContactSyncCallBridge(
    string $bridgeUrl,
    string $secret,
    string $action,
    array $payload,
    int $timeoutSec = 8,
    ?callable $transport = null
): array {
    $url = trim($bridgeUrl);
    $trimmedSecret = trim($secret);
    if ($url === '' || $trimmedSecret === '') {
        return ['ok' => false, 'error' => 'Bridge URL and secret are required'];
    }

    $requestData = array_merge($payload, [
        'secret' => $trimmedSecret,
        'action' => $action,
    ]);
    $jsonBody = json_encode($requestData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($jsonBody)) {
        return ['ok' => false, 'error' => 'Failed to encode bridge payload as JSON'];
    }

    $fn = $transport ?? 'crmContactSyncCurlTransport';
    $response = $fn($url, $jsonBody, max(1, $timeoutSec));

    $curlError = trim((string)($response['error'] ?? ''));
    if ($curlError !== '') {
        return ['ok' => false, 'error' => 'Bridge request error: ' . crmContactSyncTruncateDiagnostic($curlError)];
    }

    $httpCode = (int)($response['http_code'] ?? 0);
    $body = (string)($response['body'] ?? '');
    if ($httpCode < 200 || $httpCode >= 300) {
        return ['ok' => false, 'error' => "Bridge HTTP {$httpCode}: " . crmContactSyncTruncateDiagnostic($body)];
    }

    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'error' => 'Bridge returned non-JSON response: ' . crmContactSyncTruncateDiagnostic($body)];
    }

    if (empty($decoded['ok'])) {
        $bridgeError = (string)($decoded['error'] ?? 'Bridge returned ok=false');
        return ['ok' => false, 'error' => crmContactSyncTruncateDiagnostic($bridgeError)];
    }

    return [
        'ok' => true,
        'status' => (string)($decoded['status'] ?? 'ok'),
        'resource_name' => (string)($decoded['resourceName'] ?? ($decoded['resource_name'] ?? '')),
    ];
}

/**
 * Read affected_rows from a mysqli_stmt, supporting test doubles that cannot initialize C-level properties.
 */
function crmContactSyncReadStmtAffectedRows(mysqli_stmt $stmt): int
{
    if (method_exists($stmt, 'getAffectedRows')) {
        return (int)$stmt->getAffectedRows();
    }

    return (int)$stmt->affected_rows;
}

/**
 * Dispatch a single fetched crm_google_contacts row to the Apps Script bridge and persist the outcome.
 *
 * @return array{ok: bool, status: string, resource_name?: string, attempts?: int, next_retry_minutes?: int, error?: string}
 */
function crmContactSyncDispatchRow(mysqli $conn, array $row, array $config, ?callable $transport = null): array
{
    $rowId = (int)($row['id'] ?? 0);
    $currentStatus = (string)($row['status'] ?? 'pending');
    if ($currentStatus === 'synced' || $currentStatus === 'already_exists') {
        return [
            'ok' => true,
            'status' => $currentStatus,
            'resource_name' => (string)($row['google_resource_name'] ?? ''),
        ];
    }

    if ($currentStatus !== 'syncing') {
        $claimStmt = $conn->prepare(
            "UPDATE crm_google_contacts
             SET status = 'syncing', updated_at = NOW()
             WHERE id = ? AND status IN ('pending', 'failed')"
        );
        if (!$claimStmt) {
            return ['ok' => false, 'status' => 'error', 'error' => 'Failed to prepare claim statement'];
        }
        $claimStmt->bind_param('i', $rowId);
        $claimed = $claimStmt->execute();
        $affected = $claimed ? crmContactSyncReadStmtAffectedRows($claimStmt) : 0;
        $claimStmt->close();
        if (!$claimed || $affected !== 1) {
            return ['ok' => false, 'status' => 'already_claimed', 'id' => $rowId];
        }
    }

    $nowa = (string)($row['nowa'] ?? '');
    $pushName = trim((string)($row['push_name'] ?? ''));
    $bridgePayload = [
        'phonePlus' => crmContactSyncFormatPhonePlus($nowa),
        'nowa' => $nowa,
        'label' => (string)($row['contact_label'] ?? ''),
        'note' => $pushName !== '' ? 'Nama WhatsApp: ' . $pushName : '',
        'groupName' => (string)($config['contact_group_name'] ?? 'CRM Prospek'),
    ];

    $res = crmContactSyncCallBridge(
        (string)($config['bridge_url'] ?? ''),
        (string)($config['bridge_secret'] ?? ''),
        'upsert_contact',
        $bridgePayload,
        8,
        $transport
    );

    if (!empty($res['ok'])) {
        $finalStatus = ($res['status'] ?? '') === 'already_exists' ? 'already_exists' : 'synced';
        $resourceName = ($res['resource_name'] ?? '') !== '' ? (string)$res['resource_name'] : null;

        $okStmt = $conn->prepare(
            'UPDATE crm_google_contacts
             SET status = ?, google_resource_name = ?, attempts = attempts + 1,
                 last_error = NULL, next_retry_at = NULL, synced_at = NOW(), updated_at = NOW()
             WHERE id = ?'
        );
        if ($okStmt) {
            $okStmt->bind_param('ssi', $finalStatus, $resourceName, $rowId);
            $okStmt->execute();
            $okStmt->close();
        }

        return [
            'ok' => true,
            'status' => $finalStatus,
            'resource_name' => (string)($resourceName ?? ''),
        ];
    }

    $nextAttempts = ((int)($row['attempts'] ?? 0)) + 1;
    $backoffMinutes = crmContactSyncComputeBackoffMinutes($nextAttempts);
    $errorMsg = (string)($res['error'] ?? 'Unknown bridge error');

    if ($backoffMinutes > 0) {
        $failStmt = $conn->prepare(
            "UPDATE crm_google_contacts
             SET status = 'failed', attempts = ?, last_error = ?,
                 next_retry_at = DATE_ADD(NOW(), INTERVAL ? MINUTE), updated_at = NOW()
             WHERE id = ?"
        );
        if ($failStmt) {
            $failStmt->bind_param('isii', $nextAttempts, $errorMsg, $backoffMinutes, $rowId);
            $failStmt->execute();
            $failStmt->close();
        }
    } else {
        $failStmt = $conn->prepare(
            "UPDATE crm_google_contacts
             SET status = 'failed', attempts = ?, last_error = ?,
                 next_retry_at = NULL, updated_at = NOW()
             WHERE id = ?"
        );
        if ($failStmt) {
            $failStmt->bind_param('isi', $nextAttempts, $errorMsg, $rowId);
            $failStmt->execute();
            $failStmt->close();
        }
    }

    return [
        'ok' => false,
        'status' => 'failed',
        'attempts' => $nextAttempts,
        'next_retry_minutes' => $backoffMinutes,
        'error' => $errorMsg,
    ];
}

/**
 * Dispatch a single queued contact row by ID.
 */
function crmContactSyncDispatchSingle(mysqli $conn, int $rowId, ?callable $transport = null): array
{
    crmContactSyncEnsureTables($conn);
    $config = crmContactSyncGetConfig($conn);
    if (empty($config['enabled']) || $config['bridge_url'] === '' || $config['bridge_secret'] === '') {
        return [
            'ok' => false,
            'status' => 'skipped',
            'error' => 'Google Contacts sync is disabled or bridge is not configured',
        ];
    }

    $stmt = $conn->prepare(
        'SELECT id, nowa, contact_label, push_name, status, google_resource_name, attempts
         FROM crm_google_contacts
         WHERE id = ?
         LIMIT 1'
    );
    if (!$stmt) {
        return ['ok' => false, 'status' => 'error', 'error' => 'Failed to prepare contact lookup'];
    }

    $stmt->bind_param('i', $rowId);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res instanceof mysqli_result ? $res->fetch_assoc() : null;
    $stmt->close();

    if (!is_array($row)) {
        return ['ok' => false, 'status' => 'not_found', 'error' => 'Contact row not found'];
    }

    return crmContactSyncDispatchRow($conn, $row, $config, $transport);
}

/**
 * Process pending and retry-eligible failed rows under a MySQL advisory lock.
 *
 * @return array{ok: bool, locked: bool, skipped?: string, processed: int, synced: int, already_exists: int, failed: int}
 */
function crmContactSyncProcessPendingQueue(mysqli $conn, int $limit = 0, ?callable $transport = null): array
{
    crmContactSyncEnsureTables($conn);
    $config = crmContactSyncGetConfig($conn);

    $summary = [
        'ok' => true,
        'locked' => false,
        'processed' => 0,
        'synced' => 0,
        'already_exists' => 0,
        'failed' => 0,
    ];

    if (empty($config['enabled']) || $config['bridge_url'] === '' || $config['bridge_secret'] === '') {
        $summary['skipped'] = 'disabled_or_unconfigured';
        return $summary;
    }

    $lockRes = $conn->query("SELECT GET_LOCK('crm_google_contacts_sync', 0) AS locked");
    $lockRow = $lockRes instanceof mysqli_result ? $lockRes->fetch_assoc() : null;
    if ($lockRes instanceof mysqli_result) {
        $lockRes->free();
    }

    if ((int)($lockRow['locked'] ?? 0) !== 1) {
        $summary['skipped'] = 'lock_busy';
        return $summary;
    }

    $summary['locked'] = true;

    try {
        $batchLimit = $limit > 0
            ? min(200, $limit)
            : max(1, min(200, (int)($config['max_batch_per_run'] ?? 20)));

        $stmt = $conn->prepare(
            "SELECT id, nowa, contact_label, push_name, status, attempts
             FROM crm_google_contacts
             WHERE status IN ('pending', 'failed')
               AND attempts < 5
               AND (next_retry_at IS NULL OR next_retry_at <= NOW())
             ORDER BY id ASC
             LIMIT ?"
        );
        if (!$stmt) {
            return $summary;
        }

        $stmt->bind_param('i', $batchLimit);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = $res instanceof mysqli_result ? $res->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();

        foreach ($rows as $index => $row) {
            if ($index > 0 && $transport === null) {
                usleep(150000);
            }

            $result = crmContactSyncDispatchRow($conn, $row, $config, $transport);
            $summary['processed']++;

            if (($result['status'] ?? '') === 'synced') {
                $summary['synced']++;
            } elseif (($result['status'] ?? '') === 'already_exists') {
                $summary['already_exists']++;
            } else {
                $summary['failed']++;
            }
        }
    } finally {
        $releaseRes = $conn->query("SELECT RELEASE_LOCK('crm_google_contacts_sync')");
        if ($releaseRes instanceof mysqli_result) {
            $releaseRes->free();
        }
    }

    return $summary;
}

/**
 * Manually reset a failed contact row and dispatch it immediately.
 */
function crmContactSyncRetryById(mysqli $conn, int $rowId, ?callable $transport = null): array
{
    crmContactSyncEnsureTables($conn);

    $stmt = $conn->prepare(
        "UPDATE crm_google_contacts
         SET status = 'pending', attempts = 0, last_error = NULL, next_retry_at = NULL, updated_at = NOW()
         WHERE id = ? AND status = 'failed'"
    );
    if ($stmt) {
        $stmt->bind_param('i', $rowId);
        $stmt->execute();
        $stmt->close();
    }

    return crmContactSyncDispatchSingle($conn, $rowId, $transport);
}

/**
 * Test connectivity and secret verification against the configured Apps Script bridge.
 */
function crmContactSyncTestConnection(mysqli $conn, ?callable $transport = null): array
{
    crmContactSyncEnsureTables($conn);
    $config = crmContactSyncGetConfig($conn);

    if ($config['bridge_url'] === '' || $config['bridge_secret'] === '') {
        return ['ok' => false, 'error' => 'Bridge URL and Bridge Secret must be configured'];
    }

    return crmContactSyncCallBridge(
        (string)$config['bridge_url'],
        (string)$config['bridge_secret'],
        'ping',
        ['groupName' => (string)($config['contact_group_name'] ?? 'CRM Prospek')],
        8,
        $transport
    );
}
