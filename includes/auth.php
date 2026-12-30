<?php
/**
 * Bootstrap aplikasi: session aman + autentikasi + RBAC middleware.
 * Sertakan di setiap halaman:  require_once __DIR__ . '/../../includes/auth.php';
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';

/* ---------- Header keamanan dasar ---------- */
if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

/* ---------- Session aman ---------- */
function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $secure = str_starts_with(BASE_URL, 'https://');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) SESSION_LIFETIME);
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

start_secure_session();

/* ---------- User saat ini ---------- */

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function is_logged_in(): bool
{
    return isset($_SESSION['user']['id']);
}

function user_role(): ?string
{
    return $_SESSION['user']['role'] ?? null;
}

function has_role(string ...$roles): bool
{
    return in_array(user_role(), $roles, true);
}

function can_access_dev(): bool
{
    return DEV_MODE === true && has_role('admin_dc');
}

/** Login: regenerasi session ID untuk mencegah session fixation. */
function login_user(array $user): void
{
    session_regenerate_id(true);
    $name = $user['full_name'] ?? null;
    $_SESSION['user'] = [
        'id'          => (int) $user['id'],
        'username'    => $user['username'],
        'role'        => $user['role'],
        'employee_id' => $user['employee_id'] !== null ? (int) $user['employee_id'] : null,
        'branch_id'   => $user['branch_id'] !== null ? (int) $user['branch_id'] : null,
        'name'        => $name ?: $user['username'],
    ];
    $_SESSION['_last_activity'] = time();
    $_SESSION['_fingerprint'] = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
    unset($_SESSION['_csrf']);
    db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$user['id']]);
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

/* ---------- Middleware ---------- */

function require_login(): void
{
    if (!is_logged_in()) {
        redirect('modules/auth/login.php');
    }

    // Idle timeout & fingerprint sederhana
    $expired = (time() - (int) ($_SESSION['_last_activity'] ?? 0)) > SESSION_LIFETIME;
    $hijack  = ($_SESSION['_fingerprint'] ?? '') !== hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($expired || $hijack) {
        logout_user();
        start_secure_session();
        flash('warning', 'Sesi Anda telah berakhir. Silakan login kembali.');
        redirect('modules/auth/login.php');
    }
    $_SESSION['_last_activity'] = time();

    // Validasi ulang status akun (agar nonaktif/ubah role langsung berlaku)
    $stmt = db()->prepare('SELECT role, branch_id, employee_id, is_active FROM users WHERE id = ?');
    $stmt->execute([$_SESSION['user']['id']]);
    $row = $stmt->fetch();
    if (!$row || (int) $row['is_active'] !== 1) {
        logout_user();
        start_secure_session();
        flash('danger', 'Akun Anda tidak aktif. Hubungi Admin DC.');
        redirect('modules/auth/login.php');
    }
    $_SESSION['user']['role']        = $row['role'];
    $_SESSION['user']['branch_id']   = $row['branch_id'] !== null ? (int) $row['branch_id'] : null;
    $_SESSION['user']['employee_id'] = $row['employee_id'] !== null ? (int) $row['employee_id'] : null;
}

/** RBAC: batasi halaman untuk role tertentu. */
function require_role(string ...$roles): void
{
    require_login();
    if (!has_role(...$roles)) {
        abort(403, 'Anda tidak memiliki akses ke halaman ini.');
    }
}

function abort(int $code, string $message): never
{
    http_response_code($code);
    $pageTitle = 'Error ' . $code;
    $activeMenu = '';
    if (is_logged_in()) {
        require __DIR__ . '/header.php';
    } else {
        echo '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#ffffff"><title>' . $code . '</title>'
            . theme_boot_script()
            . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="' . e(asset('css/app.css')) . '" rel="stylesheet"></head><body><main class="container py-5">';
    }
    echo '<div class="empty-state py-5"><div class="empty-icon"><i class="bi bi-shield-lock"></i></div>'
        . '<h4 class="mt-3">' . $code . ' &middot; Akses Ditolak</h4><p class="text-muted">' . e($message) . '</p>'
        . '<a href="' . e(url('index.php')) . '" class="btn btn-primary rounded-pill px-4">Kembali ke Beranda</a></div>';
    if (is_logged_in()) {
        require __DIR__ . '/footer.php';
    } else {
        echo '</main></body></html>';
    }
    exit;
}

/* ---------- Anti brute-force login ---------- */

function login_is_locked(string $ip): bool
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND attempted_at > (NOW() - INTERVAL ? SECOND)');
    $stmt->execute([$ip, LOGIN_LOCK_SECONDS]);
    return (int) $stmt->fetchColumn() >= LOGIN_MAX_ATTEMPTS;
}

function login_record_failure(string $ip, string $username): void
{
    db()->prepare('INSERT INTO login_attempts (ip_address, username, attempted_at) VALUES (?, ?, NOW())')
        ->execute([$ip, mb_substr($username, 0, 50)]);
    // Bersihkan catatan lama secara berkala (ringan)
    if (random_int(1, 20) === 1) {
        db()->exec('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)');
    }
}

function login_clear_failures(string $ip): void
{
    db()->prepare('DELETE FROM login_attempts WHERE ip_address = ?')->execute([$ip]);
}
