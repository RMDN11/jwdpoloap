<?php
declare(strict_types=1);

/**
 * Regression test: Simpan Kontak label composition, prospect-only log/queue, and retry robustness.
 */

require_once __DIR__ . '/../lib/google-contacts-client.php';

function assertSameGcPl($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("{$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertTrueGcPl(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
}

// 1. Label composition: "Nama WA + Nama Default" uses the real sequence label
assertSameGcPl('Irta P1 DES/26', crmContactSyncComposeLabel('wa_default', 'Irta', 'P1 DES/26'), 'wa_default');
assertSameGcPl('Irta P12 DES/26', crmContactSyncComposeLabel('wa_default', '  Irta  ', 'P12 DES/26'), 'wa_default trims');
assertSameGcPl('P3 DES/26', crmContactSyncComposeLabel('wa_default', 'Kak', 'P3 DES/26'), 'placeholder name falls back to default');
assertSameGcPl('P3 DES/26', crmContactSyncComposeLabel('wa_default', '', 'P3 DES/26'), 'empty name falls back to default');
assertSameGcPl('Irta', crmContactSyncComposeLabel('wa', 'Irta', 'P1 DES/26'), 'wa only');
assertSameGcPl('P1 DES/26', crmContactSyncComposeLabel('default', 'Irta', 'P1 DES/26'), 'default only');
assertSameGcPl('Bu Irta Bekasi', crmContactSyncComposeLabel('custom', 'Irta', 'P1 DES/26', ' Bu Irta  Bekasi '), 'custom');
assertSameGcPl('P1 DES/26', crmContactSyncComposeLabel('custom', 'Irta', 'P1 DES/26', ''), 'empty custom falls back to default');

$long = crmContactSyncComposeLabel('wa_default', 'Muhammad Abdurrahman Al Faruq Ramadhan', 'P105 DES/26');
assertTrueGcPl(mb_strlen($long) <= 32, 'long name stays within 32 chars');
assertTrueGcPl(str_ends_with($long, ' P105 DES/26'), 'long name keeps the default suffix intact');
assertSameGcPl("Ummu Sa'id P2 DES/26", crmContactSyncComposeLabel('wa_default', "Ummu Sa'id", 'P2 DES/26'), 'apostrophe name');

// 2. Prospect row filter
$set = ['6281111111111' => true];
assertTrueGcPl(crmContactSyncIsProspectRow(['nowa' => '6281111111111', 'source' => 'webhook'], $set), 'queued number is prospect');
assertTrueGcPl(!crmContactSyncIsProspectRow(['nowa' => '6282222222222', 'source' => 'webhook'], $set), 'generic webhook row is not prospect');
assertTrueGcPl(crmContactSyncIsProspectRow(['nowa' => '6282222222222', 'source' => 'automation_followup'], $set), 'manual save is prospect');
assertTrueGcPl(crmContactSyncIsProspectRow(['nowa' => '6282222222222', 'source' => 'webhook_prospect'], $set), 'webhook prospect is prospect');
assertTrueGcPl(crmContactSyncIsProspectRow(['nowa' => '6282222222222', 'source' => 'webhook'], null), 'unknown set does not filter');

// 3. Fakes
class FakePlResult extends mysqli_result
{
    private array $rows;
    private int $index = 0;

    public function __construct(array $rows)
    {
        $this->rows = array_values($rows);
    }

    public function fetch_assoc(): array|null|false
    {
        return $this->rows[$this->index++] ?? null;
    }

    public function fetch_all(int $mode = MYSQLI_NUM): array
    {
        return $this->rows;
    }

    public function free(): void
    {
    }
}

class FakePlStmt extends mysqli_stmt
{
    /** @var callable */
    private $handler;
    private array $params = [];

    public function __construct(public string $query, callable $handler)
    {
        $this->handler = $handler;
    }

    public function getAffectedRows(): int
    {
        return 1;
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
        return (bool)($this->handler)($this->query, $this->params, false);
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

class FakePlMysqli extends mysqli
{
    public array $contactRows = [];
    public array $queueNumbers = [];
    public array $executed = [];
    public array $queries = [];

    public function __construct()
    {
    }

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        $this->queries[] = $query;
        if (str_contains($query, 'CREATE TABLE IF NOT EXISTS') || str_contains($query, 'ALTER TABLE') || str_starts_with(trim($query), 'UPDATE')) {
            return true;
        }
        if (str_contains($query, 'SHOW COLUMNS')) {
            return new FakePlResult([['Field' => 'next_retry_at']]);
        }
        if (str_contains($query, 'FROM crm_contact_sync_config')) {
            return new FakePlResult([
                ['config_key' => 'enabled', 'config_value' => '1'],
                ['config_key' => 'bridge_url', 'config_value' => 'https://script.google.com/macros/s/test/exec'],
                ['config_key' => 'bridge_secret', 'config_value' => 'secret-123'],
            ]);
        }
        if (str_contains($query, 'GET_LOCK')) {
            return new FakePlResult([['locked' => 1]]);
        }
        if (str_contains($query, 'RELEASE_LOCK')) {
            return new FakePlResult([['released' => 1]]);
        }
        if (str_contains($query, 'FROM crm_automation_queue')) {
            return new FakePlResult(array_map(static fn(string $n): array => ['nowa' => $n], $this->queueNumbers));
        }
        if (str_contains($query, 'FROM crm_google_contacts')) {
            return new FakePlResult($this->contactRows);
        }

        return false;
    }

    public function prepare(string $query): mysqli_stmt|false
    {
        $self = $this;
        return new FakePlStmt($query, static function (string $sql, array $params, bool $forResult) use ($self) {
            if ($forResult) {
                return new FakePlResult(str_contains($sql, 'FROM crm_google_contacts') ? $self->contactRows : []);
            }
            $self->executed[] = ['query' => $sql, 'params' => $params];
            return true;
        });
    }
}

$rows = [
    ['id' => 1, 'nowa' => '6281111111111', 'contact_label' => 'P1 DES/26', 'push_name' => 'A', 'source' => 'webhook', 'status' => 'pending', 'attempts' => 0],
    ['id' => 2, 'nowa' => '6282222222222', 'contact_label' => 'P2 DES/26', 'push_name' => 'B', 'source' => 'webhook', 'status' => 'pending', 'attempts' => 0],
    ['id' => 3, 'nowa' => '6283333333333', 'contact_label' => 'Irta P3 DES/26', 'push_name' => 'Irta', 'source' => 'automation_followup', 'status' => 'failed', 'attempts' => 1],
    ['id' => 4, 'nowa' => '6284444444444', 'contact_label' => 'P4 DES/26', 'push_name' => 'D', 'source' => 'webhook', 'status' => 'synced', 'attempts' => 1],
];

// 3a. Log + counts only include registration prospects
$db = new FakePlMysqli();
$db->contactRows = $rows;
$db->queueNumbers = ['6281111111111', '084444444444'];
$all = crmContactSyncFetchProspectRows($db, 'all', 100);
assertSameGcPl([1, 3, 4], array_map(static fn(array $r): int => (int)$r['id'], $all['rows']), 'log lists only prospect rows');
assertSameGcPl(['total' => 3, 'synced' => 1, 'pending' => 1, 'failed' => 1], $all['counts'], 'counts only prospect rows');
$failedOnly = crmContactSyncFetchProspectRows($db, 'failed', 100);
assertSameGcPl([3], array_map(static fn(array $r): int => (int)$r['id'], $failedOnly['rows']), 'failed filter');
assertSameGcPl(3, $failedOnly['counts']['total'], 'counts stay global under a status filter');

// 3b. Queue processing only dispatches prospects and sends forceLabel for manual saves
$db2 = new FakePlMysqli();
$db2->contactRows = array_slice($rows, 0, 3);
$db2->queueNumbers = ['6281111111111'];
$sent = [];
$transport = static function (string $url, string $jsonBody, int $timeoutSec) use (&$sent): array {
    $sent[] = json_decode($jsonBody, true) + ['_timeout' => $timeoutSec];
    return ['http_code' => 200, 'body' => '{"ok":true,"status":"created","resourceName":"people/c1","bridgeVersion":2}', 'error' => ''];
};
$summary = crmContactSyncProcessPendingQueue($db2, 10, $transport);
assertSameGcPl(2, $summary['processed'], 'only prospect rows are dispatched');
assertSameGcPl(2, $summary['synced'], 'both prospect rows synced');
assertSameGcPl(['P1 DES/26', 'Irta P3 DES/26'], array_column($sent, 'label'), 'labels sent to bridge');
assertSameGcPl([false, true], array_column($sent, 'forceLabel'), 'forceLabel only for manual saves');
assertTrueGcPl($sent[0]['_timeout'] >= 5, 'bridge timeout is not the old 2-8s cut-off');
$reclaimed = false;
foreach ($db2->queries as $q) {
    if (str_contains($q, "status = 'syncing'") && str_contains($q, "SET status = 'pending'")) {
        $reclaimed = true;
    }
}
assertTrueGcPl($reclaimed, 'stale syncing rows are returned to the queue');

// 3c. A throwing transport must not leave the row stuck in syncing
$db3 = new FakePlMysqli();
$res3 = crmContactSyncDispatchRow(
    $db3,
    ['id' => 9, 'nowa' => '6289999999999', 'contact_label' => 'P9 DES/26', 'status' => 'pending', 'attempts' => 0],
    ['bridge_url' => 'https://script.google.com/macros/s/test/exec', 'bridge_secret' => 's'],
    static function (): array {
        throw new RuntimeException('boom');
    }
);
assertSameGcPl('failed', $res3['status'], 'throwing transport is recorded as failed');
$markedFailed = false;
foreach ($db3->executed as $stmtInfo) {
    if (str_contains($stmtInfo['query'], "status = 'failed'")) {
        $markedFailed = true;
    }
}
assertTrueGcPl($markedFailed, 'row is moved out of syncing after an exception');

// 3d. Bridge version/status are surfaced for the manual-save message
$db4 = new FakePlMysqli();
$res4 = crmContactSyncDispatchRow(
    $db4,
    ['id' => 5, 'nowa' => '6285555555555', 'contact_label' => 'Irta P5 DES/26', 'source' => 'automation_followup', 'status' => 'pending', 'attempts' => 0],
    ['bridge_url' => 'https://script.google.com/macros/s/test/exec', 'bridge_secret' => 's'],
    static fn(): array => ['http_code' => 200, 'body' => '{"ok":true,"status":"updated","resourceName":"people/c5","bridgeVersion":2}', 'error' => '']
);
assertSameGcPl(true, $res4['ok'], 'updated counts as success');
assertSameGcPl('synced', $res4['status'], 'updated maps to synced');
assertSameGcPl('updated', $res4['bridge_status'], 'bridge status surfaced');
assertSameGcPl(2, $res4['bridge_version'], 'bridge version surfaced');

// 3e. Webhook auto-save is limited to registration prospects
$db5 = new FakePlMysqli();
$skip = crmContactSyncEnqueueFromWebhook($db5, ['phone' => '081234500000', 'message' => 'halo', 'require_prospect' => true]);
assertSameGcPl('skipped', $skip['status'], 'non-prospect inbound chat is not queued');
assertSameGcPl('not_prospect', $skip['reason'] ?? '', 'skip reason is not_prospect');

// 4. Wiring checks
$action = (string)file_get_contents(__DIR__ . '/../actions/automation-followup.php');
assertTrueGcPl(!str_contains($action, "empty(\$enq['ok'])"), 'save action no longer reads the non-existent ok key');
assertTrueGcPl(str_contains($action, "['queued', 'already_queued']"), 'save action checks the real enqueue statuses');
assertTrueGcPl(str_contains($action, 'crmContactSyncComposeLabel'), 'save action composes the label on the server');

$page = (string)file_get_contents(__DIR__ . '/../pages/automation-followup.php');
assertTrueGcPl(str_contains($page, 'name="label_mode"'), 'modal posts label_mode');
assertTrueGcPl(!str_contains($page, "'P1 ' + months"), 'modal no longer hardcodes P1');
assertTrueGcPl(str_contains($page, 'onclick="crmOpenSaveContactModal(this)"'), 'modal opens from data attributes (safe for apostrophes)');

$gcAction = (string)file_get_contents(__DIR__ . '/../actions/google-contacts.php');
assertTrueGcPl(str_contains($gcAction, 'attempts = 0'), 'retry_failed resets attempts');
assertTrueGcPl(!str_contains($gcAction, "\$bf['enqueued']"), 'backfill flash uses the real queued key');

$webhook = (string)file_get_contents(__DIR__ . '/../../webhook.php');
assertTrueGcPl(str_contains($webhook, "'require_prospect' => true"), 'webhook only auto-saves prospects');

$gs = (string)file_get_contents(__DIR__ . '/../../docs/google-apps-script/crm-contacts-bridge.gs');
assertTrueGcPl(str_contains($gs, 'People.People.updateContact') && str_contains($gs, 'forceLabel'), 'bridge can rename existing contacts');

echo "google-contacts-prospect-label-test: OK\n";
