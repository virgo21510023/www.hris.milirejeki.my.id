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

function ensure_app_settings_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    db()->exec(
        'CREATE TABLE IF NOT EXISTS app_settings (
            setting_key VARCHAR(64) PRIMARY KEY,
            setting_value VARCHAR(255) NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function is_dev_mode_enabled(): bool
{
    if (defined('DEV_MODE') && DEV_MODE === true) {
        return true;
    }
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    try {
        ensure_app_settings_schema();
        $st = db()->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'dev_mode' LIMIT 1");
        $st->execute();
        $cached = ((string) $st->fetchColumn()) === '1';
    } catch (Throwable $e) {
        $cached = false;
    }
    return $cached;
}

function set_dev_mode_enabled(bool $enabled): void
{
    ensure_app_settings_schema();
    $val = $enabled ? '1' : '0';
    db()->prepare(
        "INSERT INTO app_settings (setting_key, setting_value)
         VALUES ('dev_mode', ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    )->execute([$val]);
}

function can_access_dev(): bool
{
    return has_role('admin_dc') && is_dev_mode_enabled();
}

/* ---------- Multi-cabang (SPV memegang beberapa outlet) ---------- */

function ensure_user_branches_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    db()->exec(
        'CREATE TABLE IF NOT EXISTS user_branches (
            user_id INT NOT NULL,
            branch_id INT NOT NULL,
            PRIMARY KEY (user_id, branch_id),
            KEY idx_ub_branch (branch_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

/**
 * Ambil daftar branch_id yang dipegang user.
 * Untuk SPV: membaca dari tabel pivot user_branches (fallback ke users.branch_id jika kosong).
 * Untuk admin_cabang: hanya [branch_id].
 */
function load_user_branch_ids(int $userId, string $role, ?int $fallbackBranchId): array
{
    if ($role === 'admin_dc') {
        return [];
    }
    if ($role === 'spv') {
        ensure_user_branches_schema();
        $st = db()->prepare('SELECT branch_id FROM user_branches WHERE user_id = ? ORDER BY branch_id ASC');
        $st->execute([$userId]);
        $ids = array_values(array_unique(array_filter(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), static fn($v) => $v > 0)));
        if ($ids) {
            return $ids;
        }
    }
    return ($fallbackBranchId !== null && $fallbackBranchId > 0) ? [(int) $fallbackBranchId] : [];
}

function user_branch_ids(?array $u = null): array
{
    $u = $u ?? current_user();
    if (!$u) {
        return [];
    }
    if (isset($u['branch_ids']) && is_array($u['branch_ids'])) {
        return array_values(array_unique(array_filter(array_map('intval', $u['branch_ids']), static fn($v) => $v > 0)));
    }
    return load_user_branch_ids((int) ($u['id'] ?? 0), (string) ($u['role'] ?? ''), isset($u['branch_id']) ? (int) $u['branch_id'] : null);
}

function user_can_access_branch(int $branchId, ?array $u = null): bool
{
    $u = $u ?? current_user();
    if (!$u) {
        return false;
    }
    if (($u['role'] ?? '') === 'admin_dc') {
        return true;
    }
    return in_array($branchId, user_branch_ids($u), true);
}

function save_user_branches(int $userId, array $branchIds): void
{
    ensure_user_branches_schema();
    $clean = array_values(array_unique(array_filter(array_map('intval', $branchIds), static fn($v) => $v > 0)));
    $pdo = db();
    $pdo->prepare('DELETE FROM user_branches WHERE user_id = ?')->execute([$userId]);
    if ($clean) {
        $ins = $pdo->prepare('INSERT IGNORE INTO user_branches (user_id, branch_id) VALUES (?, ?)');
        foreach ($clean as $bid) {
            $ins->execute([$userId, $bid]);
        }
    }
}

/** Login: regenerasi session ID untuk mencegah session fixation. */
function login_user(array $user): void
{
    session_regenerate_id(true);
    $name = $user['full_name'] ?? null;
    $branchId = $user['branch_id'] !== null ? (int) $user['branch_id'] : null;
    $branchIds = load_user_branch_ids((int) $user['id'], (string) $user['role'], $branchId);
    $_SESSION['user'] = [
        'id'          => (int) $user['id'],
        'username'    => $user['username'],
        'role'        => $user['role'],
        'employee_id' => $user['employee_id'] !== null ? (int) $user['employee_id'] : null,
        'branch_id'   => $branchId ?? ($branchIds[0] ?? null),
        'branch_ids'  => $branchIds,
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
    $branchId = $row['branch_id'] !== null ? (int) $row['branch_id'] : null;
    $branchIds = load_user_branch_ids((int) $_SESSION['user']['id'], (string) $row['role'], $branchId);
    $_SESSION['user']['role']        = $row['role'];
    $_SESSION['user']['branch_id']   = $branchId ?? ($branchIds[0] ?? null);
    $_SESSION['user']['branch_ids']  = $branchIds;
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
