# Panduan Pengguna — HRIS CV. Mili Rejeki

Selamat datang di **HRIS Internal CV. Mili Rejeki** (`https://www.hris.milirejeki.my.id`).
Panduan ini menjelaskan cara menggunakan sistem sesuai **peran (role)** masing-masing pengguna.

---

## Akses Login & Keamanan Akun (Semua Role)

1. Buka alamat **`https://www.hris.milirejeki.my.id`**.
2. Masukkan **Username** (umumnya NIK karyawan) dan **Password** (password awal: tanggal lahir format `DDMMYYYY`, jika belum diubah).
3. Setelah masuk, sangat disarankan mengganti password melalui:
   - **Menu profil kanan atas → Ubah Username & Password**.

### Fitur Kenyamanan (Semua Role)
- **Tampilan Gelap / Terang (Dark Mode)**: Klik profil kanan atas → bagian **TAMPILAN** → pilih **Sistem** (otomatis mengikuti perangkat), **Terang**, atau **Gelap**.
- **Install ke Layar Utama (Seperti Aplikasi Native)**:
  - **Android / Chrome**: Klik profil kanan atas → **Install Aplikasi (Home Screen)**.
  - **iPhone / Safari**: Ketuk ikon **Bagikan (Share)** → **Tambahkan ke Layar Utama (Add to Home Screen)**.
- **Notifikasi Pengumuman (Opsional)**: Klik profil kanan atas → aktifkan sakelar **Notifikasi Pengumuman** agar pengumuman baru langsung masuk sebagai notifikasi HP/desktop. *(Di iPhone, wajib tambahkan ke Layar Utama terlebih dahulu.)*
- **Pencarian & Sortir Cepat**: Di semua tabel, kolom pencarian langsung memfilter tanpa menekan Enter, dan header tabel dapat diklik untuk mengurutkan data.

---

## 1. Karyawan (`karyawan`)

Dirancang khusus agar nyaman dipakai langsung dari HP:

| Menu | Kegunaan |
| :--- | :--- |
| **Beranda** | Melihat ringkasan profil, jadwal shift hari ini, pengumuman terbaru, dan pintasan menu cepat. |
| **Jadwal Saya** | Melihat jadwal shift harian/bulanan beserta penugasan **BKO** (jika ditugaskan ke cabang lain). |
| **Pengajuan Izin** | Mengajukan **Izin**, **Sakit** (bisa melampirkan foto surat dokter), atau **Cuti**, serta membatalkan pengajuan yang masih berstatus *Menunggu*. |
| **Riwayat Absen** | Memantau rekap kehadiran bulanan, jam masuk/pulang, dan keterlambatan. |
| **Slip Gaji** | Melihat dan mengunduh slip gaji PDF bulan berjalan maupun arsip bulan-bulan sebelumnya. |

---

## 2. Admin Cabang (`admin_cabang`)

Fokus pada operasional harian **1 cabang** yang ditugaskan:

| Menu | Kegunaan |
| :--- | :--- |
| **Dashboard** | Melihat jadwal shift karyawan cabang hari ini, ringkasan cabang, dan pengumuman. |
| **Jadwal & BKO** | Mengatur/mengubah jadwal shift karyawan cabang sendiri, termasuk menugaskan **BKO** ke cabang lain & shift **Longshift**. |
| **Laporan BKO & Longshift** | Melihat rekap BKO dan shift longshift karyawan cabang sendiri. |
| **Rekap Absensi & Import** | Memantau absensi cabang dan **mengunggah file mesin absensi** (`.xls`, `.xlsx`, `.csv`, `.zip` — mendukung drag & drop banyak file). |
| **Izin & Cuti** | Melihat riwayat pengajuan izin karyawan cabang (mode baca / *read-only*). |

---

## 3. Supervisor / SPV (`spv`)

Supervisor dapat memegang **beberapa outlet/cabang sekaligus** (diatur oleh Admin DC di Manajemen User):

| Menu | Kegunaan |
| :--- | :--- |
| **Dashboard** | Ringkasan operasional, statistik, dan daftar BKO hari ini dari **seluruh outlet area** yang dipegang. |
| **Jadwal & BKO** | **Melihat, menambah, mengedit, menghapus, dan menyalin jadwal** karyawan di seluruh outlet yang dipegang (lengkap dengan dropdown filter per cabang). |
| **Laporan BKO & Longshift** | Memantau rekap BKO dan longshift seluruh outlet area. |
| **Rekap Absensi & Import** | Memantau absensi, melihat detail harian, dan **mengunggah file mesin absensi** untuk seluruh outlet area. |
| **Persetujuan Izin** | Memeriksa bukti lampiran serta **Menyetujui** atau **Menolak** (dengan catatan wajib) pengajuan izin/sakit/cuti karyawan di seluruh outlet area. |

---

## 4. Admin DC / HRD (`admin_dc`)

Memiliki kendali penuh atas seluruh modul dan konfigurasi sistem:

| Menu | Kegunaan |
| :--- | :--- |
| **Master Cabang** | Menambah, mengedit, dan mengatur status aktif cabang/outlet. |
| **Data Karyawan** | Mengelola biodata lengkap, rekening, status kontrak, filter masa kerja (≥1/2/3 tahun), dan pemisahan kolom tanggal bergabung & masa kerja. |
| **Manajemen User** | Membuat/edit akun, **Generate Otomatis** akun karyawan aktif, reset password, aktif/nonaktifkan user, dan **menetapkan banyak outlet (checkbox)** untuk role SPV. |
| **Jadwal, BKO & Longshift** | Mengatur dan memantau jadwal seluruh cabang. |
| **Absensi & Import** | Upload multiple file mesin absensi dari seluruh cabang maupun file ringkasan DC (`12Ringkasan.xlsx`), lengkap dengan koreksi manual & export CSV. |
| **Perizinan & SP** | Memproses pengajuan izin/sakit/cuti seluruh cabang serta mencatat Surat Peringatan (SP). |
| **Payroll & Slip Gaji** | Import Excel keuangan, cetak/lihat PDF slip A5, **Terbitkan ke Akun (Tanpa Email)**, **Tarik ke Draft**, **Tes Email SMTP/API**, **Kirim Semua ke Email**, **Kirim Ulang Gagal**, pantau **Progress Realtime**, serta tombol **Share WA** untuk karyawan tanpa email. |
| **Pengumuman** | Mempublikasikan pengumuman internal (otomatis mengirim **Push Notification** ke perangkat user yang mengaktifkannya). |
| **Mode Developer** | Dapat diaktifkan/nonaktifkan dari **menu profil kanan atas → Mode Developer** untuk *health check*, backup SQL, pembersih file temp/logs, dan **mengunduh file `.log`** saat troubleshooting. |

---

## Pertanyaan Umum (FAQ)

- **Lupa password atau akun belum aktif?** Hubungi Admin DC untuk reset password atau aktivasi akun.
- **Perubahan tampilan atau menu belum muncul?** Lakukan muat ulang penuh (*hard refresh*: `Ctrl+F5` di laptop/PC, atau tarik ke bawah untuk memuat ulang di HP).
- **Slip gaji tidak masuk email?** Pastikan alamat email sudah benar di Data Karyawan. Jika karyawan tidak memiliki email, slip tetap dapat diakses setelah login di menu **Slip Gaji** atau dikirimkan melalui tombol **WA** oleh Admin DC.
