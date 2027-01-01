# HRIS CV. Mili Rejeki

Sistem Informasi Sumber Daya Manusia (HRIS) internal **CV. Mili Rejeki** berbasis **PHP 8.1+ (PDO)** dan **MySQL/MariaDB**, ringan tanpa build step, dan dioptimalkan untuk shared hosting cPanel (Apache / LiteSpeed).

- **URL Produksi**: `https://www.hris.milirejeki.my.id`
- **Panduan Pengguna**: Lihat [PANDUAN_PENGGUNA.md](PANDUAN_PENGGUNA.md)
- **Auto-Deploy**: GitHub Actions (`.github/workflows/deploy.yml`) via FTP setiap `push` ke branch `main`.

---

## Fitur Utama

1. **Multi-Role & Multi-Cabang RBAC**
   - `admin_dc` — Akses penuh seluruh cabang, master data, user, payroll, pengumuman, dan Developer Mode.
   - `spv` — Mendukung **multi-cabang** (tabel pivot `user_branches`); dapat mengelola/memantau jadwal, absensi, laporan BKO/Longshift, serta memproses perizinan di seluruh outlet yang dipegang.
   - `admin_cabang` — Mengelola jadwal (termasuk BKO) dan upload absensi untuk cabang sendiri; read-only izin & absensi.
   - `karyawan` — Dashboard mobile-first: lihat jadwal kerja, ajukan izin/sakit/cuti, riwayat absensi, unduh slip gaji PDF, dan kelola akun sendiri.

2. **Master Data & Manajemen User**
   - Master Cabang & Master Karyawan lengkap (NIK, PIN mesin, KTP, bank, tanggal bergabung & durasi masa kerja, filter ≥1/2/3 tahun).
   - Manajemen User: tambah/edit, generate akun otomatis untuk karyawan aktif, reset password, toggle aktif/nonaktif, dan penetapan multi-outlet (checkbox) untuk role `spv`.
   - Fitur global: sortir klik header tabel & pencarian langsung (*live-search*) tanpa Enter.

3. **Jadwal Shift, BKO & Longshift**
   - Matriks jadwal mingguan/bulanan (ramah HP), pencarian cepat, salin pola minggu lalu, serta dukungan shift **Longshift (08–16)**.
   - Laporan **Perbantuan (BKO)** dan **Laporan Longshift**.

4. **Absensi & Auto-Parser Mesin Absensi**
   - Mendukung **multiple select & drag-and-drop** unggah file (`.xls`, `.xlsx`, `.csv`, `.zip`).
   - Parser native (`includes/SimpleXLSReader.php`, `libs/SimpleXLSXReader.php`, `includes/AttendanceImportHelper.php`) mendukung:
     - `.xls` BIFF8 binary & XML SpreadsheetML (*Laporan Clock / Punch*).
     - `.xlsx` *Lap. Detail Absensi* cabang (sheet `Lap. Log Absen`).
     - `.xlsx` *Laporan Kehadiran* DC (`12Ringkasan.xlsx`, hingga 3 karyawan berdampingan).
   - Deduplikasi otomatis, deteksi keterlambatan terhadap jadwal shift, serta preview & pencocokan karyawan sebelum disimpan.

5. **Payroll & Distribusi Slip Gaji**
   - Import preset Excel keuangan multi-sheet (`modules/payroll/import.php`).
   - Pembuatan slip gaji PDF ukuran A5 desain korporat (`libs/SimplePDF.php`).
   - Pengiriman email massal lewat **Brevo HTTP API (port 443 HTTPS)** maupun SMTP standar (`libs/SimpleSMTP.php`).
   - Antrean cron job otomatis (15 slip per siklus) + **progress bar & status realtime** (`modules/payroll/progress_api.php`) yang otomatis tersembunyi bila seluruh email selesai terkirim.
   - Tombol **Kirim Ulang Gagal (N)**, **Terbitkan ke Akun (Tanpa Email)**, **Tarik ke Draft**, serta tombol **Share Link WhatsApp** dengan template pesan untuk karyawan tanpa email.

6. **Pengumuman, PWA & Web Push Notification**
   - Mendukung *Add to Home Screen* (`manifest.json`, `sw.js`, ikon `assets/img/icon-*.png`).
   - Notifikasi push browser opsional per perangkat (VAPID + RFC 8291 native PHP di `includes/WebPush.php`), lengkap dengan pop-up onboarding & toggle di menu profil.

7. **Dark Mode & Pengaturan Akun**
   - Pilihan tema **Sistem (default) / Terang / Gelap** di dropdown profil kanan atas (anti-FOUC, tersimpan di `localStorage`).
   - Halaman **Ubah Username & Password** mandiri (`modules/auth/account.php`).

8. **Mode Developer & Diagnostik (Khusus Admin DC)**
   - Dapat diaktifkan/dinonaktifkan langsung dari menu profil kanan atas (**Mode Developer ON/OFF** → tabel `app_settings`) tanpa perlu mengedit `config/config.php`.
   - Menyediakan *health check*, backup SQL, pembersih `temp`/`logs`, dan tombol **Unduh** file `.log` secara aman (anti path traversal).

---

## Struktur Direktori

```text
├── assets/          # CSS (light/dark), JS (app.js), ikon PWA
├── config/          # config.php (tidak ikut auto-deploy) & database.php
├── cron/            # send_payroll_emails.php (CLI cron job)
├── database/        # schema.sql & migrations/
├── includes/        # auth.php, header.php, footer.php, functions.php, WebPush.php, parser absensi
├── libs/            # SimplePDF.php, SimpleSMTP.php (SMTP + Brevo API), SimpleXLSXReader.php
├── logs/            # File log aplikasi (diblokir via .htaccess)
├── modules/         # announcements, attendances, auth, branches, dashboard, developer, employees, leaves, notifications, payroll, schedules, users, warnings
├── temp/            # Cache sementara & PDF slip gaji (diblokir via .htaccess)
├── uploads/         # Lampiran bukti izin (diblokir eksekusi skrip via .htaccess)
├── manifest.json    # Web App Manifest (PWA)
└── sw.js            # Service Worker (PWA + Web Push)
```

---

## Konfigurasi Produksi (`config/config.php`)

File `config/config.php` di hosting **tidak tertimpa** oleh auto-deploy FTP. Pengaturan penting:

```php
// Produksi: set false (Admin DC tetap bisa mengaktifkan Mode Developer via menu profil)
define('DEV_MODE', false);

// Email: gunakan Brevo HTTP API (bebas blokir port SMTP cPanel & limit harian hosting)
define('MAIL_MODE',       'smtp');
define('BREVO_API_KEY',   'xkeysib-xxxxxxxxxxxxxxxx');
define('SMTP_FROM_EMAIL', 'email-pengirim-terverifikasi@domain.com');
define('SMTP_FROM_NAME',  'Keuangan CV. Mili Rejeki');
```

### Cron Job cPanel (Pengiriman Slip Gaji)
Jalankan setiap 2 menit:
```bash
*/2 * * * * /usr/local/bin/php /home/milireje/public_html/hris.milirejeki.my.id/cron/send_payroll_emails.php
```

---

## Keamanan

- **Proteksi Direktori**: `.htaccess` memblokir akses HTTP ke `config/`, `cron/`, `database/`, `includes/`, `libs/`, `logs/`, `temp/`, file `.sql`, `.log`, `.md`, `.zip`, `.bak`, `.ini`, `.sh`, serta memblokir eksekusi skrip di `uploads/`.
- **Header Keamanan**: `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `X-Permitted-Cross-Domain-Policies`, dan `Permissions-Policy`.
- **Autentikasi & Sesi**: Password `password_hash()` (bcrypt), session `HttpOnly` + `SameSite=Lax` + regenerasi ID saat login, proteksi *idle timeout*, fingerprint User-Agent, dan pembatasan *brute-force* (`login_attempts`).
- **Otorisasi & Integritas**: Validasi CSRF pada semua aksi `POST`, *prepared statements* PDO untuk mencegah SQL Injection, helper escaping `e()` terhadap XSS, dan validasi RBAC + cakupan cabang di setiap endpoint.
- **Audit Log**: Aktivitas login, perubahan jadwal, izin, payroll, email, dan Mode Developer tercatat di `logs/`.

---

## Troubleshooting Cepat

1. **Aktifkan Mode Developer**: Login sebagai `admin_dc` → klik profil kanan atas → **Mode Developer** → **ON**.
2. **Unduh Log**: Di halaman **Developer Options**, klik tombol **Unduh** pada file log yang diperlukan (mis. `email_error.log`, `payroll.log`, `developer.log`).
3. **Setelah Selesai**: Klik **Nonaktifkan** pada banner atas halaman Developer.
4. **Tampilan belum berubah setelah update**: Lakukan **hard refresh** (`Ctrl+F5` di desktop atau muat ulang penuh di HP).
