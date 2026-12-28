<?php
/**
 * HRIS CV. Mili Rejeki - Konfigurasi Utama
 * -----------------------------------------------------------------
 * Sesuaikan nilai di bawah ini dengan akun database cPanel Anda.
 * File ini dilindungi oleh .htaccess (tidak bisa diakses langsung).
 */

declare(strict_types=1);

// Cegah akses langsung
if (!defined('HRIS_APP')) {
    define('HRIS_APP', true);
}

/* ---------- Aplikasi ---------- */
define('APP_NAME', 'HRIS Mili Rejeki');
define('APP_COMPANY', 'CV. Mili Rejeki');
define('APP_VERSION', '1.0.0-fase1');
define('APP_TIMEZONE', 'Asia/Jakarta');

/* ---------- Database (MySQL / MariaDB) ---------- */
define('DB_HOST', 'localhost');
define('DB_PORT', 3306);
define('DB_NAME', 'milireje_hris');   // contoh: namauser_hris
define('DB_USER', 'milireje_virgo');
define('DB_PASS', 'ulumudin29');
define('DB_CHARSET', 'utf8mb4');

/* ---------- Mode ---------- */
// true  = Developer Options aktif (seed data, reset DB, dsb). WAJIB false di produksi!
define('DEV_MODE', true);

// 'log'  = email tidak dikirim, hanya dicatat ke logs/email_simulasi.log (simulasi aman)
// 'smtp' = kirim email sungguhan via SMTP cPanel / domain
define('MAIL_MODE', 'log');
define('SMTP_HOST', 'mail.milirejeki.com');
define('SMTP_PORT', 465);            // 465 (ssl) atau 587 (tls)
define('SMTP_SECURE', 'ssl');        // 'ssl' atau 'tls'
define('SMTP_USER', 'hrd@milirejeki.com');
define('SMTP_PASS', 'GANTI_PASSWORD_EMAIL');
define('SMTP_FROM_EMAIL', 'hrd@milirejeki.com');
define('SMTP_FROM_NAME', 'HRD CV. Mili Rejeki');
define('MAIL_FROM', SMTP_FROM_EMAIL);
define('MAIL_FROM_NAME', SMTP_FROM_NAME);

/* ---------- Path & URL ---------- */
define('ROOT_PATH', dirname(__DIR__));
define('UPLOAD_PATH', ROOT_PATH . '/uploads');
define('LOG_PATH', ROOT_PATH . '/logs');
define('TEMP_PATH', ROOT_PATH . '/temp');

// Kosongkan untuk deteksi otomatis, atau isi manual tanpa garis miring di akhir,
// contoh: 'https://hris.milirejeki.com' atau 'https://milirejeki.com/hris-milirejeki'
define('BASE_URL_OVERRIDE', '');

/* ---------- Keamanan ---------- */
define('SESSION_NAME', 'MRHRIS_SESS');
define('SESSION_LIFETIME', 60 * 60 * 8);   // 8 jam idle timeout
define('LOGIN_MAX_ATTEMPTS', 5);           // percobaan sebelum dikunci sementara
define('LOGIN_LOCK_SECONDS', 300);         // 5 menit

/* ---------- Kuota Hosting ---------- */
define('HOSTING_QUOTA_BYTES', 10 * 1024 * 1024 * 1024); // 10 GB NVMe

/* ---------- Runtime ---------- */
date_default_timezone_set(APP_TIMEZONE);
mb_internal_encoding('UTF-8');

if (DEV_MODE) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
}
ini_set('log_errors', '1');
ini_set('error_log', LOG_PATH . '/php-error.log');

/**
 * Deteksi BASE_URL otomatis (mendukung instalasi di root domain maupun subfolder).
 */
function detect_base_url(): string
{
    if (BASE_URL_OVERRIDE !== '') {
        return rtrim(BASE_URL_OVERRIDE, '/');
    }
    if (PHP_SAPI === 'cli') {
        return '';
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443);
    $scheme = $https ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';

    $docRoot = str_replace('\\', '/', (string) realpath($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $appRoot = str_replace('\\', '/', (string) realpath(ROOT_PATH));
    $path = '';
    if ($docRoot !== '' && stripos($appRoot, $docRoot) === 0) {
        $path = substr($appRoot, strlen($docRoot));
    }
    return $scheme . '://' . $host . rtrim($path, '/');
}

define('BASE_URL', detect_base_url());
