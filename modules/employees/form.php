<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc');

$pdo = db();
$id = (int) input('id', 0);
$isEdit = $id > 0;
$activeMenu = 'employees';
$pageTitle  = $isEdit ? 'Ubah Karyawan' : 'Tambah Karyawan';

$data = [
    'nik' => '', 'pin_mesin' => '', 'full_name' => '', 'gender' => '', 'email' => '', 'phone' => '',
    'no_ktp' => '', 'bank_name' => '', 'bank_account' => '',
    'origin_branch_id' => (string) input('branch', ''), 'position' => '', 'join_date' => date('Y-m-d'),
    'birth_date' => '', 'base_salary' => '0', 'employment_status' => 'aktif', 'contract_end_date' => '', 'resign_date' => '',
];
$account = null;

if ($isEdit) {
    $st = $pdo->prepare('SELECT * FROM employees WHERE id = ?');
    $st->execute([$id]);
    $found = $st->fetch();
    if (!$found) {
        flash('danger', 'Karyawan tidak ditemukan.');
        redirect('modules/employees/index.php');
    }
    $data = array_map(static fn($v) => (string) ($v ?? ''), $found);
    $st = $pdo->prepare("SELECT id, username, role, is_active FROM users WHERE employee_id = ? AND role <> 'admin_dc' LIMIT 1");
    $st->execute([$id]);
    $account = $st->fetch() ?: null;
}

$acc = [
    'enabled'  => $account && (int) $account['is_active'] === 1,
    'username' => $account['username'] ?? '',
    'role'     => $account['role'] ?? 'karyawan',
];

$branches = $pdo->query('SELECT id, code, name, is_active FROM branches ORDER BY is_active DESC, id')->fetchAll();
$branchIds = array_map(static fn($b) => (int) $b['id'], $branches);

$errors = [];
if (is_post()) {
    verify_csrf();
    foreach (array_keys($data) as $k) {
        if (array_key_exists($k, $_POST)) {
            $data[$k] = (string) input($k);
        }
    }
    $data['nik'] = strtoupper($data['nik']);
    $salaryRaw = preg_replace('/[^\d]/', '', $data['base_salary']);
    $data['base_salary'] = $salaryRaw === '' ? '0' : $salaryRaw;

    $acc['enabled']  = isset($_POST['acc_enabled']);
    $acc['username'] = strtolower((string) input('acc_username'));
    $acc['role']     = in_array(input('acc_role'), ['karyawan', 'spv', 'admin_cabang'], true) ? (string) input('acc_role') : 'karyawan';
    $accPassword     = (string) ($_POST['acc_password'] ?? '');

    // --- Validasi data karyawan ---
    if ($data['nik'] === '') {
        $errors['nik'] = 'NIK wajib diisi.';
    } elseif (!preg_match('/^[A-Z0-9.\-\/]{3,30}$/', $data['nik'])) {
        $errors['nik'] = 'NIK 3–30 karakter (huruf, angka, titik, minus, garis miring).';
    } else {
        $st = $pdo->prepare('SELECT COUNT(*) FROM employees WHERE nik = ? AND id <> ?');
        $st->execute([$data['nik'], $id]);
        if ((int) $st->fetchColumn() > 0) {
            $errors['nik'] = 'NIK sudah terdaftar.';
        }
    }
    if ($data['pin_mesin'] !== '') {
        if (!preg_match('/^\d{1,20}$/', $data['pin_mesin'])) {
            $errors['pin_mesin'] = 'PIN mesin hanya angka (maks. 20 digit).';
        } else {
            $st = $pdo->prepare('SELECT full_name FROM employees WHERE pin_mesin = ? AND id <> ?');
            $st->execute([$data['pin_mesin'], $id]);
            if ($owner = $st->fetchColumn()) {
                $errors['pin_mesin'] = 'PIN sudah dipakai oleh ' . $owner . '.';
            }
        }
    }
    if ($data['full_name'] === '') {
        $errors['full_name'] = 'Nama lengkap wajib diisi.';
    } elseif (mb_strlen($data['full_name']) > 120) {
        $errors['full_name'] = 'Nama maksimal 120 karakter.';
    }
    if ($data['gender'] !== '' && !in_array($data['gender'], ['L', 'P'], true)) {
        $errors['gender'] = 'Jenis kelamin tidak valid.';
    }
    if ($data['email'] !== '' && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Format email tidak valid.';
    }
    if ($data['phone'] !== '' && !preg_match('/^[0-9+\-\s]{8,25}$/', $data['phone'])) {
        $errors['phone'] = 'Nomor telepon 8–25 digit.';
    }
    if ($data['no_ktp'] !== '' && !preg_match('/^\d{10,20}$/', $data['no_ktp'])) {
        $errors['no_ktp'] = 'No. KTP harus berupa 10–20 digit angka.';
    }
    if (mb_strlen($data['bank_name']) > 30) {
        $errors['bank_name'] = 'Nama bank maksimal 30 karakter.';
    }
    if ($data['bank_account'] !== '' && !preg_match('/^[0-9\-\s]{5,40}$/', $data['bank_account'])) {
        $errors['bank_account'] = 'No. rekening tidak valid (5–40 karakter angka).';
    }
    if (!in_array((int) $data['origin_branch_id'], $branchIds, true)) {
        $errors['origin_branch_id'] = 'Pilih cabang asal.';
    }
    if (mb_strlen($data['position']) > 80) {
        $errors['position'] = 'Jabatan maksimal 80 karakter.';
    }
    if ($data['join_date'] === '' || !valid_date($data['join_date'])) {
        $errors['join_date'] = 'Tanggal masuk wajib dan harus valid.';
    }
    if ($data['birth_date'] !== '') {
        if (!valid_date($data['birth_date'])) {
            $errors['birth_date'] = 'Tanggal lahir tidak valid.';
        } elseif ($data['birth_date'] > date('Y-m-d', strtotime('-15 years'))) {
            $errors['birth_date'] = 'Usia minimal 15 tahun.';
        }
    }
    if (!ctype_digit($data['base_salary']) || strlen($data['base_salary']) > 12) {
        $errors['base_salary'] = 'Gaji pokok harus berupa angka.';
    }
    if (!in_array($data['employment_status'], ['aktif', 'magang', 'resign'], true)) {
        $errors['employment_status'] = 'Status tidak valid.';
    }
    if ($data['contract_end_date'] !== '') {
        if (!valid_date($data['contract_end_date'])) {
            $errors['contract_end_date'] = 'Tanggal akhir kontrak tidak valid.';
        } elseif (valid_date($data['join_date']) && $data['contract_end_date'] < $data['join_date']) {
            $errors['contract_end_date'] = 'Akhir kontrak tidak boleh sebelum tanggal masuk.';
        }
    }
    if ($data['resign_date'] !== '' && !valid_date($data['resign_date'])) {
        $errors['resign_date'] = 'Tanggal resign tidak valid.';
    }

    // --- Validasi akun login (opsional) ---
    if ($acc['enabled']) {
        if (!preg_match('/^[a-z0-9._]{3,50}$/', $acc['username'])) {
            $errors['acc_username'] = 'Username 3–50 karakter (huruf kecil, angka, titik, underscore).';
        } else {
            $st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ? AND id <> ?');
            $st->execute([$acc['username'], (int) ($account['id'] ?? 0)]);
            if ((int) $st->fetchColumn() > 0) {
                $errors['acc_username'] = 'Username sudah dipakai.';
            }
        }
        if (!$account && strlen($accPassword) < 8) {
            $errors['acc_password'] = 'Password minimal 8 karakter untuk akun baru.';
        } elseif ($account && $accPassword !== '' && strlen($accPassword) < 8) {
            $errors['acc_password'] = 'Password minimal 8 karakter.';
        }
    }

    if (!$errors) {
        $params = [
            $data['nik'], $data['pin_mesin'] ?: null, $data['full_name'], $data['gender'] ?: null,
            $data['email'] ?: null, $data['phone'] ?: null, $data['no_ktp'] ?: null,
            $data['bank_name'] !== '' ? strtoupper($data['bank_name']) : null, $data['bank_account'] ?: null,
            (int) $data['origin_branch_id'], $data['position'] ?: null, $data['join_date'], $data['birth_date'] ?: null,
            $data['base_salary'], $data['employment_status'], $data['contract_end_date'] ?: null, $data['resign_date'] ?: null,
        ];
        try {
            $pdo->beginTransaction();
            if ($isEdit) {
                $params[] = $id;
                $pdo->prepare('UPDATE employees SET nik=?, pin_mesin=?, full_name=?, gender=?, email=?, phone=?, no_ktp=?, bank_name=?, bank_account=?, origin_branch_id=?, position=?,
                               join_date=?, birth_date=?, base_salary=?, employment_status=?, contract_end_date=?, resign_date=? WHERE id=?')
                    ->execute($params);
                $empId = $id;
            } else {
                $pdo->prepare('INSERT INTO employees (nik, pin_mesin, full_name, gender, email, phone, no_ktp, bank_name, bank_account, origin_branch_id, position,
                               join_date, birth_date, base_salary, employment_status, contract_end_date, resign_date)
                               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute($params);
                $empId = (int) $pdo->lastInsertId();
            }

            // Sinkronisasi akun login
            $branchForUser = in_array($acc['role'], ['spv', 'admin_cabang'], true) ? (int) $data['origin_branch_id'] : null;
            $active = $acc['enabled'] && $data['employment_status'] !== 'resign' ? 1 : 0;
            if ($acc['enabled'] && !$account) {
                $pdo->prepare('INSERT INTO users (username, email, password_hash, role, employee_id, branch_id, is_active) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$acc['username'], $data['email'] ?: null, password_hash($accPassword, PASSWORD_DEFAULT), $acc['role'], $empId, $branchForUser, $active]);
            } elseif ($account) {
                if ($acc['enabled']) {
                    $pdo->prepare('UPDATE users SET username=?, email=?, role=?, branch_id=?, is_active=? WHERE id=?')
                        ->execute([$acc['username'], $data['email'] ?: null, $acc['role'], $branchForUser, $active, $account['id']]);
                    if ($accPassword !== '') {
                        $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')
                            ->execute([password_hash($accPassword, PASSWORD_DEFAULT), $account['id']]);
                    }
                } else {
                    $pdo->prepare('UPDATE users SET is_active = 0 WHERE id = ?')->execute([$account['id']]);
                }
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            error_log('[employees.save] ' . $ex->getMessage());
            flash('danger', 'Gagal menyimpan data: ' . (DEV_MODE ? $ex->getMessage() : 'terjadi kesalahan.'));
            redirect('modules/employees/form.php' . ($isEdit ? '?id=' . $id : ''));
        }

        write_log('audit', ($isEdit ? 'UPDATE' : 'CREATE') . ' employee id=' . $empId . ' nik=' . $data['nik'] . ' by=' . current_user()['username']);
        flash('success', 'Data karyawan "' . $data['full_name'] . '" berhasil ' . ($isEdit ? 'diperbarui.' : 'ditambahkan.'));
        redirect('modules/employees/index.php');
    }
}

$sel = static fn($a, $b) => (string) $a === (string) $b ? 'selected' : '';

require __DIR__ . '/../../includes/header.php';
?>
<div class="mx-auto" style="max-width:920px">
    <a href="<?= e(url('modules/employees/index.php')) ?>" class="small text-muted d-inline-flex align-items-center gap-1 mb-2"><i class="bi bi-arrow-left"></i> Kembali ke daftar</a>

    <?php if ($errors): ?>
        <div class="alert alert-danger alert-soft small"><i class="bi bi-exclamation-circle me-1"></i>Terdapat <?= count($errors) ?> isian yang perlu diperbaiki.</div>
    <?php endif; ?>

    <form method="post" class="needs-validation" novalidate data-once>
        <?= csrf_field() ?>

        <div class="card-soft mb-3">
            <div class="card-header"><i class="bi bi-person-vcard me-1 text-primary"></i> Data Pribadi</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label required" for="full_name">Nama Lengkap</label>
                        <input type="text" class="form-control<?= invalid_class($errors, 'full_name') ?>" id="full_name" name="full_name" value="<?= e($data['full_name']) ?>" required maxlength="120">
                        <div class="invalid-feedback"><?= e($errors['full_name'] ?? 'Nama lengkap wajib diisi.') ?></div>
                    </div>
                    <div class="col-md-3 col-6">
                        <label class="form-label required" for="nik">NIK</label>
                        <input type="text" class="form-control text-uppercase<?= invalid_class($errors, 'nik') ?>" id="nik" name="nik" value="<?= e($data['nik']) ?>" required maxlength="30" placeholder="MR-0001">
                        <div class="invalid-feedback"><?= e($errors['nik'] ?? 'NIK wajib diisi.') ?></div>
                    </div>
                    <div class="col-md-3 col-6">
                        <label class="form-label" for="pin_mesin">PIN Mesin Absen</label>
                        <input type="text" inputmode="numeric" class="form-control<?= invalid_class($errors, 'pin_mesin') ?>" id="pin_mesin" name="pin_mesin" value="<?= e($data['pin_mesin']) ?>" maxlength="20" pattern="\d{1,20}">
                        <div class="invalid-feedback"><?= e($errors['pin_mesin'] ?? 'Hanya angka.') ?></div>
                    </div>
                    <div class="col-md-4 col-6">
                        <label class="form-label" for="gender">Jenis Kelamin</label>
                        <select class="form-select<?= invalid_class($errors, 'gender') ?>" id="gender" name="gender">
                            <option value="">— Pilih —</option>
                            <option value="L" <?= $sel($data['gender'], 'L') ?>>Laki-laki (L)</option>
                            <option value="P" <?= $sel($data['gender'], 'P') ?>>Perempuan (P)</option>
                        </select>
                        <div class="invalid-feedback"><?= e($errors['gender'] ?? 'Jenis kelamin tidak valid.') ?></div>
                    </div>
                    <div class="col-md-4 col-6">
                        <label class="form-label" for="birth_date">Tanggal Lahir</label>
                        <input type="date" class="form-control<?= invalid_class($errors, 'birth_date') ?>" id="birth_date" name="birth_date" value="<?= e($data['birth_date']) ?>" max="<?= date('Y-m-d', strtotime('-15 years')) ?>">
                        <div class="invalid-feedback"><?= e($errors['birth_date'] ?? 'Tanggal lahir tidak valid.') ?></div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="no_ktp">No. KTP (NIK Kependudukan)</label>
                        <input type="text" inputmode="numeric" class="form-control<?= invalid_class($errors, 'no_ktp') ?>" id="no_ktp" name="no_ktp" value="<?= e($data['no_ktp']) ?>" maxlength="20" pattern="\d{10,20}" placeholder="16 digit KTP">
                        <div class="invalid-feedback"><?= e($errors['no_ktp'] ?? 'No. KTP 10–20 digit angka.') ?></div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="phone">No. Telepon / WA</label>
                        <input type="tel" class="form-control<?= invalid_class($errors, 'phone') ?>" id="phone" name="phone" value="<?= e($data['phone']) ?>" maxlength="25" pattern="[0-9+\-\s]{8,25}" placeholder="08xxxxxxxxxx">
                        <div class="invalid-feedback"><?= e($errors['phone'] ?? 'Nomor telepon 8–25 digit.') ?></div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="email">Email</label>
                        <input type="email" class="form-control<?= invalid_class($errors, 'email') ?>" id="email" name="email" value="<?= e($data['email']) ?>" maxlength="120" placeholder="nama@email.com">
                        <div class="invalid-feedback"><?= e($errors['email'] ?? 'Format email tidak valid.') ?></div>
                        <div class="form-text">Digunakan untuk pengiriman slip gaji melalui email.</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card-soft mb-3">
            <div class="card-header"><i class="bi bi-briefcase me-1 text-primary"></i> Kepegawaian &amp; Rekening</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label required" for="origin_branch_id">Cabang Asal</label>
                        <select class="form-select<?= invalid_class($errors, 'origin_branch_id') ?>" id="origin_branch_id" name="origin_branch_id" required>
                            <option value="">— Pilih cabang —</option>
                            <?php foreach ($branches as $b): ?>
                                <option value="<?= (int) $b['id'] ?>" <?= $sel($data['origin_branch_id'], $b['id']) ?>><?= e($b['name']) ?><?= (int) $b['is_active'] ? '' : ' (nonaktif)' ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="invalid-feedback"><?= e($errors['origin_branch_id'] ?? 'Pilih cabang asal.') ?></div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="position">Jabatan</label>
                        <input type="text" class="form-control<?= invalid_class($errors, 'position') ?>" id="position" name="position" value="<?= e($data['position']) ?>" maxlength="80" list="positionList" placeholder="Kasir, Pramuniaga, Gudang...">
                        <datalist id="positionList">
                            <?php foreach (['Kepala Toko', 'Supervisor', 'Kasir', 'Pramuniaga', 'Staff Gudang', 'Driver', 'Admin', 'Helper'] as $p): ?><option value="<?= e($p) ?>"><?php endforeach; ?>
                        </datalist>
                        <div class="invalid-feedback"><?= e($errors['position'] ?? '') ?></div>
                    </div>
                    <div class="col-md-3 col-6">
                        <label class="form-label required" for="join_date">Tanggal Masuk</label>
                        <input type="date" class="form-control<?= invalid_class($errors, 'join_date') ?>" id="join_date" name="join_date" value="<?= e($data['join_date']) ?>" required>
                        <div class="invalid-feedback"><?= e($errors['join_date'] ?? 'Tanggal masuk wajib diisi.') ?></div>
                    </div>
                    <div class="col-md-3 col-6">
                        <label class="form-label required" for="employment_status">Status</label>
                        <select class="form-select<?= invalid_class($errors, 'employment_status') ?>" id="employment_status" name="employment_status" required>
                            <option value="aktif" <?= $sel($data['employment_status'], 'aktif') ?>>Aktif</option>
                            <option value="magang" <?= $sel($data['employment_status'], 'magang') ?>>Magang</option>
                            <option value="resign" <?= $sel($data['employment_status'], 'resign') ?>>Resign</option>
                        </select>
                    </div>
                    <div class="col-md-3 col-6">
                        <label class="form-label" for="contract_end_date">Akhir Kontrak</label>
                        <input type="date" class="form-control<?= invalid_class($errors, 'contract_end_date') ?>" id="contract_end_date" name="contract_end_date" value="<?= e($data['contract_end_date']) ?>">
                        <div class="invalid-feedback"><?= e($errors['contract_end_date'] ?? 'Tanggal tidak valid.') ?></div>
                        <div class="form-text">Kosongkan jika tetap.</div>
                    </div>
                    <div class="col-md-3 col-6">
                        <label class="form-label" for="resign_date">Tanggal Resign</label>
                        <input type="date" class="form-control<?= invalid_class($errors, 'resign_date') ?>" id="resign_date" name="resign_date" value="<?= e($data['resign_date']) ?>">
                        <div class="invalid-feedback"><?= e($errors['resign_date'] ?? 'Tanggal tidak valid.') ?></div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="base_salary">Gaji Pokok</label>
                        <div class="input-group has-validation">
                            <span class="input-group-text" style="border-radius:10px 0 0 10px">Rp</span>
                            <input type="text" inputmode="numeric" class="form-control<?= invalid_class($errors, 'base_salary') ?>" id="base_salary" name="base_salary"
                                   value="<?= e(number_format((float) $data['base_salary'], 0, ',', '.')) ?>" maxlength="16">
                            <div class="invalid-feedback"><?= e($errors['base_salary'] ?? 'Harus berupa angka.') ?></div>
                        </div>
                    </div>
                    <div class="col-md-3 col-5">
                        <label class="form-label" for="bank_name">Nama Bank</label>
                        <input type="text" class="form-control text-uppercase<?= invalid_class($errors, 'bank_name') ?>" id="bank_name" name="bank_name" value="<?= e($data['bank_name']) ?>" maxlength="30" list="bankList" placeholder="MANDIRI, BCA...">
                        <datalist id="bankList">
                            <?php foreach (['MANDIRI', 'BCA', 'BRI', 'BNI', 'BSI', 'CIMB NIAGA', 'BTN', 'PERMATA'] as $bk): ?><option value="<?= e($bk) ?>"><?php endforeach; ?>
                        </datalist>
                        <div class="invalid-feedback"><?= e($errors['bank_name'] ?? '') ?></div>
                    </div>
                    <div class="col-md-5 col-7">
                        <label class="form-label" for="bank_account">No. Rekening</label>
                        <input type="text" inputmode="numeric" class="form-control<?= invalid_class($errors, 'bank_account') ?>" id="bank_account" name="bank_account" value="<?= e($data['bank_account']) ?>" maxlength="40" placeholder="Nomor rekening gaji">
                        <div class="invalid-feedback"><?= e($errors['bank_account'] ?? 'Nomor rekening tidak valid.') ?></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card-soft mb-3">
            <div class="card-header d-flex align-items-center">
                <span><i class="bi bi-key me-1 text-primary"></i> Akun Login HRIS</span>
                <div class="form-check form-switch ms-auto mb-0">
                    <input class="form-check-input" type="checkbox" role="switch" id="acc_enabled" name="acc_enabled" value="1" <?= $acc['enabled'] ? 'checked' : '' ?>>
                    <label class="form-check-label small" for="acc_enabled">Aktifkan</label>
                </div>
            </div>
            <div class="card-body" id="accFields">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="acc_username">Username</label>
                        <input type="text" class="form-control text-lowercase<?= invalid_class($errors, 'acc_username') ?>" id="acc_username" name="acc_username" value="<?= e($acc['username']) ?>" maxlength="50" autocomplete="off">
                        <div class="invalid-feedback"><?= e($errors['acc_username'] ?? '') ?></div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="acc_role">Hak Akses</label>
                        <select class="form-select" id="acc_role" name="acc_role">
                            <option value="karyawan" <?= $sel($acc['role'], 'karyawan') ?>>Karyawan</option>
                            <option value="admin_cabang" <?= $sel($acc['role'], 'admin_cabang') ?>>Admin Cabang (cabang asal)</option>
                            <option value="spv" <?= $sel($acc['role'], 'spv') ?>>Supervisor (cabang asal)</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="acc_password"><?= $account ? 'Reset Password' : 'Password' ?></label>
                        <input type="password" class="form-control<?= invalid_class($errors, 'acc_password') ?>" id="acc_password" name="acc_password" minlength="8" autocomplete="new-password" placeholder="<?= $account ? 'Kosongkan jika tidak diubah' : 'Min. 8 karakter' ?>">
                        <div class="invalid-feedback"><?= e($errors['acc_password'] ?? 'Minimal 8 karakter.') ?></div>
                    </div>
                </div>
                <div class="form-text mt-2">SPV otomatis menaungi cabang asal karyawan ini. Akun dinonaktifkan otomatis bila status Resign.</div>
            </div>
        </div>

        <div class="d-flex justify-content-end gap-2 mb-4">
            <a href="<?= e(url('modules/employees/index.php')) ?>" class="btn btn-light rounded-pill px-4">Batal</a>
            <button type="submit" class="btn btn-primary rounded-pill px-4"><i class="bi bi-check2 me-1"></i>Simpan</button>
        </div>
    </form>
</div>
<script>
(function () {
    // Format ribuan untuk gaji pokok
    var sal = document.getElementById('base_salary');
    sal.addEventListener('input', function () {
        var n = sal.value.replace(/\D/g, '');
        sal.value = n ? Number(n).toLocaleString('id-ID') : '';
    });
    // Toggle field akun
    var sw = document.getElementById('acc_enabled'), box = document.getElementById('accFields');
    var nik = document.getElementById('nik'), user = document.getElementById('acc_username');
    function sync() {
        box.style.opacity = sw.checked ? 1 : .45;
        box.querySelectorAll('input,select').forEach(function (el) { el.disabled = !sw.checked; });
        if (sw.checked && !user.value && nik.value) user.value = nik.value.toLowerCase().replace(/[^a-z0-9._]/g, '');
    }
    sw.addEventListener('change', sync);
    sync();
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
