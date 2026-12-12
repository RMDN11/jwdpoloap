<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/reminder-csv.php';
require_once __DIR__ . '/../lib/peserta-baru.php';

function pbExpect($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' | expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}

pbExpect(true, crmPbIsAntrean('Antrean (Belum ada kelas)'), 'Antrean label');
pbExpect(true, crmPbIsAntrean('  antrean'), 'Antrean case/space');
pbExpect(false, crmPbIsAntrean('Kelas A1'), 'Kelas biasa bukan antrean');
pbExpect(false, crmPbIsAntrean('Non-antrean'), 'Awalan harus Antrean');

pbExpect('6281234567890', crmPbNormalizePhone('0812-3456-7890'), 'Normalisasi 08');
pbExpect('6281234567890', crmPbNormalizePhone('+62 812 3456 7890'), 'Normalisasi +62');
pbExpect('6281234567890', crmPbNormalizePhone('6208123456789' . '0'), 'Normalisasi 620');
pbExpect('6281234567890', crmPbNormalizePhone('81234567890'), 'Normalisasi tanpa awalan');
pbExpect('', crmPbNormalizePhone('-'), 'Nomor kosong');
pbExpect('', crmPbNormalizePhone('0812'), 'Nomor terlalu pendek');

pbExpect('Laki-laki', crmPbNormalizeGender('Laki-laki'), 'gender L');
pbExpect('Laki-laki', crmPbNormalizeGender('L'), 'gender L singkat');
pbExpect('Perempuan', crmPbNormalizeGender('Perempuan'), 'gender P');
pbExpect('Perempuan', crmPbNormalizeGender('p'), 'gender P singkat');
pbExpect('Tidak diisi', crmPbNormalizeGender(''), 'gender kosong');

pbExpect("Halo Ali, Bu Siti & Ali", crmPbRenderMessage('Halo {nama}, Bu {wali} & [nama]', 'Ali', 'Siti'), 'placeholder');
pbExpect('Halo Ali, Ali', crmPbRenderMessage('Halo {NAMA}, {wali}', 'Ali', ''), 'wali kosong -> nama');

$csv = tempnam(sys_get_temp_dir(), 'pb');
$h = ['Program','Periode / Level','Kelas / Grup','Tutor Pengajar','Nama Murid','Jenis Kelamin','Nama Wali','WhatsApp Wali','Email Wali','Status Siswa','Jatah Per Minggu','Jatah Per Hari','Sesi Selesai','Total Sesi Program','Progress (%)'];
$mk = fn($periode, $kelas, $nama, $jk, $wali, $wa) => ['Tahfidz', $periode, $kelas, 'X', $nama, $jk, $wali, $wa, '', 'Aktif (ON)', '', '', '', '', ''];
$rows = [
    $h,
    $mk('Level 1', 'Antrean (Belum ada kelas)', 'Ali', 'Laki-laki', 'Siti', '081234567890'),
    $mk('Level 1', 'Antrean (Belum ada kelas)', 'Aisyah', 'Perempuan', 'Siti', '+6281234567890'),
    $mk('Level 2', 'Antrean (Belum ada kelas)', 'Budi', 'L', 'Rina', '0899000111222'),
    $mk('Level 2', 'Antrean (Belum ada kelas)', 'Cici', '', '', ''),
    $mk('Level 2', 'Kelas A1', 'Dedi', 'L', 'Eka', '0877111222333'),
];
$fh = fopen($csv, 'wb');
foreach ($rows as $r) fputcsv($fh, $r, ',', '"', '');
fclose($fh);

$parsed = crmReminderCsvParse($csv, 5000, false)['rows'];
unlink($csv);
$built = crmPbBuild($parsed);
$s = $built['stats'];

pbExpect(4, $s['total_murid'], 'total murid antrean');
pbExpect(3, $s['total_kontak'], 'dua anak satu wali = satu kontak, plus tanpa nomor');
pbExpect(1, $s['tanpa_nomor'], 'tanpa nomor');
pbExpect(['Level 1' => 2, 'Level 2' => 2], $s['per_periode'], 'per periode');
pbExpect(['Laki-laki' => 2, 'Perempuan' => 1, 'Tidak diisi' => 1], $s['per_gender'], 'per gender');

$byWa = [];
foreach ($built['entries'] as $e) $byWa[$e['wa']] = $e;
pbExpect('Ali & Aisyah', $byWa['6281234567890']['nama'], 'nama gabungan satu wali');
pbExpect('Siti', $byWa['6281234567890']['nama_wali'], 'nama wali');
pbExpect('Cici', $byWa['']['nama_wali'], 'wali kosong fallback ke nama murid');

echo "peserta-baru tests OK\n";
