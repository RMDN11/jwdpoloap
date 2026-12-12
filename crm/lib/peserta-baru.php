<?php
declare(strict_types=1);

/**
 * Helper halaman "Peserta Baru": peserta di CSV yang kolom "Kelas / Grup"-nya
 * masih "Antrean (Belum ada kelas)". Semua fungsi murni (tanpa database).
 */

const CRM_PB_CONTACT_GROUP = 'Peserta Baru';

/** True bila Kelas / Grup berawalan "Antrean" (juga "Antrian"), tanpa peduli huruf besar-kecil. */
function crmPbIsAntrean(string $kelasGrup): bool
{
    return preg_match('/^\s*antr[ei]an\b/iu', $kelasGrup) === 1;
}

/** Nomor WA -> 62xxxxxxxxxx, atau string kosong bila tidak masuk akal. */
function crmPbNormalizePhone(string $raw): string
{
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    if ($digits === '') return '';

    if (str_starts_with($digits, '620')) {
        $digits = '62' . substr($digits, 3);
    } elseif (str_starts_with($digits, '0')) {
        $digits = '62' . substr($digits, 1);
    } elseif (str_starts_with($digits, '8')) {
        $digits = '62' . $digits;
    }

    $len = strlen($digits);
    return ($len >= 9 && $len <= 15) ? $digits : '';
}

function crmPbNormalizeGender(string $raw): string
{
    $v = mb_strtolower(trim($raw));
    if ($v === '') return 'Tidak diisi';
    if (preg_match('/^(l\b|laki|pria|ikhwan|putra|male|m\b)/u', $v)) return 'Laki-laki';
    if (preg_match('/^(p\b|perempuan|wanita|akhwat|putri|female|f\b)/u', $v)) return 'Perempuan';
    return 'Tidak diisi';
}

function crmPbCollapse(string $value): string
{
    return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
}

/** Tambah nilai ke daftar bila belum ada (tanpa peduli huruf besar-kecil). */
function crmPbPushUnique(array &$list, string $value): void
{
    $value = crmPbCollapse($value);
    if ($value === '') return;
    foreach ($list as $item) {
        if (mb_strtolower($item) === mb_strtolower($value)) return;
    }
    $list[] = $value;
}

/** Ganti {nama}/[nama] dan {wali}/[wali]. */
function crmPbRenderMessage(string $template, string $nama, string $wali): string
{
    $wali = $wali !== '' ? $wali : $nama;
    return str_ireplace(
        ['{nama}', '[nama]', '{wali}', '[wali]'],
        [$nama, $nama, $wali, $wali],
        $template
    );
}

/**
 * Ambil peserta antrean dari baris CSV (hasil crmReminderCsvParse),
 * kelompokkan per nomor WA (satu wali dengan beberapa anak = satu kontak),
 * dan hitung ringkasan.
 *
 * @return array{entries: array<int, array<string, mixed>>, stats: array<string, mixed>}
 */
function crmPbBuild(array $csvRows): array
{
    $entries = [];
    $index = [];
    $perPeriode = [];
    $perGender = ['Laki-laki' => 0, 'Perempuan' => 0, 'Tidak diisi' => 0];
    $totalMurid = 0;

    foreach ($csvRows as $row) {
        if (!crmPbIsAntrean((string)($row['kelas_grup'] ?? ''))) continue;

        $totalMurid++;
        $nama = crmPbCollapse((string)($row['nama_murid'] ?? ''));
        $wali = crmPbCollapse((string)($row['nama_wali'] ?? ''));
        $periode = crmPbCollapse((string)($row['periode_level'] ?? ''));
        $periode = $periode !== '' ? $periode : 'Tidak diisi';
        $gender = crmPbNormalizeGender((string)($row['jenis_kelamin'] ?? ''));
        $wa = crmPbNormalizePhone((string)($row['whatsapp_wali'] ?? ''));

        $perPeriode[$periode] = ($perPeriode[$periode] ?? 0) + 1;
        $perGender[$gender]++;

        $key = $wa !== '' ? 'wa:' . $wa : 'row:' . (int)($row['source_row'] ?? $totalMurid);
        if (!isset($index[$key])) {
            $index[$key] = count($entries);
            $entries[] = [
                'key' => $key,
                'wa' => $wa,
                'wa_raw' => (string)($row['whatsapp_wali'] ?? ''),
                'murid' => [],
                'wali' => [],
                'periode' => [],
                'gender' => [],
            ];
        }
        $e = &$entries[$index[$key]];
        crmPbPushUnique($e['murid'], $nama);
        crmPbPushUnique($e['wali'], $wali);
        crmPbPushUnique($e['periode'], $periode);
        crmPbPushUnique($e['gender'], $gender);
        unset($e);
    }

    foreach ($entries as &$e) {
        $e['nama'] = implode(' & ', $e['murid']);
        $e['nama_wali'] = $e['wali'] ? implode(' & ', $e['wali']) : $e['nama'];
    }
    unset($e);

    usort($entries, static fn(array $a, array $b): int => strcasecmp((string)$a['nama'], (string)$b['nama']));

    arsort($perPeriode);
    $withoutPhone = 0;
    foreach ($entries as $e) {
        if ($e['wa'] === '') $withoutPhone++;
    }

    return [
        'entries' => $entries,
        'stats' => [
            'total_murid' => $totalMurid,
            'total_kontak' => count($entries),
            'tanpa_nomor' => $withoutPhone,
            'per_periode' => $perPeriode,
            'per_gender' => $perGender,
        ],
    ];
}
