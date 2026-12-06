<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/google-contacts.php';

function assertSameGc($expected, $actual, string $label): void {
    if ($expected !== $actual) {
        throw new RuntimeException("{$label}: expected " . var_export($expected, true) . ", got " . var_export($actual, true));
    }
}

// 1. Phone normalization & validation
assertSameGc('6281234567890', crmContactSyncNormalizePhone('0812-3456-7890'), 'local 08');
assertSameGc('6281234567890', crmContactSyncNormalizePhone('+62 812 3456 7890'), 'plus 62');
assertSameGc('6281234567890', crmContactSyncNormalizePhone('62081234567890'), '620 prefix');
assertSameGc('6281234567890', crmContactSyncNormalizePhone('6281234567890@s.whatsapp.net'), 'jid suffix');
assertSameGc('', crmContactSyncNormalizePhone('12345'), 'too short');
assertSameGc('', crmContactSyncNormalizePhone('24823206409022701234'), 'too long');
assertSameGc('', crmContactSyncNormalizePhone('123456@lid'), 'raw lid rejected');
assertSameGc('', crmContactSyncNormalizePhone('120363012345@g.us'), 'group jid rejected');
assertSameGc('+6281234567890', crmContactSyncFormatPhonePlus('6281234567890'), 'plus prefix');
assertSameGc('', crmContactSyncFormatPhonePlus(''), 'empty plus prefix');

// 2. Indonesian month formatting
$tsDec = strtotime('2026-12-05 08:00:00 Asia/Jakarta');
assertSameGc('202612', crmContactSyncPeriodKey($tsDec), 'period key Dec 2026');
assertSameGc('P1 DES/26', crmContactSyncFormatLabel(1, '202612'), 'P1 DES/26');
assertSameGc('P42 AGU/27', crmContactSyncFormatLabel(42, '202708'), 'P42 AGU/27');
assertSameGc('P3 MEI/26', crmContactSyncFormatLabel(3, '202605'), 'P3 MEI/26');
assertSameGc('P7 OKT/26', crmContactSyncFormatLabel(7, '202610'), 'P7 OKT/26');

// 3. Eligibility & guardrail checks with lightweight FakeMysqli
class FakeMysqli extends mysqli {
    public function __construct() {}
    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool {
        return false;
    }
    public function prepare(string $query): mysqli_stmt|false {
        return false;
    }
}

$conn = new FakeMysqli();
$baseConfig = [
    'enabled' => true,
    'skip_existing_peserta' => true,
];

$disabled = crmContactSyncEvaluateEligibility($conn, ['phone' => '081234567890'], ['enabled' => false]);
assertSameGc(false, $disabled['eligible'], 'disabled config rejected');
assertSameGc('disabled', $disabled['reason'], 'disabled reason');

$fromMe = crmContactSyncEvaluateEligibility($conn, ['phone' => '081234567890', 'is_from_me' => true], $baseConfig);
assertSameGc(false, $fromMe['eligible'], 'from_me rejected');
assertSameGc('from_me', $fromMe['reason'], 'from_me reason');

$group = crmContactSyncEvaluateEligibility($conn, ['phone' => '081234567890', 'is_group' => true], $baseConfig);
assertSameGc(false, $group['eligible'], 'group rejected');
assertSameGc('group', $group['reason'], 'group reason');

$lid = crmContactSyncEvaluateEligibility($conn, ['phone' => '123456789012@lid'], $baseConfig);
assertSameGc(false, $lid['eligible'], 'lid rejected');
assertSameGc('invalid_phone', $lid['reason'], 'lid invalid_phone reason');

$operational = crmContactSyncEvaluateEligibility($conn, ['phone' => '088223053149'], $baseConfig);
assertSameGc(false, $operational['eligible'], 'operational number rejected');

$eligible = crmContactSyncEvaluateEligibility($conn, ['phone' => '0812-3456-7890', 'is_from_me' => false, 'is_group' => false], $baseConfig);
assertSameGc(true, $eligible['eligible'], 'valid inbound number eligible');
assertSameGc('ok', $eligible['reason'], 'eligible reason');
assertSameGc('6281234567890', $eligible['nowa'], 'eligible normalized nowa');

// 4. Schema DDL tokens exist in google-contacts.php
$configSource = file_get_contents(__DIR__ . '/../config/google-contacts.php');
if ($configSource === false) {
    throw new RuntimeException('Unable to read crm/config/google-contacts.php');
}
foreach ([
    'crm_contact_sequences',
    'crm_google_contacts',
    'crm_contact_sync_config',
    'UNIQUE KEY uniq_period_seq',
    'UNIQUE KEY uniq_nowa',
    'LAST_INSERT_ID',
] as $token) {
    if (!str_contains($configSource, $token)) {
        throw new RuntimeException("Missing schema/sequence token: {$token}");
    }
}

// 5. Config defaults & normalization
$defaultCfg = crmContactSyncGetConfig($conn);
assertSameGc(0, $defaultCfg['enabled'], 'default enabled');
assertSameGc('', $defaultCfg['bridge_url'], 'default bridge_url');
assertSameGc('', $defaultCfg['bridge_secret'], 'default bridge_secret');
assertSameGc('CRM Prospek', $defaultCfg['contact_group_name'], 'default contact_group_name');
assertSameGc(0, $defaultCfg['skip_existing_peserta'], 'default skip_existing_peserta');
assertSameGc(20, $defaultCfg['max_batch_per_run'], 'default max_batch_per_run');
assertSameGc(1, $defaultCfg['fast_dispatch'], 'default fast_dispatch');

$normalizedCfg = crmContactSyncNormalizeConfigInput([
    'enabled' => '1',
    'bridge_url' => ' https://example.com/bridge ',
    'contact_group_name' => '',
    'skip_existing_peserta' => '1',
    'max_batch_per_run' => '500',
    'fast_dispatch' => '0',
]);
assertSameGc(1, $normalizedCfg['enabled'], 'normalized enabled');
assertSameGc('https://example.com/bridge', $normalizedCfg['bridge_url'], 'normalized bridge_url');
assertSameGc('CRM Prospek', $normalizedCfg['contact_group_name'], 'empty group falls back to default');
assertSameGc(1, $normalizedCfg['skip_existing_peserta'], 'normalized skip_existing_peserta');
assertSameGc(200, $normalizedCfg['max_batch_per_run'], 'clamped max_batch_per_run');
assertSameGc(0, $normalizedCfg['fast_dispatch'], 'normalized fast_dispatch');

// 6. vCard builder escaping
$vcard = crmContactSyncBuildVcard([
    [
        'contact_label' => 'P1 DES/26',
        'nowa' => '6281234567890',
        'push_name' => "Budi;\nTest, LLC\\1",
    ],
]);
foreach ([
    'BEGIN:VCARD',
    'VERSION:3.0',
    'FN:P1 DES/26',
    'TEL;TYPE=CELL:+6281234567890',
    'NOTE:Nama WhatsApp: Budi\;\nTest\, LLC\\\\1',
    'END:VCARD',
] as $expectedLine) {
    if (!str_contains($vcard, $expectedLine)) {
        throw new RuntimeException("vCard missing expected line: {$expectedLine}\nGot:\n{$vcard}");
    }
}

// 7. In-memory FakeMysqli stateful harness for atomic sequence, enqueue idempotency & backfill
class StatefulFakeResult extends mysqli_result {
    /** @var list<array<string, mixed>> */
    private array $rows;
    private int $cursor = 0;

    /** @param list<array<string, mixed>> $rows */
    public function __construct(array $rows) {
        $this->rows = array_values($rows);
    }

    public function fetch_assoc(): array|null|false {
        if ($this->cursor >= count($this->rows)) {
            return null;
        }
        return $this->rows[$this->cursor++];
    }

    public function fetch_all(int $mode = MYSQLI_NUM): array {
        return $this->rows;
    }

    public function free(): void {}
}

class StatefulFakeStmt extends mysqli_stmt {
    private StatefulFakeMysqli $db;
    private string $sql;
    /** @var array<int, mixed> */
    private array $params = [];
    /** @var list<array<string, mixed>> */
    private array $resultRows = [];

    public function __construct(StatefulFakeMysqli $db, string $sql) {
        $this->db = $db;
        $this->sql = $sql;
    }

    public function bind_param(string $types, mixed &...$vars): bool {
        $this->params = $vars;
        return true;
    }

    public function execute(?array $params = null): bool {
        if ($params !== null) {
            $this->params = $params;
        }
        $this->resultRows = $this->db->executePrepared($this->sql, $this->params);
        return true;
    }

    public function get_result(): mysqli_result|false {
        return new StatefulFakeResult($this->resultRows);
    }

    public function close(): true {
        return true;
    }
}

class StatefulFakeMysqli extends mysqli {
    public array $sequences = [];
    public array $contacts = [];
    public array $config = [];
    public array $conversations = [];
    public int $lastInsertId = 0;
    public int $nextContactId = 1;
    public bool $inTransaction = false;

    public function __construct() {}

    public function begin_transaction(int $flags = 0, ?string $name = null): bool {
        $this->inTransaction = true;
        return true;
    }

    public function commit(int $flags = 0, ?string $name = null): bool {
        $this->inTransaction = false;
        return true;
    }

    public function rollback(int $flags = 0, ?string $name = null): bool {
        $this->inTransaction = false;
        return true;
    }

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool {
        if (str_contains($query, 'CREATE TABLE IF NOT EXISTS')) {
            return true;
        }
        if (str_contains($query, 'SELECT LAST_INSERT_ID() AS seq_no')) {
            return new StatefulFakeResult([['seq_no' => $this->lastInsertId]]);
        }
        if (str_contains($query, 'FROM crm_contact_sync_config')) {
            $rows = [];
            foreach ($this->config as $k => $v) {
                $rows[] = ['config_key' => $k, 'config_value' => $v];
            }
            return new StatefulFakeResult($rows);
        }
        if (str_starts_with(trim($query), 'SHOW TABLES LIKE')) {
            return new StatefulFakeResult([]);
        }
        return false;
    }

    public function prepare(string $query): mysqli_stmt|false {
        return new StatefulFakeStmt($this, $query);
    }

    /** @return list<array<string, mixed>> */
    public function executePrepared(string $sql, array $params): array {
        $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;
        if (str_contains($sql, 'INSERT INTO crm_contact_sequences')) {
            $periodKey = (string)$params[0];
            if (!isset($this->sequences[$periodKey])) {
                $this->sequences[$periodKey] = 1;
            } else {
                $this->sequences[$periodKey]++;
            }
            $this->lastInsertId = $this->sequences[$periodKey];
            return [];
        }

        if (str_contains($sql, 'FROM crm_google_contacts WHERE nowa = ?')) {
            $nowa = (string)$params[0];
            foreach ($this->contacts as $row) {
                if ($row['nowa'] === $nowa) {
                    return [$row];
                }
            }
            return [];
        }

        if (str_contains($sql, 'INSERT INTO crm_google_contacts')) {
            $id = $this->nextContactId++;
            $this->lastInsertId = $id;
            $this->contacts[] = [
                'id' => $id,
                'nowa' => (string)$params[0],
                'period_key' => (string)$params[1],
                'seq_no' => (int)$params[2],
                'contact_label' => (string)$params[3],
                'push_name' => $params[4],
                'source' => (string)$params[5],
                'status' => 'pending',
            ];
            return [];
        }

        if (str_contains($sql, 'INSERT INTO crm_contact_sync_config')) {
            $this->config[(string)$params[0]] = (string)$params[1];
            return [];
        }

        if (str_contains($sql, 'FROM crm_conversations')) {
            $afterId = (int)($params[0] ?? 0);
            $limit = (int)($params[1] ?? 50);
            $existing = array_column($this->contacts, 'nowa');
            $convs = $this->conversations;
            usort($convs, static fn(array $a, array $b): int => ((int)$a['id']) <=> ((int)$b['id']));
            $out = [];
            foreach ($convs as $conv) {
                if ((int)$conv['id'] > $afterId && !in_array($conv['nowa'], $existing, true)) {
                    $out[] = $conv;
                    if (count($out) >= $limit) {
                        break;
                    }
                }
            }
            return $out;
        }

        return [];
    }
}

$db = new StatefulFakeMysqli();
assertSameGc(true, crmContactSyncEnsureTables($db), 'ensure tables returns true');

$seq1 = crmContactSyncAllocateSequence($db, '202612');
$seq2 = crmContactSyncAllocateSequence($db, '202612');
$seqOther = crmContactSyncAllocateSequence($db, '202701');
assertSameGc(1, $seq1, 'first seq in 202612 is 1');
assertSameGc(2, $seq2, 'second seq in 202612 is 2');
assertSameGc(1, $seqOther, 'first seq in 202701 resets to 1');

$enq1 = crmContactSyncEnqueue($db, '0812-3456-7890', 'Budi', 'webhook', $tsDec);
assertSameGc('queued', $enq1['status'], 'first enqueue is queued');
assertSameGc('P3 DES/26', $enq1['contact_label'], 'label uses allocated seq 3 for 202612');

$enq2 = crmContactSyncEnqueue($db, '+6281234567890', 'Budi', 'webhook', $tsDec);
assertSameGc('already_queued', $enq2['status'], 'duplicate phone returns already_queued');
assertSameGc('P3 DES/26', $enq2['contact_label'], 'duplicate keeps original label');

crmContactSyncSaveConfig($db, ['enabled' => 1, 'contact_group_name' => 'Prospek JWD']);
$savedCfg = crmContactSyncGetConfig($db);
assertSameGc(1, $savedCfg['enabled'], 'saved enabled persisted');
assertSameGc('Prospek JWD', $savedCfg['contact_group_name'], 'saved group persisted');

$whSkip = crmContactSyncEnqueueFromWebhook($db, ['phone' => '081234567890', 'is_from_me' => true]);
assertSameGc('skipped', $whSkip['status'], 'webhook from_me skipped');

$whOk = crmContactSyncEnqueueFromWebhook($db, ['phone' => '081999888777', 'push_name' => 'Siti', 'timestamp' => $tsDec]);
assertSameGc('queued', $whOk['status'], 'webhook valid inbound queued');
assertSameGc('P4 DES/26', $whOk['contact_label'], 'webhook gets P4 DES/26');

$db->conversations = [
    ['id' => 1, 'nowa' => '6285511223344', 'nama' => 'Ahmad', 'created_at' => '2026-10-15 10:00:00'],
    ['id' => 2, 'nowa' => '6288223053149', 'nama' => 'Ops', 'created_at' => '2026-10-16 10:00:00'],
];
$backfill = crmContactSyncBackfillBatch($db, 10);
assertSameGc(1, $backfill['queued'], 'backfill queued 1 valid conversation');
assertSameGc(1, $backfill['skipped'], 'backfill skipped 1 operational number');
assertSameGc(2, $backfill['last_id'], 'backfill returns last_id cursor');
$ahmad = array_values(array_filter($db->contacts, static fn(array $c): bool => $c['nowa'] === '6285511223344'));
assertSameGc('P1 OKT/26', $ahmad[0]['contact_label'] ?? '', 'backfill uses historical created_at month');

// 8. Backfill cursor pagination advances past >= limit leading skipped rows without starvation
$db2 = new StatefulFakeMysqli();
$db2->conversations = [
    ['id' => 10, 'nowa' => '12345@lid', 'nama' => 'Lid 1', 'created_at' => '2026-11-01 09:00:00'],
    ['id' => 11, 'nowa' => '12345', 'nama' => 'Short', 'created_at' => '2026-11-02 09:00:00'],
    ['id' => 12, 'nowa' => '6288223053149', 'nama' => 'Ops', 'created_at' => '2026-11-03 09:00:00'],
    ['id' => 13, 'nowa' => '6281111111111', 'nama' => 'Valid 1', 'created_at' => '2026-11-04 09:00:00'],
    ['id' => 14, 'nowa' => '6282222222222', 'nama' => 'Valid 2', 'created_at' => '2026-11-05 09:00:00'],
    ['id' => 15, 'nowa' => '6283333333333', 'nama' => 'Valid 3', 'created_at' => '2026-11-06 09:00:00'],
];
$batch1 = crmContactSyncBackfillBatch($db2, 2);
assertSameGc(2, $batch1['queued'], 'batch 1 queues 2 valid rows past 3 skipped rows');
assertSameGc(3, $batch1['skipped'], 'batch 1 skips 3 leading invalid/ops rows');
assertSameGc(14, $batch1['last_id'], 'batch 1 cursor stops at id 14');

$batch2 = crmContactSyncBackfillBatch($db2, 2, $batch1['last_id']);
assertSameGc(1, $batch2['queued'], 'batch 2 resumes from cursor and queues remaining valid row');
assertSameGc(15, $batch2['last_id'], 'batch 2 cursor advances to id 15');

echo "google-contacts-config-test: OK\n";
