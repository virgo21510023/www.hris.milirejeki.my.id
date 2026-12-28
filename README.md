# HRIS Internal — CV. Mili Rejeki (Fase 1)

Pondasi aplikasi web HRIS internal berbasis **PHP 8.1+ (Native OOP ringan + PDO)** dan **MySQL/MariaDB**, dirancang ringan untuk shared hosting cPanel (LiteSpeed, tanpa Node.js / build step).

## Instalasi di cPanel

1. **Upload Proyek**
   Upload isi folder `hris-milirejeki/` ke `public_html/` (atau subdomain seperti `hris.milirejeki.com`).
2. **Buat Database & Import Skema**
   - Di cPanel → **MySQL Databases**, buat database dan user lalu berikan *All Privileges*.
   - Buka **phpMyAdmin**, pilih database tersebut, lalu import `database/schema.sql`.
3. **Konfigurasi**
   Edit `config/config.php` dan sesuaikan:
   - `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`
   - `DEV_MODE` (`true` saat pengembangan/uji coba, **wajib `false`** saat produksi)
   - `BASE_URL_OVERRIDE` (opsional, biarkan kosong untuk deteksi otomatis)
4. **Izin Folder**
   Pastikan folder berikut *writable* (`755` atau `775`):
   - `uploads/` dan `uploads/izin/`
   - `logs/`
   - `temp/`

## Akun Default Admin DC

- **Username:** `admin`
- **Password:** `password123`

> Segera ubah password setelah login pertama, dan setel `DEV_MODE` ke `false` sebelum digunakan karyawan.

## Fitur Fase 1

- **Autentikasi & RBAC:** Login aman (`session_regenerate_id`, CSRF token, anti brute-force), hak akses `admin_dc`, `spv`, dan `karyawan`.
- **Dashboard Ringkas:**
  - *Admin DC:* Total cabang aktif, karyawan aktif/magang, SP berjalan, pengingat **ulang tahun bulan ini**, pengingat **kontrak berakhir ≤ 30 hari**, perbantuan (BKO) hari ini, dan pengumuman.
  - *SPV:* Ringkasan khusus cabang yang dinaungi.
  - *Karyawan:* Tampilan mobile-friendly (profil singkat, jadwal hari ini, bottom navigation, placeholder menu Jadwal/Izin/Slip Gaji).
- **Master Cabang & Master Karyawan:** CRUD lengkap dengan pencarian, filter Cabang Asal & Status, validasi client & server, serta pembuatan akun login karyawan/SPV opsional.
- **Developer Options (`modules/developer/developer.php`):**
  - Hanya tampil untuk `admin_dc` saat `DEV_MODE = true`.
  - Seed Dummy Data (*Ringan: 3 cabang & 10 karyawan* atau *Lengkap: 5 cabang & 30 karyawan + SP + jadwal/BKO*).
  - Clean Database dengan modal konfirmasi ganda (ketik `RESET`) tanpa menghapus akun Admin DC.
  - System Health & Storage Monitor (PHP, MySQL, ekstensi wajib, status writable folder, ukuran proyek & database terhadap kuota 10 GB).
  - Clear Temp, Clear Logs, dan Download Backup Database (`.sql`) sekali klik.
