<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/google-contacts-client.php';

function assertSameGcClient($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("{$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertTrueGcClient(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
}

// 1. crmContactSyncCallBridge: valid JSON created response
$okTransport = static function (string $url, string $jsonBody, int $timeoutSec): array {
    $decoded = json_decode($jsonBody, true);
    assertSameGcClient('secret-123', $decoded['secret'] ?? '', 'payload secret');
    assertSameGcClient('upsert_contact', $decoded['action'] ?? '', 'payload action');
    assertSameGcClient(8, $timeoutSec, 'timeout passed');

    return [
        'http_code' => 200,
        'body' => '{"ok":true,"status":"created","resourceName":"people/c123"}',
        'error' => '',
    ];
};

$okRes = crmContactSyncCallBridge(
    'https://script.google.com/macros/s/test/exec',
    'secret-123',
    'upsert_contact',
    ['phonePlus' => '+6281234567890', 'label' => 'P1 DES/26'],
    8,
    $okTransport
);
assertSameGcClient(
    ['ok' => true, 'status' => 'created', 'resource_name' => 'people/c123'],
    $okRes,
    'valid JSON bridge response'
);

// 2. crmContactSyncCallBridge: HTML sign-in page (Apps Script misconfiguration)
$htmlTransport = static function (string $url, string $jsonBody, int $timeoutSec): array {
    return [
        'http_code' => 200,
        'body' => '<html><body>Sign in</body></html>',
        'error' => '',
    ];
};

$htmlRes = crmContactSyncCallBridge(
    'https://script.google.com/macros/s/test/exec',
    'secret-123',
    'ping',
    [],
    8,
    $htmlTransport
);
assertSameGcClient(false, $htmlRes['ok'], 'HTML sign-in page returns ok=false');
assertTrueGcClient(trim((string)($htmlRes['error'] ?? '')) !== '', 'HTML sign-in page includes diagnostic error');

// 3. crmContactSyncCallBridge: HTTP 403 and cURL error
$forbiddenTransport = static function (string $url, string $jsonBody, int $timeoutSec): array {
    return [
        'http_code' => 403,
        'body' => 'Forbidden',
        'error' => '',
    ];
};
$forbiddenRes = crmContactSyncCallBridge(
    'https://script.google.com/macros/s/test/exec',
    'secret-123',
    'ping',
    [],
    8,
    $forbiddenTransport
);
assertSameGcClient(false, $forbiddenRes['ok'], 'HTTP 403 returns ok=false');
assertTrueGcClient(str_contains((string)($forbiddenRes['error'] ?? ''), '403'), 'HTTP 403 mentions status code');

$curlErrTransport = static function (string $url, string $jsonBody, int $timeoutSec): array {
    return [
        'http_code' => 0,
        'body' => '',
        'error' => 'Operation timed out after 8000 milliseconds',
    ];
};
$curlErrRes = crmContactSyncCallBridge(
    'https://script.google.com/macros/s/test/exec',
    'secret-123',
    'ping',
    [],
    8,
    $curlErrTransport
);
assertSameGcClient(false, $curlErrRes['ok'], 'curl error returns ok=false');
assertTrueGcClient(str_contains((string)($curlErrRes['error'] ?? ''), 'timed out'), 'curl error preserves message');

// 4. Apps Script file checks
$gsPath = __DIR__ . '/../../docs/google-apps-script/crm-contacts-bridge.gs';
assertTrueGcClient(is_file($gsPath), 'crm-contacts-bridge.gs exists');
$gsSource = file_get_contents($gsPath);
assertTrueGcClient(is_string($gsSource) && $gsSource !== '', 'crm-contacts-bridge.gs readable');

foreach ([
    'People.People.searchContacts',
    'People.People.createContact',
    'People.ContactGroups',
    'BRIDGE_SECRET',
] as $requiredToken) {
    assertTrueGcClient(str_contains((string)$gsSource, $requiredToken), "Apps Script contains {$requiredToken}");
}
assertTrueGcClient(!str_contains((string)$gsSource, 'ContactsApp'), 'Apps Script does not use deprecated ContactsApp');

// 5. Backoff schedule
assertSameGcClient(1, crmContactSyncComputeBackoffMinutes(1), 'backoff attempt 1');
assertSameGcClient(5, crmContactSyncComputeBackoffMinutes(2), 'backoff attempt 2');
assertSameGcClient(15, crmContactSyncComputeBackoffMinutes(3), 'backoff attempt 3');
assertSameGcClient(60, crmContactSyncComputeBackoffMinutes(4), 'backoff attempt 4');
assertSameGcClient(0, crmContactSyncComputeBackoffMinutes(5), 'backoff attempt 5 stops retries');
assertSameGcClient(0, crmContactSyncComputeBackoffMinutes(6), 'backoff attempt 6 stops retries');

// 6. FakeMysqli doubles for crmContactSyncProcessPendingQueue
class FakeClientResult extends mysqli_result
{
    /** @var list<array<string, mixed>> */
    private array $rows;
    private int $index = 0;

    /** @param list<array<string, mixed>> $rows */
    public function __construct(array $rows)
    {
        $this->rows = array_values($rows);
    }

    public function fetch_assoc(): array|null|false
    {
        if (!isset($this->rows[$this->index])) {
            return null;
        }

        return $this->rows[$this->index++];
    }

    public function fetch_all(int $mode = MYSQLI_NUM): array
    {
        return $this->rows;
    }

    public function free(): void
    {
    }
}

class FakeClientStmt extends mysqli_stmt
{
    public string $query;
    /** @var callable */
    private $handler;
    /** @var list<mixed> */
    private array $params = [];
    private int $fakeAffectedRows = 1;

    public function __construct(string $query, callable $handler, int $fakeAffectedRows = 1)
    {
        $this->query = $query;
        $this->handler = $handler;
        $this->fakeAffectedRows = $fakeAffectedRows;
    }

    public function getAffectedRows(): int
    {
        return $this->fakeAffectedRows;
    }

    public function bind_param(string $types, mixed &...$vars): bool
    {
        $this->params = [];
        foreach ($vars as $var) {
            $this->params[] = $var;
        }
        return true;
    }

    public function execute(?array $params = null): bool
    {
        return ($this->handler)($this->query, $this->params);
    }

    public function get_result(): mysqli_result|false
    {
        $res = ($this->handler)($this->query, $this->params, true);
        return $res instanceof mysqli_result ? $res : false;
    }

    #[\ReturnTypeWillChange]
    public function close(): true
    {
        return true;
    }
}

class FakeClientMysqli extends mysqli
{
    public int $lockReturn = 1;
    public bool $lockReleased = false;
    /** @var list<array<string, mixed>> */
    public array $pendingRows = [];
    /** @var list<array{query: string, params: list<mixed>}> */
    public array $executedStatements = [];
    public int $claimAffectedRows = 1;

    public function __construct()
    {
    }

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        if (str_contains($query, 'CREATE TABLE IF NOT EXISTS') || str_contains($query, 'ALTER TABLE')) {
            return true;
        }
        if (str_contains($query, "SHOW COLUMNS FROM crm_google_contacts LIKE 'next_retry_at'")) {
            return new FakeClientResult([['Field' => 'next_retry_at']]);
        }
        if (str_contains($query, 'FROM crm_contact_sync_config')) {
            return new FakeClientResult([
                ['config_key' => 'enabled', 'config_value' => '1'],
                ['config_key' => 'bridge_url', 'config_value' => 'https://script.google.com/macros/s/test/exec'],
                ['config_key' => 'bridge_secret', 'config_value' => 'secret-123'],
                ['config_key' => 'contact_group_name', 'config_value' => 'CRM Prospek'],
                ['config_key' => 'max_batch_per_run', 'config_value' => '20'],
            ]);
        }
        if (str_contains($query, 'GET_LOCK')) {
            return new FakeClientResult([['locked' => $this->lockReturn]]);
        }
        if (str_contains($query, 'RELEASE_LOCK')) {
            $this->lockReleased = true;
            return new FakeClientResult([['released' => 1]]);
        }

        return false;
    }

    public function prepare(string $query): mysqli_stmt|false
    {
        $self = $this;
        $affected = str_contains($query, "SET status = 'syncing'") ? $this->claimAffectedRows : 1;
        return new FakeClientStmt($query, static function (string $sql, array $params, bool $forResult = false) use ($self) {
            if ($forResult && str_contains($sql, 'FROM crm_google_contacts')) {
                return new FakeClientResult($self->pendingRows);
            }
            if (!$forResult) {
                $self->executedStatements[] = ['query' => $sql, 'params' => $params];
            }
            return true;
        }, $affected);
    }
}

// 6a. Queue skips when GET_LOCK returns 0 (concurrent cron lock busy)
$busyConn = new FakeClientMysqli();
$busyConn->lockReturn = 0;
$busyRes = crmContactSyncProcessPendingQueue($busyConn, 10, $okTransport);
assertSameGcClient(false, $busyRes['locked'], 'busy lock reports locked=false');
assertSameGcClient('lock_busy', $busyRes['skipped'] ?? '', 'busy lock reports lock_busy');
assertSameGcClient(0, $busyRes['processed'], 'busy lock processes 0 rows');

// 6b. Retry cap attempts >= 5 sets next_retry_at = NULL and releases lock
$capConn = new FakeClientMysqli();
$capConn->lockReturn = 1;
$capConn->pendingRows = [
    [
        'id' => 42,
        'nowa' => '6281234567890',
        'contact_label' => 'P1 DES/26',
        'push_name' => 'Budi',
        'status' => 'failed',
        'attempts' => 4,
    ],
];

$capRes = crmContactSyncProcessPendingQueue($capConn, 10, $forbiddenTransport);
assertSameGcClient(true, $capRes['locked'], 'cap test acquired lock');
assertSameGcClient(1, $capRes['processed'], 'cap test processed 1 row');
assertSameGcClient(1, $capRes['failed'], 'cap test recorded 1 failure');
assertSameGcClient(true, $capConn->lockReleased, 'cap test released advisory lock in finally');

$foundCapUpdate = false;
foreach ($capConn->executedStatements as $stmtInfo) {
    if (str_contains($stmtInfo['query'], "status = 'failed'") && str_contains($stmtInfo['query'], 'next_retry_at = NULL')) {
        $foundCapUpdate = true;
        assertSameGcClient(5, $stmtInfo['params'][0] ?? null, 'cap update sets attempts=5');
        assertSameGcClient(42, end($stmtInfo['params']), 'cap update targets row id 42');
    }
}
assertTrueGcClient($foundCapUpdate, 'attempts >= 5 sets next_retry_at = NULL');

// 6c. Optimistic claim returns already_claimed and skips bridge when affected_rows === 0
$claimedConn = new FakeClientMysqli();
$claimedConn->claimAffectedRows = 0;
$claimedConn->pendingRows = [
    [
        'id' => 99,
        'nowa' => '6281234567890',
        'contact_label' => 'P2 DES/26',
        'push_name' => 'Ani',
        'status' => 'pending',
        'google_resource_name' => null,
        'attempts' => 0,
    ],
];
$transportCalls = 0;
$countingTransport = static function (string $url, string $jsonBody, int $timeoutSec) use (&$transportCalls): array {
    $transportCalls++;
    return ['http_code' => 200, 'body' => '{"ok":true,"status":"created"}', 'error' => ''];
};
$claimedRes = crmContactSyncDispatchSingle($claimedConn, 99, $countingTransport);
assertSameGcClient('already_claimed', $claimedRes['status'] ?? '', 'affected_rows=0 returns already_claimed');
assertSameGcClient(99, $claimedRes['id'] ?? 0, 'already_claimed includes row id');
assertSameGcClient(0, $transportCalls, 'already_claimed does not invoke bridge transport');

echo "google-contacts-client-test: OK\n";
