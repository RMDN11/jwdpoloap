# Desain Sistem Simpan Kontak Otomatis ke Google Contacts (`hanrmdn11@gmail.com`) & Optimasi Story / Anti-Blokir

**Tanggal:** 2026-12-03 (Diperbarui: 2026-12-05)  
**Proyek:** `jwdpoloap` CRM (PHP 8.4 + MySQL `mysqli` + OneSender Webhook)  
**Status:** Siap Ditinjau Pemilik Proyek (Final Design Document)

---

## 1. Latar Belakang & Tujuan (Intent and the Why)

Saat ini, setiap pesan WhatsApp masuk melalui OneSender ke `webhook.php` sudah tercatat ke database CRM (`log_wa`, `crm_conversations`, dan `crm_messages`). Namun, nomor-nomor baru tersebut hanya tersimpan di database web CRM dan **belum masuk ke buku kontak HP WhatsApp** (yang tersinkron dengan satu akun Google Contacts milik pemilik: `hanrmdn11@gmail.com`).

Dampak operasional yang ingin diselesaikan:
1. **Visibilitas WhatsApp Story/Status:** Agar orang baru yang menghubungi dapat melihat update Story/Status WhatsApp bisnis (yang di WhatsApp mewajibkan kontak tersimpan).
2. **Mitigasi Risiko Blokir / Ban WhatsApp:** Nomor yang menerima rangkaian pesan follow-up otomatis (`crm_automation_queue`) berisiko lebih tinggi terkena laporan spam/ban jika nomor tersebut belum tersimpan sebagai kontak di HP.

---

## 2. Goals, Non-Goals, dan Anti-Goals

### Goals
1. **Penyimpanan Kontak Otomatis ke 1 Akun Gmail:** Setiap kontak baru yang menghubungi lewat WhatsApp (inbound di `webhook.php`) otomatis masuk ke Google Contacts akun `hanrmdn11@gmail.com` melalui **Google Apps Script Web App Bridge**.
2. **Penamaan Otomatis Berurutan per Bulan:** Format penamaan otomatis `P{N} {BULAN}/{YY}` (contoh: `P1 DES/26`, `P2 DES/26`), menggunakan singkatan bulan Indonesia 3 huruf (`JAN`, `FEB`, `MAR`, `APR`, `MEI`, `JUN`, `JUL`, `AGU`, `SEP`, `OKT`, `NOV`, `DES`) dan 2 digit tahun (`26`), dengan nomor urut `N` dimulai dari `1` setiap pergantian bulan (`Asia/Jakarta`).
3. **Anti-Duplikat & Idempoten:** Nomor yang sama (dengan variasi format `08...`, `628...`, `+628...`) tidak pernah disimpan dua kali, baik di antrean CRM maupun di Google Contacts.
4. **Guardrail Penyaringan Nomor:** Mengecualikan pesan keluar (`is_from_me`), pesan grup (`is_group`), ID non-telepon (`@lid` yang belum terpetakan atau digit tidak wajar < 9 / > 15 digit), nomor internal/operasional (`crmChatRoutingIsInternalNumber`, `crmAutomationIsOperationalNumber`), nomor pengajar/pengampu (`crmChatIsTeacherNumber`), dan nomor terblokir (`crmAutomationIsBlocked`).
5. **Non-Blocking Webhook & Ketahanan Retry:** Proses sinkronisasi ke Google tidak boleh membuat `webhook.php` lambat atau mengganggu `log_wa`, `crm_messages`, auto-reply, maupun follow-up. Pencatatan kandidat kontak dilakukan cepat di MySQL, sedangkan pengiriman ke Google diproses dengan short-timeout/non-blocking dan cron retry (`crm/actions/contact-sync-cron.php`).
6. **Visibilitas & Kontrol di UI CRM:** Halaman manajemen di menu `More` (`crm/pages/google-contacts.php`) untuk pengaturan URL/token Apps Script, uji koneksi, melihat riwayat kontak tersinkron, retry manual, serta opsi backfill bertahap dan ekspor `.vcf` cadangan.

### Non-Goals
- **Tidak mendukung multi-akun Google Contacts:** Semua kontak masuk ke satu akun Google (`hanrmdn11@gmail.com`).
- **Tidak ada sinkronisasi dua arah:** Menghapus/mengedit kontak di HP tidak mengubah data prospek/peserta di database CRM.
- **Tidak menggunakan Google Cloud OAuth 2.0 langsung di PHP:** Diputuskan menggunakan **Google Apps Script Web App Bridge** agar bebas kedaluwarsa refresh token 7 hari pada akun Gmail personal dan tanpa dependensi Composer.
- **Tidak menggantikan alur routing atau follow-up:** `chat-routing.php` dan `automation-followup.php` tetap berjalan seperti sekarang.

### Anti-Goals
- **Jangan memblokir respons `webhook.php`:** Webhook ke OneSender harus tetap merespons cepat meski Google Apps Script sedang lambat/down.
- **Jangan menerbitkan nomor urut ganda (`P1 DES/26` dipakai dua nomor berbeda):** Alokasi urutan harus atomik di database walau dua pesan masuk di detik yang sama atau saat retry.
- **Jangan mencemari Google Contacts dengan nomor spam/grup/internal/LID mentah:** Mengingat akun Google Contacts personal memiliki batas kuota ~25.000 kontak.

---

## 3. Batasan Teknis (Constraints)

- **Lingkungan Hosting & Stack:** PHP 8.4+, MySQL (`mysqli`), dijalankan di cPanel shared hosting tanpa Composer/Node (`composer.json` / `package.json` tidak ada). Menggunakan PHP + cURL + MySQL + cron cPanel (`cron_token`), konsisten dengan `crm/actions/automation-followup-cron.php`.
- **Target Akun Google Personal (`hanrmdn11@gmail.com`):** Menggunakan **Google Apps Script Web App Bridge** dengan **People API Advanced Service** (`People.People.createContact`, `People.People.searchContacts`, `People.ContactGroups`) — *bukan* `ContactsApp` yang sudah deprecated. Web App di-deploy oleh pemilik (`Execute as: Me (hanrmdn11@gmail.com)`, `Who has access: Anyone`) dan diamankan dengan `bridge_secret` token.
- **Kuota Google Apps Script & People API:** Akun Gmail personal memiliki batas panggilan eksternal/People API harian dan batas ~25.000 kontak total; karenanya sinkronisasi batch dan backfill harus di-throttle (rate-limited).
- **Format Nomor & `@lid` OneSender:** Hanya nomor telepon valid hasil normalisasi `62...` (9–15 digit) yang boleh di-enqueue. Pesan dengan sender `@lid` hanya diproses jika sudah memiliki nomor telepon nyata.
- **Aturan WhatsApp Story:** Story WhatsApp hanya tampil jika kedua pihak saling menyimpan nomor. Oleh karena itu, kesiapan di sisi penerima (menyimpan balik nomor WhatsApp bisnis) ditopang melalui teks ajakan/CTA pada template balasan awal/follow-up (lihat bagian Keputusan Desain).

---

## 4. Keputusan Desain (Yang Diputuskan Pemilik & Penetapan Default)

### Keputusan dari Pemilik Proyek
1. **Metode Integrasi:** **Opsi A — Google Apps Script Web App Bridge** (dipilih oleh pemilik).
2. **Akun Google Target:** Satu akun Gmail personal (`hanrmdn11@gmail.com`).
3. **Format Penamaan Otomatis:** `P{N} {BULAN}/{YY}` (contoh: `P1 DES/26` untuk kontak pertama Desember 2026).

### Penetapan Default oleh Desainer (*Our Calls* — Dapat Dikoreksi Pemilik)
1. **Optimasi Saling Simpan ("Saling Simpan" untuk Story):**
   - *Keputusan kami:* Sistem **tidak** otomatis mengirim pesan/vCard terpisah di luar alur balasan yang sudah ada agar tidak bentrok atau terasa spam dengan jeda welcome 2-menit / `auto_reply_engine.php`. Sebagai gantinya, ajakan agar pengirim menyimpan balik nomor WhatsApp bisnis (supaya bisa melihat Story & update kelas) ditempatkan pada **teks auto-reply / template follow-up pertama yang sudah ada**, dan sistem cukup berfokus menjaga sinkronisasi kontak Google Contacts Anda berjalan cepat & bersih. *(Disediakan opsi pengingat/indikator di UI admin bila ingin menyalakan ajakan simpan nomor di masa depan.)*
2. **Perlakuan Nomor yang Sudah Ada di Tabel `peserta`:**
   - *Keputusan kami:* Nomor dari tabel `peserta` **tetap disimpan** saat mereka menghubungi masuk jika belum tercatat di `crm_google_contacts` (opsi `skip_existing_peserta = 0` secara default, dapat diubah menjadi `1` lewat toggle di pengaturan CRM). Alasannya: banyak peserta lama berasal dari impor CSV sehingga belum tentu sudah tersimpan di Google Contacts HP saat ini, dan mereka tetap perlu bisa melihat Story. Sebaliknya, nomor **pengajar/pengampu** dan **internal/operasional CS** tetap **selalu dilewati**.
3. **Kontak Lama (`crm_conversations` Historis):**
   - *Keputusan kami:* Automasi real-time hanya memproses **kontak baru sejak fitur aktif**. Untuk kontak lama yang sudah ada di `crm_conversations`, disediakan **tombol Backfill Bertahap (manual/opsional)** di halaman pengaturan CRM dengan batas aman per batch (mis. 50 kontak/klik), dan saat backfill memakai **bulan saat kontak pertama kali masuk** (`created_at` pada `crm_conversations`) sehingga penomoran `P{N} BULAN/YY` tetap akurat secara historis.
4. **Metadata Notes & Grup Google Contacts:**
   - *Keputusan kami:* Nama utama kontak diisi persis `P{N} {BULAN}/{YY}` (mis. `P1 DES/26`), nomor format `+62...`, sedangkan nama WA/eksplisit (jika ada) dan timestamp masuk ditaruh di field **Biographies/Notes** Google Contacts agar mudah dicari tanpa mengubah format nama. Kontak juga dimasukkan ke satu Contact Group khusus (default: `CRM Prospek`) agar mudah dipantau/dikelola di Google Contacts.

---

## 5. Rancangan Arsitektur & Alur Sistem

```
[Pesan WhatsApp Masuk -> OneSender]
              │
              ▼
         webhook.php
              │
              ├──> Simpan ke log_wa, crm_messages, crm_conversations (alur existing)
              │
              ▼
   crmContactSyncEnqueueFromWebhook()
              │
              ├──> 1. Filter Guardrail:
              │       - Fitur aktif (enabled = 1)? Jika tidak -> Skip
              │       - is_from_me / is_group? -> Skip
              │       - Nomor invalid / bukan telepon (9-15 digit setelah normalisasi 62)? -> Skip
              │       - Nomor internal/operasional / pengajar / terblokir? -> Skip
              │       - (Jika skip_existing_peserta = 1) ada di tabel peserta? -> Skip
              │       - Sudah ada di crm_google_contacts (normalized nowa)? -> Skip
              │
              ├──> 2. Alokasi Label Atomik (MySQL):
              │       - period_key = YYYYMM (mis. 202612, zona Asia/Jakarta)
              │       - Increment sequence atomik di crm_contact_sequences
              │       - Format label: P{seq} {BULAN_ID}/{YY} (mis. P1 DES/26)
              │       - Insert ke crm_google_contacts (status = 'pending')
              │
              └──> 3. Sinkronisasi via Google Apps Script Bridge:
                      - Fast-path non-blocking / short-timeout (2-3 detik) atau diproses cron 1-menit
                      - Bridge cek eksistensi nomor via People.People.searchContacts (cek 628/08/+628)
                      - Jika sudah ada di Google: tandai status = 'already_exists' (tanpa duplikat)
                      - Jika belum ada: createContact (GivenName = "P1 DES/26", Phone = "+62...", Note, Group)
                      - Update status -> 'synced' + google_resource_name, atau 'failed' (jadwalkan next_retry_at)
```

### Komponen Google Apps Script Bridge (`docs/` atau `scripts/` untuk di-deploy ke `hanrmdn11@gmail.com`)
- Disertakan file skrip siap salin (mis. `docs/google-apps-script/crm-contacts-bridge.gs`) beserta panduan deploy 3 langkah:
  1. Buka `script.google.com` dengan akun `hanrmdn11@gmail.com`.
  2. Aktifkan layanan **People API** di menu *Services (+)*, tempel skrip, isi `BRIDGE_SECRET`.
  3. Deploy sebagai **Web App** (*Execute as: Me*, *Who has access: Anyone*), lalu masukkan URL & Secret ke halaman CRM `Google Contacts`.
- Endpoint Web App mendukung aksi terotentikasi (`secret` cocok):
  - `ping`: Verifikasi bridge hidup dan People API aktif.
  - `upsert_contact`: Cek nomor via `People.People.searchContacts` (mendukung variasi `628...` / `08...` / `+628...`); bila belum ada, buat kontak baru via `People.People.createContact` dan masukkan ke grup `contact_group_name` (dibuat otomatis via `People.ContactGroups.create` jika belum ada). Mendukung mode batch kecil maupun single.

### Skema Database Baru
1. **`crm_contact_sequences`**
   - `period_key CHAR(6) PRIMARY KEY` (`YYYYMM`)
   - `last_seq INT UNSIGNED NOT NULL DEFAULT 0`
   - `updated_at DATETIME NOT NULL`
   - Pola atomik: `INSERT INTO crm_contact_sequences (period_key, last_seq, updated_at) VALUES (?, 1, NOW()) ON DUPLICATE KEY UPDATE last_seq = LAST_INSERT_ID(last_seq + 1), updated_at = NOW()` lalu ambil `LAST_INSERT_ID()`.
2. **`crm_google_contacts`**
   - `id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY`
   - `nowa VARCHAR(32) NOT NULL UNIQUE` (normalized `62...`)
   - `period_key CHAR(6) NOT NULL`
   - `seq_no INT UNSIGNED NOT NULL`
   - `contact_label VARCHAR(64) NOT NULL` (contoh: `P1 DES/26`)
   - `push_name VARCHAR(120) NULL`
   - `google_resource_name VARCHAR(128) NULL`
   - `status ENUM('pending','syncing','synced','already_exists','failed','skipped') NOT NULL DEFAULT 'pending'`
   - `attempts TINYINT UNSIGNED NOT NULL DEFAULT 0`
   - `next_retry_at DATETIME NULL`
   - `last_error TEXT NULL`
   - `source VARCHAR(32) NOT NULL DEFAULT 'webhook'` (`webhook` / `backfill` / `manual`)
   - `created_at DATETIME NOT NULL`
   - `synced_at DATETIME NULL`
   - `updated_at DATETIME NOT NULL`
   - `UNIQUE KEY uniq_period_seq (period_key, seq_no)`
   - `INDEX idx_status_retry (status, next_retry_at)`
3. **Konfigurasi Sinkronisasi** (disimpan di `crm_contact_sync_config` atau key-value config CRM):
   - `enabled` (`1`/`0`), `bridge_url`, `bridge_secret`, `contact_group_name` (default: `CRM Prospek`), `skip_existing_peserta` (`0`/`1`, default `0`), `max_batch_per_run` (default `20`).

### Antarmuka CRM & Cron
- **Halaman Baru:** `crm/pages/google-contacts.php` (ditautkan dari `crm/pages/more.php`), mencakup:
  - Form pengaturan Google Apps Script Bridge URL, Secret Token, Nama Grup Kontak, toggle aktif/nonaktif, toggle `skip_existing_peserta`, dan tombol **Test Koneksi**.
  - Kartu ringkasan: Status Bridge, total kontak tersinkron bulan berjalan + label terakhir (`P{N} ...`), jumlah `pending`, dan jumlah `failed`.
  - Tabel riwayat sinkronisasi (`contact_label`, `nowa`, `push_name`, `status`, `synced_at`, `last_error`) dengan filter status, pencarian nomor/label, serta tombol **Retry** (satuan & massal) untuk yang gagal.
  - Utilitas **Backfill Kontak Lama** (bertahap per batch) dan tombol **Download vCard (`.vcf`)** sebagai cadangan offline bila dibutuhkan.
- **Cron Endpoint:** `crm/actions/contact-sync-cron.php` (menggunakan `cron_token` dan mendukung CLI seperti `crm/actions/automation-followup-cron.php`) untuk memproses antrean `pending` & `failed` yang sudah jatuh tempo `next_retry_at`.

---

## 6. Yang Diserahkan ke Builder (What's Left to the Builder)

Saat menyusun rencana implementasi (`writing-plans`) dan kode, builder bebas menentukan detail teknis berikut selama memenuhi spesifikasi di atas:
- Penamaan fungsi & file helper PHP baru (mis. `crm/config/google-contacts.php`, `crm/lib/google-contacts-client.php`, `crm/actions/google-contacts.php`), struktur payload JSON antara PHP dan Apps Script, serta jadwal backoff retry (mis. 1m, 5m, 15m, 1j, maks 5 kali percobaan).
- Strategi fast-dispatch di `webhook.php` (apakah langsung panggil bridge dengan timeout 2 detik di akhir webhook setelah respons/atau delegasi penuh ke cron 1-menit) selama tidak menghambat respons webhook OneSender.
- Mekanisme lock ringan pada `contact-sync-cron.php` (mis. `GET_LOCK` MySQL atau status `syncing` dengan timeout stale) agar dua proses paralel tidak mengirim nomor yang sama secara bersamaan.
- Tampilan HTML/CSS pada `crm/pages/google-contacts.php` mengikuti pola layout CRM yang sudah ada (`crm/pages/more.php`, `crm/pages/automation-followup.php`).
- Cakupan unit & integration test di `crm/tests/` (menggunakan stub/mock HTTP client tanpa memanggil Google Apps Script sungguhan saat pengujian otomatis).
