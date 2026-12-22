-- Balasan otomatis untuk tombol CTA landing page yang pilihannya sudah jelas.
-- Alur: konfirmasi pilihan + harga -> info pembayaran -> (setelah bayar) link form data diri -> grup Central -> download aplikasi Jawwada.
-- Rule langsung AKTIF (is_active = 1). Nonaktifkan dari CRM > Auto Reply bila perlu.
-- Aman dijalankan ulang: rule dengan keyword sama tidak diduplikasi.

INSERT INTO auto_reply_rules (keyword, reply, priority, is_active, created_at)
SELECT 'saya ingin daftar kelas menghafal pemula dengan paket normal', '{Alhamdulillah|Masyaallah|Bismillah}, terima kasih kak {nama} sudah memilih Kelas Menghafal Pemula - Paket Normal 😊

Rinciannya:
• 20 sesi private 1-on-1 per bulan, ±10 menit/sesi
• Kelas: tahap awal: talaqqi & tahsin dulu, lalu mulai menghafal bertahap
• Biaya: Rp135.000/bulan

Kalau pilihannya sudah mantap, kakak bisa langsung lanjut ke pembayaran ya:
💳 Nomor rekening:
BSI 2222027031 a.n. JAWWADA QURAN
BCA 2763048101 a.n. Muhammad Rakhil
[SPLIT]
Setelah pembayaran, kakak akan kami kirimi link form data diri 📝. Kalau form sudah terisi, kakak kami masukkan ke grup Central Jawwada untuk info lanjutan (jadwal, penempatan ustadz/ustadzah, dan arahan belajar).

Jangan lupa juga download aplikasi Jawwada ya kak, untuk memantau progres belajarnya: 
🍎 iPhone: https://apps.apple.com/id/app/jawwada/id6760283605
🤖 Android: https://play.google.com/store/apps/details?id=com.dna.jawwada

Kalau sudah transfer, kirim bukti pembayarannya di chat ini ya kak 🙏', 905, 1, NOW()
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM auto_reply_rules WHERE keyword = 'saya ingin daftar kelas menghafal pemula dengan paket normal');

INSERT INTO auto_reply_rules (keyword, reply, priority, is_active, created_at)
SELECT 'saya ingin daftar kelas menghafal pemula dengan paket intensif', '{Alhamdulillah|Masyaallah|Bismillah}, terima kasih kak {nama} sudah memilih Kelas Menghafal Pemula - Paket Intensif 😊

Rinciannya:
• 40 sesi private 1-on-1 per bulan (2 sesi/hari), ±20 menit/hari
• Kelas: tahap awal: talaqqi & tahsin dulu, lalu mulai menghafal bertahap
• Biaya: Rp245.000/bulan

Kalau pilihannya sudah mantap, kakak bisa langsung lanjut ke pembayaran ya:
💳 Nomor rekening:
BSI 2222027031 a.n. JAWWADA QURAN
BCA 2763048101 a.n. Muhammad Rakhil
[SPLIT]
Setelah pembayaran, kakak akan kami kirimi link form data diri 📝. Kalau form sudah terisi, kakak kami masukkan ke grup Central Jawwada untuk info lanjutan (jadwal, penempatan ustadz/ustadzah, dan arahan belajar).

Jangan lupa juga download aplikasi Jawwada ya kak, untuk memantau progres belajarnya: 
🍎 iPhone: https://apps.apple.com/id/app/jawwada/id6760283605
🤖 Android: https://play.google.com/store/apps/details?id=com.dna.jawwada

Kalau sudah transfer, kirim bukti pembayarannya di chat ini ya kak 🙏', 905, 1, NOW()
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM auto_reply_rules WHERE keyword = 'saya ingin daftar kelas menghafal pemula dengan paket intensif');

INSERT INTO auto_reply_rules (keyword, reply, priority, is_active, created_at)
SELECT 'saya ingin daftar kelas menghafal lanjutan dengan paket normal', '{Alhamdulillah|Masyaallah|Bismillah}, terima kasih kak {nama} sudah memilih Kelas Menghafal Lanjutan - Paket Normal 😊

Rinciannya:
• 20 sesi private 1-on-1 per bulan, ±10 menit/sesi
• Kelas: fokus menambah hafalan baru + muroja''ah
• Biaya: Rp135.000/bulan

Kalau pilihannya sudah mantap, kakak bisa langsung lanjut ke pembayaran ya:
💳 Nomor rekening:
BSI 2222027031 a.n. JAWWADA QURAN
BCA 2763048101 a.n. Muhammad Rakhil
[SPLIT]
Setelah pembayaran, kakak akan kami kirimi link form data diri 📝. Kalau form sudah terisi, kakak kami masukkan ke grup Central Jawwada untuk info lanjutan (jadwal, penempatan ustadz/ustadzah, dan arahan belajar).

Jangan lupa juga download aplikasi Jawwada ya kak, untuk memantau progres belajarnya: 
🍎 iPhone: https://apps.apple.com/id/app/jawwada/id6760283605
🤖 Android: https://play.google.com/store/apps/details?id=com.dna.jawwada

Kalau sudah transfer, kirim bukti pembayarannya di chat ini ya kak 🙏', 905, 1, NOW()
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM auto_reply_rules WHERE keyword = 'saya ingin daftar kelas menghafal lanjutan dengan paket normal');

INSERT INTO auto_reply_rules (keyword, reply, priority, is_active, created_at)
SELECT 'saya ingin daftar kelas menghafal lanjutan dengan paket intensif', '{Alhamdulillah|Masyaallah|Bismillah}, terima kasih kak {nama} sudah memilih Kelas Menghafal Lanjutan - Paket Intensif 😊

Rinciannya:
• 40 sesi private 1-on-1 per bulan (2 sesi/hari), ±20 menit/hari
• Kelas: fokus menambah hafalan baru + muroja''ah
• Biaya: Rp245.000/bulan

Kalau pilihannya sudah mantap, kakak bisa langsung lanjut ke pembayaran ya:
💳 Nomor rekening:
BSI 2222027031 a.n. JAWWADA QURAN
BCA 2763048101 a.n. Muhammad Rakhil
[SPLIT]
Setelah pembayaran, kakak akan kami kirimi link form data diri 📝. Kalau form sudah terisi, kakak kami masukkan ke grup Central Jawwada untuk info lanjutan (jadwal, penempatan ustadz/ustadzah, dan arahan belajar).

Jangan lupa juga download aplikasi Jawwada ya kak, untuk memantau progres belajarnya: 
🍎 iPhone: https://apps.apple.com/id/app/jawwada/id6760283605
🤖 Android: https://play.google.com/store/apps/details?id=com.dna.jawwada

Kalau sudah transfer, kirim bukti pembayarannya di chat ini ya kak 🙏', 905, 1, NOW()
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM auto_reply_rules WHERE keyword = 'saya ingin daftar kelas menghafal lanjutan dengan paket intensif');

INSERT INTO auto_reply_rules (keyword, reply, priority, is_active, created_at)
SELECT 'saya ingin daftar kelas penguatan hafalan dengan paket normal', '{Alhamdulillah|Masyaallah|Bismillah}, terima kasih kak {nama} sudah memilih Kelas Penguatan Hafalan - Paket Normal 😊

Rinciannya:
• 20 sesi private 1-on-1 per bulan, ±10 menit/sesi
• Kelas: fokus muroja''ah untuk menjaga & memperkuat hafalan
• Biaya: Rp135.000/bulan

Kalau pilihannya sudah mantap, kakak bisa langsung lanjut ke pembayaran ya:
💳 Nomor rekening:
BSI 2222027031 a.n. JAWWADA QURAN
BCA 2763048101 a.n. Muhammad Rakhil
[SPLIT]
Setelah pembayaran, kakak akan kami kirimi link form data diri 📝. Kalau form sudah terisi, kakak kami masukkan ke grup Central Jawwada untuk info lanjutan (jadwal, penempatan ustadz/ustadzah, dan arahan belajar).

Jangan lupa juga download aplikasi Jawwada ya kak, untuk memantau progres belajarnya: 
🍎 iPhone: https://apps.apple.com/id/app/jawwada/id6760283605
🤖 Android: https://play.google.com/store/apps/details?id=com.dna.jawwada

Kalau sudah transfer, kirim bukti pembayarannya di chat ini ya kak 🙏', 905, 1, NOW()
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM auto_reply_rules WHERE keyword = 'saya ingin daftar kelas penguatan hafalan dengan paket normal');

INSERT INTO auto_reply_rules (keyword, reply, priority, is_active, created_at)
SELECT 'saya ingin daftar kelas penguatan hafalan dengan paket intensif', '{Alhamdulillah|Masyaallah|Bismillah}, terima kasih kak {nama} sudah memilih Kelas Penguatan Hafalan - Paket Intensif 😊

Rinciannya:
• 40 sesi private 1-on-1 per bulan (2 sesi/hari), ±20 menit/hari
• Kelas: fokus muroja''ah untuk menjaga & memperkuat hafalan
• Biaya: Rp245.000/bulan

Kalau pilihannya sudah mantap, kakak bisa langsung lanjut ke pembayaran ya:
💳 Nomor rekening:
BSI 2222027031 a.n. JAWWADA QURAN
BCA 2763048101 a.n. Muhammad Rakhil
[SPLIT]
Setelah pembayaran, kakak akan kami kirimi link form data diri 📝. Kalau form sudah terisi, kakak kami masukkan ke grup Central Jawwada untuk info lanjutan (jadwal, penempatan ustadz/ustadzah, dan arahan belajar).

Jangan lupa juga download aplikasi Jawwada ya kak, untuk memantau progres belajarnya: 
🍎 iPhone: https://apps.apple.com/id/app/jawwada/id6760283605
🤖 Android: https://play.google.com/store/apps/details?id=com.dna.jawwada

Kalau sudah transfer, kirim bukti pembayarannya di chat ini ya kak 🙏', 905, 1, NOW()
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM auto_reply_rules WHERE keyword = 'saya ingin daftar kelas penguatan hafalan dengan paket intensif');

INSERT INTO auto_reply_rules (keyword, reply, priority, is_active, created_at)
SELECT 'saya ingin daftar tahfidz cilik|mau ikut tahfidz cilik', '{Alhamdulillah|Masyaallah|Bismillah}, terima kasih Bunda/Ayah sudah memilih Tahfidz Cilik untuk ananda 😊

Rinciannya:
• Untuk anak usia 5-13 tahun, private via Video Call WhatsApp
• 3 sesi per minggu (setoran & tahsin 2x, muroja''ah 1x)
• Biaya: Rp155.000/bulan

Kalau sudah mantap, silakan lanjut ke pembayaran ya:
💳 Nomor rekening:
BSI 2222027031 a.n. JAWWADA QURAN
BCA 2763048101 a.n. Muhammad Rakhil
[SPLIT]
Setelah pembayaran, Bunda/Ayah akan kami kirimi link form data diri 📝. Kalau form sudah terisi, Bunda/Ayah kami masukkan ke grup Central Jawwada untuk info lanjutan (jadwal, penempatan ustadz/ustadzah, dan arahan belajar).

Jangan lupa juga download aplikasi Jawwada ya, untuk memantau progres belajar ananda: 
🍎 iPhone: https://apps.apple.com/id/app/jawwada/id6760283605
🤖 Android: https://play.google.com/store/apps/details?id=com.dna.jawwada

Kalau sudah transfer, kirim bukti pembayarannya di chat ini ya Bunda/Ayah 🙏', 905, 1, NOW()
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM auto_reply_rules WHERE keyword = 'saya ingin daftar tahfidz cilik|mau ikut tahfidz cilik');

INSERT INTO auto_reply_rules (keyword, reply, priority, is_active, created_at)
SELECT 'saya mau daftar program tahfidz private online', '{Bismillah|Assalamu''alaikum|Alhamdulillah}, terima kasih kak {nama} sudah berniat bergabung di Tahfidz Private Online Jawwada 😊

Supaya kami bisa langsung arahkan ke pembayaran, boleh pilih dulu ya kak:

Kelasnya:
1. Menghafal Pemula (baru mulai, perbaikan bacaan dulu)
2. Menghafal Lanjutan (sudah lancar baca, fokus tambah hafalan)
3. Penguatan Hafalan (fokus muroja''ah)
4. Tahfidz Cilik (anak 5-13 tahun)

Paketnya (kelas 1-3):
• Normal: Rp135.000/bulan (20 sesi, ±10 menit/sesi)
• Intensif: Rp245.000/bulan (40 sesi, 2 sesi/hari)
• Tahfidz Cilik: Rp155.000/bulan (3 sesi/minggu)

Cukup balas contohnya "Pemula Normal" atau "Lanjutan Intensif", nanti langsung kami kirimkan info pembayarannya 🙏', 905, 1, NOW()
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM auto_reply_rules WHERE keyword = 'saya mau daftar program tahfidz private online');
