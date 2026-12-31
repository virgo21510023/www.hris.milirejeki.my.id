<?php
/**
 * Modul Manajemen User (Khusus Admin DC).
 * Kelola akun login (RBAC), generate akun otomatis dari Master Karyawan,
 * reset password, dan aktivasi/nonaktifkan user.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc');

$pdo = db();
$u   = current_user();

if (is_post()) {
    verify_csrf();
    $action = (string) input('action');

    /* ---------- 1. Tambah / Edit User ---------- */
    if ($action === 'save') {
        $id          = (int) input('id', 0);
        $employeeId  = (int) input('employee_id', 0);
        $username    = trim((string) input('username'));
        $email       = trim((string) input('email'));
        $password    = (string) ($_POST['password'] ?? '');
        $role        = (string) input('role', 'karyawan');
        $branchId    = (int) input('branch_id', 0);
        $branchIds   = array_values(array_unique(array_filter(
            array_map('intval', is_array($_POST['branch_ids'] ?? null) ? $_POST['branch_ids'] : []),
            static fn($v) => $v > 0
        )));
        if ($role === 'spv' && !$branchIds && $branchId > 0) {
            $branchIds = [$branchId];
        }
        $isActive    = (int) input('is_active', 1) === 1 ? 1 : 0;

        $errors = [];
        if ($username === '') {
            $errors[] = 'Username wajib diisi.';
        } elseif (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $username)) {
            $errors[] = 'Username harus 3–50 karakter (huruf, angka, titik, garis bawah, atau strip).';
        }

        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Format email tidak valid.';
        }

        if (!in_array($role, ['admin_dc', 'spv', 'admin_cabang', 'karyawan'], true)) {
            $errors[] = 'Role tidak valid.';
        }

        if ($role === 'admin_cabang' && $branchId <= 0) {
            $errors[] = 'Cabang wajib dipilih untuk role Admin Cabang.';
        }
        if ($role === 'spv' && empty($branchIds)) {
            $errors[] = 'Pilih minimal 1 cabang/outlet untuk role SPV.';
        }

        if ($id === 0) {
            if ($password === '' || strlen($password) < 6) {
                $errors[] = 'Password wajib diisi minimal 6 karakter.';
            }
        } elseif ($password !== '' && strlen($password) < 6) {
            $errors[] = 'Password baru minimal 6 karakter.';
        }

        // Cegah Admin DC menonaktifkan atau menurunkan role akunnya sendiri
        if ($id > 0 && $id === (int) $u['id']) {
            if ($isActive === 0) {
                $errors[] = 'Anda tidak dapat menonaktifkan akun Anda sendiri.';
            }
            if ($role !== 'admin_dc') {
                $errors[] = 'Anda tidak dapat mengubah role akun Anda sendiri.';
            }
        }

        // Cek duplikasi username
        if (!$errors) {
            $stDup = $pdo->prepare('SELECT id FROM users WHERE username = ? AND id <> ? LIMIT 1');
            $stDup->execute([$username, $id]);
            if ($stDup->fetch()) {
                $errors[] = "Username '{$username}' sudah digunakan akun lain.";
            }
        }

        // Cek apakah employee_id sudah terhubung ke akun lain
        if (!$errors && $employeeId > 0) {
            $stEmp = $pdo->prepare('SELECT id, username FROM users WHERE employee_id = ? AND id <> ? LIMIT 1');
            $stEmp->execute([$employeeId, $id]);
            if ($dupEmp = $stEmp->fetch()) {
                $errors[] = "Karyawan tersebut sudah terhubung dengan akun @{$dupEmp['username']}.";
            }
        }

        if ($errors) {
            flash('danger', implode(' ', $errors));
            redirect('modules/users/index.php');
        }

        $empVal   = $employeeId > 0 ? $employeeId : null;
        $emailVal = $email !== '' ? $email : null;
        if ($role === 'spv') {
            $branchVal = $branchIds[0] ?? null;
        } elseif ($role === 'admin_cabang' && $branchId > 0) {
            $branchVal = $branchId;
        } else {
            $branchVal = null;
        }

        if ($id === 0) {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $st = $pdo->prepare(
                'INSERT INTO users (username, email, password_hash, role, employee_id, branch_id, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([$username, $emailVal, $hash, $role, $empVal, $branchVal, $isActive]);
            $savedId = (int) $pdo->lastInsertId();
            save_user_branches($savedId, $role === 'spv' ? $branchIds : []);
            flash('success', "Akun @{$username} berhasil ditambahkan.");
        } else {
            if ($password !== '') {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $st = $pdo->prepare(
                    'UPDATE users
                        SET username = ?, email = ?, password_hash = ?, role = ?, employee_id = ?, branch_id = ?, is_active = ?
                      WHERE id = ?'
                );
                $st->execute([$username, $emailVal, $hash, $role, $empVal, $branchVal, $isActive, $id]);
            } else {
                $st = $pdo->prepare(
                    'UPDATE users
                        SET username = ?, email = ?, role = ?, employee_id = ?, branch_id = ?, is_active = ?
                      WHERE id = ?'
                );
                $st->execute([$username, $emailVal, $role, $empVal, $branchVal, $isActive, $id]);
            }
            save_user_branches($id, $role === 'spv' ? $branchIds : []);
            flash('success', "Akun @{$username} berhasil diperbarui.");
        }
        redirect('modules/users/index.php');
    }

    /* ---------- 2. Generate Akun Otomatis ---------- */
    if ($action === 'generate_auto') {
        $candidates = $pdo->query(
            "SELECT e.id, e.nik, e.full_name, e.email, e.birth_date
               FROM employees e
          LEFT JOIN users u ON u.employee_id = e.id
              WHERE e.employment_status = 'aktif'
                AND u.id IS NULL
           ORDER BY e.id ASC"
        )->fetchAll();

        if (!$candidates) {
            flash('info', 'Semua karyawan aktif sudah memiliki akun login.');
            redirect('modules/users/index.php');
        }

        $stCheck = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
        $stIns   = $pdo->prepare(
            "INSERT INTO users (username, email, password_hash, role, employee_id, branch_id, is_active)
             VALUES (?, ?, ?, 'karyawan', ?, NULL, 1)"
        );

        $created = 0;
        $skipped = 0;
        foreach ($candidates as $emp) {
            $uname = trim((string) $emp['nik']);
            if ($uname === '') {
                $skipped++;
                continue;
            }
            $stCheck->execute([$uname]);
            if ($stCheck->fetch()) {
                $skipped++;
                continue;
            }

            $plainPass = 'milirejeki123';
            if (!empty($emp['birth_date'])) {
                $ts = strtotime((string) $emp['birth_date']);
                if ($ts !== false) {
                    $plainPass = date('dmY', $ts);
                }
            }

            $stIns->execute([
                $uname,
                !empty($emp['email']) ? (string) $emp['email'] : null,
                password_hash($plainPass, PASSWORD_DEFAULT),
                (int) $emp['id'],
            ]);
            $created++;
        }

        $msg = "Berhasil membuat {$created} akun karyawan otomatis (username = NIK, password awal = tanggal lahir DDMMYYYY atau 'milirejeki123').";
        if ($skipped > 0) {
            $msg .= " {$skipped} karyawan dilewati karena NIK kosong atau username sudah dipakai.";
        }
        flash($created > 0 ? 'success' : 'warning', $msg);
        redirect('modules/users/index.php');
    }

    /* ---------- 3. Reset Password ---------- */
    if ($action === 'reset_password') {
        $id      = (int) input('id', 0);
        $newPass = (string) ($_POST['new_password'] ?? '');
        if ($newPass === '') {
            $newPass = 'milirejeki123';
        }
        if (strlen($newPass) < 6) {
            flash('danger', 'Password baru minimal 6 karakter.');
            redirect('modules/users/index.php');
        }

        $stUser = $pdo->prepare('SELECT username FROM users WHERE id = ? LIMIT 1');
        $stUser->execute([$id]);
        $target = $stUser->fetch();
        if (!$target) {
            flash('danger', 'Akun tidak ditemukan.');
            redirect('modules/users/index.php');
        }

        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($newPass, PASSWORD_DEFAULT), $id]);

        flash('success', "Password akun @{$target['username']} berhasil direset.");
        redirect('modules/users/index.php');
    }

    /* ---------- 4. Nonaktifkan / Aktifkan User ---------- */
    if ($action === 'toggle_active') {
        $id = (int) input('id', 0);
        if ($id === (int) $u['id']) {
            flash('danger', 'Anda tidak dapat menonaktifkan akun Anda sendiri.');
            redirect('modules/users/index.php');
        }

        $stUser = $pdo->prepare('SELECT username, is_active FROM users WHERE id = ? LIMIT 1');
        $stUser->execute([$id]);
        $target = $stUser->fetch();
        if (!$target) {
            flash('danger', 'Akun tidak ditemukan.');
            redirect('modules/users/index.php');
        }

        $newState = (int) $target['is_active'] === 1 ? 0 : 1;
        $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?')->execute([$newState, $id]);
        $statusText = $newState === 1 ? 'diaktifkan' : 'dinonaktifkan';
        flash('success', "Akun @{$target['username']} berhasil {$statusText}.");
        redirect('modules/users/index.php');
    }
}

/* ---------- Filter & Query Daftar User ---------- */
$q          = trim((string) ($_GET['q'] ?? ''));
$filterRole = (string) ($_GET['role'] ?? '');
$filterStat = (string) ($_GET['status'] ?? '');

$where  = [];
$params = [];
if ($q !== '') {
    $where[]  = '(u.username LIKE ? OR u.email LIKE ? OR e.full_name LIKE ? OR e.nik LIKE ?)';
    $like     = "%{$q}%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}
if (in_array($filterRole, ['admin_dc', 'spv', 'admin_cabang', 'karyawan'], true)) {
    $where[]  = 'u.role = ?';
    $params[] = $filterRole;
}
if ($filterStat === 'aktif') {
    $where[] = 'u.is_active = 1';
} elseif ($filterStat === 'nonaktif') {
    $where[] = 'u.is_active = 0';
}

$sql = "SELECT u.*,
               e.nik AS emp_nik,
               e.full_name AS emp_name,
               e.employment_status AS emp_status,
               ub.name AS spv_branch_name,
               eb.name AS emp_branch_name
          FROM users u
     LEFT JOIN employees e  ON e.id = u.employee_id
     LEFT JOIN branches  ub ON ub.id = u.branch_id
     LEFT JOIN branches  eb ON eb.id = e.origin_branch_id";
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY FIELD(u.role, "admin_dc", "spv", "admin_cabang", "karyawan"), u.username ASC';

$st = $pdo->prepare($sql);
$st->execute($params);
$users = $st->fetchAll();

ensure_user_branches_schema();
$userBranchIdsMap = [];
$userBranchNamesMap = [];
$ubRows = $pdo->query(
    'SELECT ub.user_id, ub.branch_id, b.name AS branch_name
       FROM user_branches ub
       JOIN branches b ON b.id = ub.branch_id
   ORDER BY b.id ASC'
)->fetchAll();
foreach ($ubRows as $ub) {
    $uid = (int) $ub['user_id'];
    $userBranchIdsMap[$uid][] = (int) $ub['branch_id'];
    $userBranchNamesMap[$uid][] = $ub['branch_name'];
}

// Hitung karyawan aktif yang belum punya akun (untuk badge tombol Generate Otomatis)
$unlinkedCount = (int) $pdo->query(
    "SELECT COUNT(*)
       FROM employees e
  LEFT JOIN users u ON u.employee_id = e.id
      WHERE e.employment_status = 'aktif'
        AND u.id IS NULL"
)->fetchColumn();

// Data master untuk dropdown form
$employees = $pdo->query(
    "SELECT id, nik, full_name, email, employment_status
       FROM employees
   ORDER BY full_name ASC"
)->fetchAll();

$branches = $pdo->query(
    "SELECT id, code, name
       FROM branches
      WHERE is_active = 1
   ORDER BY name ASC"
)->fetchAll();

$roleBadge = [
    'admin_dc' => 'badge-soft-danger',
    'spv'      => 'badge-soft-warning',
    'admin_cabang' => 'badge-soft-info',
    'karyawan' => 'badge-soft-primary',
];

$pageTitle  = 'Manajemen User';
$activeMenu = 'users';
require __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0">Manajemen User</h2>
        <p class="text-muted small mb-0">Kelola akun login, hak akses (RBAC), dan reset password</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <form method="post" class="d-inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="generate_auto">
            <button type="submit"
                    class="btn btn-outline-primary btn-sm rounded-pill px-3"
                    <?= $unlinkedCount === 0 ? 'disabled' : '' ?>
                    data-confirm-title="Generate akun otomatis?"
                    data-confirm="Akan dibuat <?= $unlinkedCount ?> akun untuk karyawan aktif yang belum punya akun (username = NIK, password awal = tanggal lahir DDMMYYYY atau milirejeki123).">
                <i class="bi bi-magic me-1"></i>Generate Akun Otomatis
                <?php if ($unlinkedCount > 0): ?>
                    <span class="badge rounded-pill bg-primary ms-1"><?= $unlinkedCount ?></span>
                <?php endif; ?>
            </button>
        </form>
        <button type="button" class="btn btn-primary btn-sm rounded-pill px-3" id="btnAddUser">
            <i class="bi bi-person-plus me-1"></i>Tambah User
        </button>
    </div>
</div>

<!-- Filter -->
<div class="card-soft p-3 mb-3">
    <form method="get" class="row g-2 align-items-center">
        <div class="col-12 col-md-5">
            <div class="input-group input-group-sm">
                <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
                <input type="text" name="q" class="form-control" value="<?= e($q) ?>" placeholder="Cari username, email, nama, atau NIK...">
            </div>
        </div>
        <div class="col-6 col-md-3">
            <select name="role" class="form-select form-select-sm">
                <option value="">Semua Role</option>
                <option value="admin_dc" <?= $filterRole === 'admin_dc' ? 'selected' : '' ?>>Admin DC</option>
                <option value="spv" <?= $filterRole === 'spv' ? 'selected' : '' ?>>Supervisor (SPV)</option>
                <option value="admin_cabang" <?= $filterRole === 'admin_cabang' ? 'selected' : '' ?>>Admin Cabang</option>
                <option value="karyawan" <?= $filterRole === 'karyawan' ? 'selected' : '' ?>>Karyawan</option>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <select name="status" class="form-select form-select-sm">
                <option value="">Semua Status</option>
                <option value="aktif" <?= $filterStat === 'aktif' ? 'selected' : '' ?>>Aktif</option>
                <option value="nonaktif" <?= $filterStat === 'nonaktif' ? 'selected' : '' ?>>Nonaktif</option>
            </select>
        </div>
        <div class="col-12 col-md-2 d-flex gap-1">
            <button type="submit" class="btn btn-primary btn-sm flex-grow-1">Filter</button>
            <?php if ($q !== '' || $filterRole !== '' || $filterStat !== ''): ?>
                <a href="<?= e(url('modules/users/index.php')) ?>" class="btn btn-light btn-sm" title="Reset"><i class="bi bi-x-lg"></i></a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- Tabel Daftar User -->
<div class="card-soft">
    <?php if (!$users): ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="bi bi-person-lock"></i></div>
            <p class="mt-3 mb-0">Tidak ada akun yang cocok dengan filter.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Akun</th>
                        <th>Karyawan Terkait</th>
                        <th>Role</th>
                        <th>Cabang</th>
                        <th>Status</th>
                        <th>Login Terakhir</th>
                        <th class="text-end">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $row): ?>
                        <?php
                        $isSelf     = (int) $row['id'] === (int) $u['id'];
                        $isActive   = (int) $row['is_active'] === 1;
                        $rowUid     = (int) $row['id'];
                        $rowBranchIds = [];
                        $rowBranchNames = [];
                        if ($row['role'] === 'spv') {
                            $rowBranchIds = $userBranchIdsMap[$rowUid] ?? (!empty($row['branch_id']) ? [(int) $row['branch_id']] : []);
                            $rowBranchNames = $userBranchNamesMap[$rowUid] ?? (!empty($row['spv_branch_name']) ? [$row['spv_branch_name']] : []);
                        }
                        $branchDisp = $row['role'] === 'admin_cabang'
                            ? ($row['spv_branch_name'] ?: '—')
                            : ($row['emp_branch_name'] ?: '—');
                        ?>
                        <tr class="<?= $isActive ? '' : 'opacity-75' ?>">
                            <td>
                                <div class="fw-semibold">
                                    @<?= e($row['username']) ?>
                                    <?php if ($isSelf): ?>
                                        <span class="badge-soft badge-soft-secondary ms-1">Anda</span>
                                    <?php endif; ?>
                                </div>
                                <div class="small text-muted"><?= e($row['email'] ?: '—') ?></div>
                            </td>
                            <td>
                                <?php if (!empty($row['employee_id'])): ?>
                                    <div class="fw-medium"><?= e($row['emp_name']) ?></div>
                                    <div class="small text-muted">NIK: <?= e($row['emp_nik']) ?></div>
                                <?php else: ?>
                                    <span class="text-muted small">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge-soft <?= $roleBadge[$row['role']] ?? 'badge-soft-secondary' ?>">
                                    <?= e(role_label($row['role'])) ?>
                                </span>
                            </td>
                            <td class="small">
                                <?php if ($row['role'] === 'spv' && $rowBranchNames): ?>
                                    <div class="d-flex flex-wrap gap-1">
                                        <?php foreach ($rowBranchNames as $bn): ?>
                                            <span class="badge-soft badge-soft-info"><?= e($bn) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <?= e($branchDisp) ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= $isActive
                                    ? '<span class="badge-soft badge-soft-success">Aktif</span>'
                                    : '<span class="badge-soft badge-soft-secondary">Nonaktif</span>' ?>
                            </td>
                            <td class="small text-muted">
                                <?= !empty($row['last_login_at']) ? e(tgl_id($row['last_login_at'])) : 'Belum pernah' ?>
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-1">
                                    <button type="button"
                                            class="btn btn-light btn-action btn-edit-user"
                                            title="Edit User"
                                            data-id="<?= (int) $row['id'] ?>"
                                            data-employee-id="<?= (int) ($row['employee_id'] ?? 0) ?>"
                                            data-username="<?= e($row['username']) ?>"
                                            data-email="<?= e($row['email'] ?? '') ?>"
                                            data-role="<?= e($row['role']) ?>"
                                            data-branch-id="<?= (int) ($row['branch_id'] ?? 0) ?>"
                                            data-branch-ids="<?= e(implode(',', $rowBranchIds)) ?>"
                                            data-is-active="<?= $isActive ? 1 : 0 ?>">
                                        <i class="bi bi-pencil"></i>
                                    </button>
                                    <button type="button"
                                            class="btn btn-light btn-action text-warning btn-reset-pass"
                                            title="Reset Password"
                                            data-id="<?= (int) $row['id'] ?>"
                                            data-username="<?= e($row['username']) ?>">
                                        <i class="bi bi-key"></i>
                                    </button>
                                    <?php if (!$isSelf): ?>
                                        <form method="post" class="d-inline">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="toggle_active">
                                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                                            <button type="submit"
                                                    class="btn btn-light btn-action <?= $isActive ? 'text-danger' : 'text-success' ?>"
                                                    title="<?= $isActive ? 'Nonaktifkan User' : 'Aktifkan User' ?>"
                                                    data-confirm-title="<?= $isActive ? 'Nonaktifkan akun?' : 'Aktifkan akun?' ?>"
                                                    data-confirm="Akun @<?= e($row['username']) ?> akan <?= $isActive ? 'dinonaktifkan dan tidak bisa login.' : 'diaktifkan kembali.' ?>">
                                                <i class="bi <?= $isActive ? 'bi-person-slash' : 'bi-person-check' ?>"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<!-- Modal Tambah / Edit User -->
<div class="modal fade" id="userModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content border-0 rounded-4 needs-validation" novalidate data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" id="u_id" value="0">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" id="userModalTitle">Tambah User</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Karyawan Terkait <span class="text-muted small">(opsional)</span></label>
                    <select name="employee_id" id="u_employee_id" class="form-select">
                        <option value="0">— Tidak terhubung ke karyawan —</option>
                        <?php foreach ($employees as $emp): ?>
                            <option value="<?= (int) $emp['id'] ?>"
                                    data-nik="<?= e($emp['nik']) ?>"
                                    data-email="<?= e($emp['email'] ?? '') ?>">
                                <?= e($emp['full_name']) ?> (<?= e($emp['nik']) ?>)<?= $emp['employment_status'] !== 'aktif' ? ' [' . e($emp['employment_status']) . ']' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-12 col-sm-6">
                        <label class="form-label required">Username</label>
                        <input type="text" name="username" id="u_username" class="form-control" required maxlength="50" placeholder="Mis. 2024001">
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label">Email</label>
                        <input type="email" name="email" id="u_email" class="form-control" maxlength="120" placeholder="opsional@domain.com">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label" id="u_password_label">Password</label>
                    <input type="password" name="password" id="u_password" class="form-control" minlength="6" autocomplete="new-password" placeholder="Minimal 6 karakter">
                    <div class="form-text" id="u_password_hint">Wajib diisi saat membuat akun baru.</div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-12 col-sm-6">
                        <label class="form-label required">Role</label>
                        <select name="role" id="u_role" class="form-select" required>
                            <option value="karyawan">Karyawan</option>
                            <option value="spv">Supervisor (SPV)</option>
                            <option value="admin_cabang">Admin Cabang (admin_cabang)</option>
                            <option value="admin_dc">Admin DC</option>
                        </select>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label">Status</label>
                        <select name="is_active" id="u_is_active" class="form-select">
                            <option value="1">Aktif</option>
                            <option value="0">Nonaktif</option>
                        </select>
                    </div>
                </div>

                <div class="mb-1 d-none" id="u_branch_wrap">
                    <label class="form-label required">Cabang Ditugaskan (Admin Cabang)</label>
                    <select name="branch_id" id="u_branch_id" class="form-select">
                        <option value="0">— Pilih Cabang —</option>
                        <?php foreach ($branches as $br): ?>
                            <option value="<?= (int) $br['id'] ?>"><?= e($br['name']) ?> (<?= e($br['code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-1 d-none" id="u_branches_wrap">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label required mb-0">Outlet / Cabang yang Dipegang (SPV)</label>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" id="btnCheckAllBranches">Pilih semua</button>
                            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none text-muted" id="btnUncheckAllBranches">Kosongkan</button>
                        </div>
                    </div>
                    <div class="border rounded-3 p-2" style="max-height:190px;overflow-y:auto">
                        <div class="row g-1">
                            <?php foreach ($branches as $br): ?>
                                <div class="col-6">
                                    <div class="form-check">
                                        <input class="form-check-input u-branch-chk" type="checkbox" name="branch_ids[]" value="<?= (int) $br['id'] ?>" id="ub_<?= (int) $br['id'] ?>">
                                        <label class="form-check-label small" for="ub_<?= (int) $br['id'] ?>">
                                            <?= e($br['name']) ?> <span class="text-muted">(<?= e($br['code']) ?>)</span>
                                        </label>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="form-text">SPV dapat melihat/edit jadwal, absensi, dan perizinan karyawan di seluruh outlet yang dicentang.</div>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary rounded-pill px-4">Simpan</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Reset Password -->
<div class="modal fade" id="resetPassModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <form method="post" class="modal-content border-0 rounded-4" data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reset_password">
            <input type="hidden" name="id" id="rp_id" value="0">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold">Reset Password</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-2">Atur ulang password untuk akun <strong id="rp_username">@user</strong>.</p>
                <label class="form-label">Password Baru</label>
                <input type="text" name="new_password" id="rp_new_password" class="form-control" minlength="6" placeholder="milirejeki123">
                <div class="form-text">Kosongkan untuk reset ke default <code>milirejeki123</code>.</div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-warning rounded-pill px-4">Reset</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const userModalEl = document.getElementById('userModal');
    const userModal   = new bootstrap.Modal(userModalEl);
    const resetModal  = new bootstrap.Modal(document.getElementById('resetPassModal'));

    const fId       = document.getElementById('u_id');
    const fEmp      = document.getElementById('u_employee_id');
    const fUname    = document.getElementById('u_username');
    const fEmail    = document.getElementById('u_email');
    const fPass     = document.getElementById('u_password');
    const fPassLbl  = document.getElementById('u_password_label');
    const fPassHint = document.getElementById('u_password_hint');
    const fRole     = document.getElementById('u_role');
    const fActive   = document.getElementById('u_is_active');
    const fBranch   = document.getElementById('u_branch_id');
    const fBranchW  = document.getElementById('u_branch_wrap');
    const fBranchesW = document.getElementById('u_branches_wrap');
    const branchChks = document.querySelectorAll('.u-branch-chk');
    const mTitle    = document.getElementById('userModalTitle');

    function syncBranchField() {
        const isAdminCabang = fRole.value === 'admin_cabang';
        const isSpv = fRole.value === 'spv';
        fBranchW.classList.toggle('d-none', !isAdminCabang);
        fBranch.required = isAdminCabang;
        if (!isAdminCabang) {
            fBranch.value = '0';
        }
        fBranchesW.classList.toggle('d-none', !isSpv);
        if (!isSpv) {
            branchChks.forEach(function (c) { c.checked = false; });
        }
    }

    document.getElementById('btnCheckAllBranches').addEventListener('click', function () {
        branchChks.forEach(function (c) { c.checked = true; });
    });
    document.getElementById('btnUncheckAllBranches').addEventListener('click', function () {
        branchChks.forEach(function (c) { c.checked = false; });
    });

    fRole.addEventListener('change', syncBranchField);

    // Auto-isi username & email saat memilih karyawan di mode Tambah
    fEmp.addEventListener('change', function () {
        if (fId.value !== '0') return;
        const opt = fEmp.options[fEmp.selectedIndex];
        if (!opt || fEmp.value === '0') return;
        const nik   = opt.getAttribute('data-nik') || '';
        const email = opt.getAttribute('data-email') || '';
        if (fUname.value.trim() === '' && nik !== '') fUname.value = nik;
        if (fEmail.value.trim() === '' && email !== '') fEmail.value = email;
    });

    document.getElementById('btnAddUser').addEventListener('click', function () {
        mTitle.textContent = 'Tambah User';
        fId.value     = '0';
        fEmp.value    = '0';
        fUname.value  = '';
        fEmail.value  = '';
        fPass.value   = '';
        fPass.required = true;
        fPassLbl.classList.add('required');
        fPassHint.textContent = 'Wajib diisi minimal 6 karakter saat membuat akun baru.';
        fRole.value   = 'karyawan';
        fActive.value = '1';
        fBranch.value = '0';
        branchChks.forEach(function (c) { c.checked = false; });
        syncBranchField();
        userModal.show();
    });

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.btn-edit-user');
        if (btn) {
            mTitle.textContent = 'Edit User';
            fId.value     = btn.dataset.id;
            fEmp.value    = btn.dataset.employeeId || '0';
            fUname.value  = btn.dataset.username || '';
            fEmail.value  = btn.dataset.email || '';
            fPass.value   = '';
            fPass.required = false;
            fPassLbl.classList.remove('required');
            fPassHint.textContent = 'Kosongkan jika tidak ingin mengganti password.';
            fRole.value   = btn.dataset.role || 'karyawan';
            fActive.value = btn.dataset.isActive || '1';
            fBranch.value = btn.dataset.branchId || '0';
            var ids = (btn.dataset.branchIds || '').split(',').filter(Boolean);
            branchChks.forEach(function (c) {
                c.checked = ids.indexOf(c.value) !== -1;
            });
            syncBranchField();
            userModal.show();
            return;
        }
        var rpBtn = e.target.closest('.btn-reset-pass');
        if (rpBtn) {
            document.getElementById('rp_id').value = rpBtn.dataset.id;
            document.getElementById('rp_username').textContent = '@' + (rpBtn.dataset.username || '');
            document.getElementById('rp_new_password').value = '';
            resetModal.show();
        }
    });
});
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
