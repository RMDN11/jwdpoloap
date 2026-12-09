<?php
declare(strict_types=1);

/**
 * Verification test for Task 4: Webhook Integration & Cron Runner.
 */

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$baseDir = dirname(__DIR__, 2);
$webhookFile = $baseDir . '/webhook.php';
$cronFile = $baseDir . '/crm/actions/contact-sync-cron.php';

assertTrue(file_exists($webhookFile), 'webhook.php must exist');
assertTrue(file_exists($cronFile), 'crm/actions/contact-sync-cron.php must exist');

// 1. PHP syntax checks
$webhookLintOut = [];
$webhookLintCode = 0;
exec('php -l ' . escapeshellarg($webhookFile) . ' 2>&1', $webhookLintOut, $webhookLintCode);
assertTrue($webhookLintCode === 0, 'webhook.php must pass php -l: ' . implode(' ', $webhookLintOut));

$cronLintOut = [];
$cronLintCode = 0;
exec('php -l ' . escapeshellarg($cronFile) . ' 2>&1', $cronLintOut, $cronLintCode);
assertTrue($cronLintCode === 0, 'contact-sync-cron.php must pass php -l: ' . implode(' ', $cronLintOut));

$webhook = (string)file_get_contents($webhookFile);
$cron = (string)file_get_contents($cronFile);

// 2. Webhook wiring checks
assertTrue(
    str_contains($webhook, "require_once \$baseDir . '/crm/config/google-contacts.php'"),
    'webhook.php must require crm/config/google-contacts.php'
);
assertTrue(
    str_contains($webhook, "require_once \$baseDir . '/crm/lib/google-contacts-client.php'"),
    'webhook.php must require crm/lib/google-contacts-client.php'
);
assertTrue(
    str_contains($webhook, 'crmContactSyncEnqueueFromWebhook'),
    'webhook.php must call crmContactSyncEnqueueFromWebhook'
);
assertTrue(
    str_contains($webhook, 'crmContactSyncDispatchSingle'),
    'webhook.php must call crmContactSyncDispatchSingle for fast dispatch'
);
assertTrue(
    str_contains($webhook, 'fast_dispatch'),
    'webhook.php must check fast_dispatch config before immediate dispatch'
);
assertTrue(
    str_contains($webhook, 'try {') && str_contains($webhook, 'catch (Throwable $e)'),
    'webhook.php must wrap contact sync in try { ... } catch (Throwable $e)'
);
assertTrue(
    str_contains($webhook, "'contact_sync'"),
    "webhook.php response JSON must include 'contact_sync'"
);

// Verify non-blocking ordering: log_wa and crmChatStoreMessage and AutoReplyEngine remain present
assertTrue(str_contains($webhook, 'INSERT INTO log_wa'), 'webhook.php must preserve log_wa persistence');
assertTrue(str_contains($webhook, 'crmChatStoreMessage'), 'webhook.php must preserve crmChatStoreMessage');
assertTrue(str_contains($webhook, 'AutoReplyEngine'), 'webhook.php must preserve AutoReplyEngine');

// Verify inbound-only guard for contact sync
assertTrue(
    (bool)preg_match('/if\s*\(\s*\$dbConnected\s*&&\s*!\$isFromMe\s*&&\s*!\$isGroup/', $webhook),
    'webhook.php must guard contact sync with $dbConnected && !$isFromMe && !$isGroup'
);

// 3. Cron runner checks
assertTrue(
    str_contains($cron, "php_sapi_name() === 'cli'"),
    "contact-sync-cron.php must check php_sapi_name() === 'cli'"
);
assertTrue(
    str_contains($cron, 'CRM_CRON_TOKEN'),
    'contact-sync-cron.php must check CRM_CRON_TOKEN'
);
assertTrue(
    str_contains($cron, 'http_response_code(403)'),
    'contact-sync-cron.php must return HTTP 403 for invalid cron_token'
);
assertTrue(
    str_contains($cron, "date_default_timezone_set('Asia/Jakarta')"),
    'contact-sync-cron.php must set Asia/Jakarta timezone'
);
assertTrue(
    str_contains($cron, 'crmContactSyncProcessPendingQueue($conn)'),
    'contact-sync-cron.php must call crmContactSyncProcessPendingQueue($conn)'
);
assertTrue(
    str_contains($cron, '[CRM_CONTACT_SYNC]'),
    'contact-sync-cron.php must emit [CRM_CONTACT_SYNC] summary line'
);

echo "google-contacts-webhook-cron-test: OK\n";
