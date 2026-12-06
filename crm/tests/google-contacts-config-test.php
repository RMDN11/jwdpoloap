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

echo "google-contacts-config-test: OK\n";
