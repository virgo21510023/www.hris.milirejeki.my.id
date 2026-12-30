<?php
/**
 * Halaman Pengaturan Akun Saya: ubah username & password login milik sendiri (semua role).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_login();

$pdo = db();
$u   = current_user();

$st = $pdo->prepare('SELECT id, username, email, password_hash FROM users WHERE id = ? LIMIT 1');
$st->execute([(int) $u['id']]);
$account = $st->fetch();
if (!$account) {
    logout_user();
    redirect('modules/auth/login.php');
}

$errors   = [];
$username = (string) $account['username'];

if (is_post()) {
    verify_csrf();

    $username    = trim((string) input('username'));
    $currentPass = (string) ($_POST['current_password'] ?? '');
    $newPass     = (string) ($_POST['new_password'] ?? '');
    $confirmPass = (string) ($_POST['confirm_password'] ?? '');

    if ($currentPass === '' || !password_verify($currentPass, (string) $account['password_hash'])) {
        $errors['current_password'] = 'Password saat ini salah.';
    }

    if ($username === '') {
        $errors['username'] = 'Username wajib diisi.';
    } elseif (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $username)) {
        $errors['username'] = 'Username harus 3–50 karakter (huruf, angka, titik, garis bawah, atau strip).';
    } elseif ($username !== $account['username']) {
        $dup = $pdo->prepare('SELECT id FROM users WHERE username = ? AND id <> ? LIMIT 1');
        $dup->execute([$username, (int) $account['id']]);
        if ($dup->fetch()) {
            $errors['username'] = 'Username sudah digunakan akun lain.';
        }
    }

    if ($newPass !== '') {
        if (strlen($newPass) < 6) {
            $errors['new_password'] = 'Password baru minimal 6 karakter.';
        } elseif ($newPass !== $confirmPass) {
            $errors['confirm_password'] = 'Konfirmasi password baru tidak sama.';
        }
    }

    if (!$errors) {
        $changedUser = $username !== $account['username'];
        $changedPass = $newPass !== '';

        if (!$changedUser && !$changedPass) {
            flash('info', 'Tidak ada perubahan yang disimpan.');
            redirect('modules/auth/account.php');
        }

        if ($changedPass) {
            $pdo->prepare('UPDATE users SET username = ?, password_hash = ? WHERE id = ?')
                ->execute([$username, password_hash($newPass, PASSWORD_DEFAULT), (int) $account['id']]);
        } else {
            $pdo->prepare('UPDATE users SET username = ? WHERE id = ?')
                ->execute([$username, (int) $account['id']]);
        }

        $_SESSION['user']['username'] = $username;
        write_log('auth', 'SELF_UPDATE user_id=' . $account['id'] . ' new_username=' . $username . ' pass_changed=' . ($changedPass ? '1' : '0'));
        flash('success', 'Pengaturan akun login berhasil diperbarui.');
        redirect('modules/auth/account.php');
    }
}

$pageTitle  = 'Akun Saya';
$activeMenu = '';
require __DIR__ . '/../../includes/header.php';
?>
<div class="mx-auto" style="max-width:540px">
    <a href="<?= e(url('modules/dashboard/index.php')) ?>" class="small text-muted d-inline-flex align-items-center gap-1 mb-2">
        <i class="bi bi-arrow-left"></i> Kembali ke Dashboard
    </a>

    <div class="card-soft">
        <div class="card-header">
            <i class="bi bi-person-gear me-1 text-primary"></i> Ubah Username &amp; Password
        </div>
        <div class="card-body">
            <form method="post" class="needs-validation" novalidate data-once>
                <?= csrf_field() ?>

                <div class="mb-3">
                    <label class="form-label required" for="acc_username">Username Login</label>
                    <input type="text"
                           class="form-control<?= invalid_class($errors, 'username') ?>"
                           id="acc_username"
                           name="username"
                           value="<?= e($username) ?>"
                           required
                           minlength="3"
                           maxlength="50"
                           autocomplete="username">
                    <div class="invalid-feedback"><?= e($errors['username'] ?? 'Username wajib diisi.') ?></div>
                    <div class="form-text">Digunakan untuk masuk ke HRIS (3–50 karakter: huruf, angka, titik, underscore, strip).</div>
                </div>

                <hr class="my-3">

                <div class="mb-3">
                    <label class="form-label" for="new_password">Password Baru <span class="text-muted small">(opsional)</span></label>
                    <input type="password"
                           class="form-control<?= invalid_class($errors, 'new_password') ?>"
                           id="new_password"
                           name="new_password"
                           minlength="6"
                           autocomplete="new-password"
                           placeholder="Kosongkan jika tidak ingin ganti password">
                    <div class="invalid-feedback"><?= e($errors['new_password'] ?? 'Minimal 6 karakter.') ?></div>
                </div>

                <div class="mb-3">
                    <label class="form-label" for="confirm_password">Konfirmasi Password Baru</label>
                    <input type="password"
                           class="form-control<?= invalid_class($errors, 'confirm_password') ?>"
                           id="confirm_password"
                           name="confirm_password"
                           autocomplete="new-password"
                           placeholder="Ulangi password baru">
                    <div class="invalid-feedback"><?= e($errors['confirm_password'] ?? 'Konfirmasi password tidak cocok.') ?></div>
                </div>

                <hr class="my-3">

                <div class="mb-4">
                    <label class="form-label required" for="current_password">Password Saat Ini</label>
                    <input type="password"
                           class="form-control<?= invalid_class($errors, 'current_password') ?>"
                           id="current_password"
                           name="current_password"
                           required
                           autocomplete="current-password"
                           placeholder="Masukkan password saat ini untuk konfirmasi">
                    <div class="invalid-feedback"><?= e($errors['current_password'] ?? 'Password saat ini wajib diisi.') ?></div>
                </div>

                <div class="d-flex justify-content-end gap-2">
                    <a href="<?= e(url('modules/dashboard/index.php')) ?>" class="btn btn-light rounded-pill px-4">Batal</a>
                    <button type="submit" class="btn btn-primary rounded-pill px-4"><i class="bi bi-check2 me-1"></i>Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
