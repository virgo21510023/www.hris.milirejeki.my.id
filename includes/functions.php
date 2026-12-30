<?php
/**
 * Helper umum (escape, URL, CSRF, flash message, format, log).
 */

declare(strict_types=1);

if (!defined('HRIS_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

/* ---------- Output & URL ---------- */

function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    return BASE_URL . '/' . ltrim($path, '/');
}

function asset(string $path): string
{
    $file = ROOT_PATH . '/assets/' . ltrim($path, '/');
    $v = is_file($file) ? filemtime($file) : APP_VERSION;
    return url('assets/' . ltrim($path, '/')) . '?v=' . $v;
}

function redirect(string $path): never
{
    $target = preg_match('#^https?://#i', $path) ? $path : url($path);
    header('Location: ' . $target);
    exit;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/** Ambil input GET/POST yang sudah di-trim. */
function input(string $key, mixed $default = ''): mixed
{
    $val = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($val) ? trim($val) : $val;
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

/* ---------- CSRF ---------- */

function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $token = $_POST['_csrf'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['_csrf'] ?? '', $token)) {
        http_response_code(419);
        flash('danger', 'Sesi formulir kedaluwarsa. Silakan ulangi.');
        $back = $_SERVER['HTTP_REFERER'] ?? url('index.php');
        header('Location: ' . $back);
        exit;
    }
}

/* ---------- Flash message & old input ---------- */

function flash(string $type, string $message): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

function flash_messages(): array
{
    $msgs = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $msgs;
}

function set_old(array $data): void
{
    $_SESSION['_old'] = $data;
}

function old(string $key, mixed $default = ''): string
{
    return (string) ($_SESSION['_old'][$key] ?? $default);
}

function clear_old(): void
{
    unset($_SESSION['_old']);
}

/* ---------- Format ---------- */

const BULAN_ID = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
    'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

function tgl_id(?string $date, bool $short = false): string
{
    if (!$date || $date === '0000-00-00') {
        return '-';
    }
    $ts = strtotime($date);
    if ($ts === false) {
        return '-';
    }
    $bulan = BULAN_ID[(int) date('n', $ts)];
    if ($short) {
        $bulan = substr($bulan, 0, 3);
    }
    return date('j', $ts) . ' ' . $bulan . ' ' . date('Y', $ts);
}

function rupiah(float|int|string|null $n): string
{
    return 'Rp ' . number_format((float) $n, 0, ',', '.');
}

function format_bytes(float|int $bytes, int $precision = 2): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max((float) $bytes, 0);
    $pow = $bytes > 0 ? (int) floor(log($bytes, 1024)) : 0;
    $pow = min($pow, count($units) - 1);
    return round($bytes / (1024 ** $pow), $precision) . ' ' . $units[$pow];
}

function role_label(string $role): string
{
    return match ($role) {
        'admin_dc' => 'Admin DC',
        'spv'      => 'Supervisor',
        'admin_cabang' => 'Admin Cabang',
        'karyawan' => 'Karyawan',
        default    => ucfirst($role),
    };
}

function status_badge(string $status): string
{
    $map = [
        'aktif'  => ['success', 'Aktif'],
        'magang' => ['info', 'Magang'],
        'resign' => ['secondary', 'Resign'],
    ];
    [$cls, $label] = $map[$status] ?? ['light', ucfirst($status)];
    return '<span class="badge-soft badge-soft-' . $cls . '">' . e($label) . '</span>';
}

function initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $ini = '';
    foreach (array_slice($parts, 0, 2) as $p) {
        $ini .= mb_strtoupper(mb_substr($p, 0, 1));
    }
    return $ini ?: '?';
}

/* ---------- Validasi ---------- */

function valid_date(?string $date): bool
{
    if (!$date) {
        return false;
    }
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
}

function invalid_class(array $errors, string $key): string
{
    return isset($errors[$key]) ? ' is-invalid' : '';
}

/* ---------- Log ---------- */

function write_log(string $file, string $message): void
{
    $file = preg_replace('/[^a-z0-9_\-]/i', '', $file) ?: 'app';
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    @file_put_contents(LOG_PATH . '/' . $file . '.log', $line, FILE_APPEND | LOCK_EX);
}

/* ---------- Pagination ---------- */

function paginate(int $total, int $perPage, int $page): array
{
    $pages = max(1, (int) ceil($total / $perPage));
    $page  = min(max(1, $page), $pages);
    return ['page' => $page, 'pages' => $pages, 'offset' => ($page - 1) * $perPage, 'total' => $total];
}

/** Bangun query string dengan mempertahankan filter aktif. */
function query_with(array $changes): string
{
    $q = array_merge($_GET, $changes);
    $q = array_filter($q, static fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($q);
}

function render_pagination(array $p): string
{
    if ($p['pages'] <= 1) {
        return '';
    }
    $html = '<nav><ul class="pagination pagination-sm mb-0">';
    $prev = max(1, $p['page'] - 1);
    $next = min($p['pages'], $p['page'] + 1);
    $html .= '<li class="page-item' . ($p['page'] <= 1 ? ' disabled' : '') . '"><a class="page-link" href="' . e(query_with(['page' => $prev])) . '">&lsaquo;</a></li>';
    $start = max(1, $p['page'] - 2);
    $end   = min($p['pages'], $p['page'] + 2);
    for ($i = $start; $i <= $end; $i++) {
        $html .= '<li class="page-item' . ($i === $p['page'] ? ' active' : '') . '"><a class="page-link" href="' . e(query_with(['page' => $i])) . '">' . $i . '</a></li>';
    }
    $html .= '<li class="page-item' . ($p['page'] >= $p['pages'] ? ' disabled' : '') . '"><a class="page-link" href="' . e(query_with(['page' => $next])) . '">&rsaquo;</a></li>';
    return $html . '</ul></nav>';
}

/**
 * Inline script anti-FOUC untuk menerapkan tema (system/light/dark) sebelum CSS dimuat.
 */
function theme_boot_script(): string
{
    return "<script>(function(){try{var k='hris_theme',p=localStorage.getItem(k)||'system';if(p!=='light'&&p!=='dark'&&p!=='system')p='system';var d=p==='dark'||(p==='system'&&window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches);var t=d?'dark':'light';var r=document.documentElement;r.setAttribute('data-bs-theme',t);r.setAttribute('data-theme-pref',p);var m=document.querySelector('meta[name=\"theme-color\"]');if(m)m.setAttribute('content',d?'#0f141b':'#ffffff');}catch(e){}})();</script>";
}
