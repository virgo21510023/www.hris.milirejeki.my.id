<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';

if (is_logged_in()) {
    redirect('modules/dashboard/index.php');
}

$error = '';
$username = '';

if (is_post()) {
    verify_csrf();
    $username = (string) input('username');
    $password = (string) ($_POST['password'] ?? '');
    $ip = client_ip();

    if (login_is_locked($ip)) {
        $error = 'Terlalu banyak percobaan gagal. Coba lagi dalam ' . (int) ceil(LOGIN_LOCK_SECONDS / 60) . ' menit.';
    } elseif ($username === '' || $password === '') {
        $error = 'Username dan password wajib diisi.';
    } else {
        $stmt = db()->prepare(
            'SELECT u.id, u.username, u.password_hash, u.role, u.employee_id, u.branch_id, u.is_active, e.full_name
               FROM users u
          LEFT JOIN employees e ON e.id = u.employee_id
              WHERE u.username = ? OR (u.email IS NOT NULL AND u.email = ?)
              LIMIT 1'
        );
        $stmt->execute([$username, $username]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password_hash'])) {
            if ((int) $user['is_active'] !== 1) {
                $error = 'Akun Anda dinonaktifkan. Hubungi Admin DC.';
            } else {
                // Upgrade hash otomatis jika algoritma/cost berubah
                if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                    db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                        ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
                }
                login_clear_failures($ip);
                login_user($user);
                write_log('auth', 'LOGIN OK user=' . $user['username'] . ' ip=' . $ip);
                redirect('modules/dashboard/index.php');
            }
        } else {
            login_record_failure($ip, $username);
            write_log('auth', 'LOGIN FAIL user=' . $username . ' ip=' . $ip);
            $error = 'Username atau password salah.';
        }
    }
}
$flashes = flash_messages();
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#ffffff">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="HRIS MR">
    <meta name="robots" content="noindex, nofollow">
    <title>Masuk &middot; <?= e(APP_NAME) ?></title>
    <?= theme_boot_script() ?>
    <link rel="manifest" href="<?= e(url('manifest.json')) ?>">
    <link rel="apple-touch-icon" href="<?= e(asset('img/icon-192.png')) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="<?= e(asset('css/app.css')) ?>" rel="stylesheet">
</head>
<body>
<div class="login-wrap">
    <div class="login-card">
        <div class="text-center mb-4">
            <div class="brand-logo mb-3">MR</div>
            <h1 class="h5 fw-bold mb-1">Masuk ke HRIS</h1>
            <p class="text-muted small mb-0"><?= e(APP_COMPANY) ?></p>
        </div>

        <?php foreach ($flashes as $f): ?>
            <div class="alert alert-<?= e($f['type']) ?> alert-soft small py-2"><?= e($f['message']) ?></div>
        <?php endforeach; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger alert-soft small py-2"><i class="bi bi-exclamation-circle me-1"></i><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" class="needs-validation" novalidate data-once autocomplete="on">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="username">Username atau Email</label>
                <input type="text" class="form-control" id="username" name="username" value="<?= e($username) ?>" required autofocus autocomplete="username" maxlength="120">
                <div class="invalid-feedback">Username wajib diisi.</div>
            </div>
            <div class="mb-4">
                <label class="form-label" for="password">Password</label>
                <div class="input-group has-validation">
                    <input type="password" class="form-control" id="password" name="password" required autocomplete="current-password" style="border-radius:10px 0 0 10px">
                    <button class="btn btn-toggle-pass" type="button" data-toggle-pass="#password" aria-label="Tampilkan password"><i class="bi bi-eye"></i></button>
                    <div class="invalid-feedback">Password wajib diisi.</div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary w-100 py-2 rounded-pill">Masuk</button>
        </form>

        <p class="text-center text-muted mt-4 mb-0" style="font-size:.75rem">
            Lupa password? Hubungi Admin DC.<br>&copy; <?= date('Y') ?> <?= e(APP_COMPANY) ?>
        </p>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= e(asset('js/app.js')) ?>"></script>
</body>
</html>
