<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc', 'spv');

$u       = current_user();
$isAdmin = $u['role'] === 'admin_dc';
$pageTitle  = $isAdmin ? 'Master Karyawan' : 'Karyawan Cabang';
$activeMenu = 'employees';

$q      = (string) input('q');
$branch = (int) input('branch', 0);
$status = (string) input('status');
$tenure = (string) input('tenure');
$page   = max(1, (int) input('page', 1));
$perPage = 20;

// SPV dikunci ke cabang yang dinaungi
if (!$isAdmin) {
    $branch = (int) ($u['branch_id'] ?? -1);
    if ($branch <= 0) {
        abort(403, 'Akun Supervisor Anda belum terhubung ke cabang. Hubungi Admin DC.');
    }
}

$tenureOptions = [
    'lt1'  => '< 1 Tahun',
    'gte1' => '≥ 1 Tahun',
    'gte2' => '≥ 2 Tahun',
    'gte3' => '≥ 3 Tahun',
];

function format_tenure(?string $joinDate, ?string $endDate = null): string
{
    if (!$joinDate || !valid_date($joinDate)) {
        return '-';
    }
    $start = new DateTimeImmutable($joinDate);
    $end   = ($endDate && valid_date($endDate)) ? new DateTimeImmutable($endDate) : new DateTimeImmutable('today');
    if ($start > $end) {
        return 'Baru';
    }
    $diff = $start->diff($end);
    if ($diff->y > 0 && $diff->m > 0) {
        return $diff->y . ' th ' . $diff->m . ' bln';
    }
    if ($diff->y > 0) {
        return $diff->y . ' th';
    }
    if ($diff->m > 0) {
        return $diff->m . ' bln';
    }
    return $diff->d . ' hr';
}

$where  = [];
$params = [];
if ($q !== '') {
    $where[] = '(e.full_name LIKE :q1 OR e.nik LIKE :q2 OR e.pin_mesin LIKE :q3 OR e.phone LIKE :q4 OR e.email LIKE :q5 OR e.position LIKE :q6)';
    foreach (['q1', 'q2', 'q3', 'q4', 'q5', 'q6'] as $k) {
        $params[':' . $k] = '%' . $q . '%';
    }
}
if ($branch > 0) {
    $where[] = 'e.origin_branch_id = :branch';
    $params[':branch'] = $branch;
}
$validStatus = ['aktif', 'magang', 'resign'];
if (in_array($status, $validStatus, true)) {
    $where[] = 'e.employment_status = :status';
    $params[':status'] = $status;
}
if ($tenure === 'lt1') {
    $where[] = 'e.join_date IS NOT NULL AND TIMESTAMPDIFF(MONTH, e.join_date, CURDATE()) < 12';
} elseif ($tenure === 'gte1') {
    $where[] = 'e.join_date IS NOT NULL AND TIMESTAMPDIFF(MONTH, e.join_date, CURDATE()) >= 12';
} elseif ($tenure === 'gte2') {
    $where[] = 'e.join_date IS NOT NULL AND TIMESTAMPDIFF(MONTH, e.join_date, CURDATE()) >= 24';
} elseif ($tenure === 'gte3') {
    $where[] = 'e.join_date IS NOT NULL AND TIMESTAMPDIFF(MONTH, e.join_date, CURDATE()) >= 36';
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$orderBy = $tenure !== ''
    ? "FIELD(e.employment_status, 'aktif', 'magang', 'resign'), e.join_date ASC, e.full_name"
    : "FIELD(e.employment_status, 'aktif', 'magang', 'resign'), e.full_name";

$cnt = db()->prepare("SELECT COUNT(*) FROM employees e $whereSql");
$cnt->execute($params);
$pg = paginate((int) $cnt->fetchColumn(), $perPage, $page);

$stmt = db()->prepare(
    "SELECT e.*, b.name AS branch_name, b.code AS branch_code,
            DATEDIFF(e.contract_end_date, CURDATE()) AS days_left,
            TIMESTAMPDIFF(MONTH, e.join_date, CURDATE()) AS tenure_months,
            (SELECT w.level FROM warnings w WHERE w.employee_id = e.id AND w.end_date >= CURDATE() ORDER BY w.level DESC LIMIT 1) AS active_sp
       FROM employees e
  LEFT JOIN branches b ON b.id = e.origin_branch_id
       $whereSql
   ORDER BY $orderBy
      LIMIT {$perPage} OFFSET {$pg['offset']}"
);
$stmt->execute($params);
$rows = $stmt->fetchAll();

// Ringkasan per status (mengikuti filter cabang, pencarian & masa kerja)
$sumWhere = array_filter($where, static fn($w) => !str_contains($w, ':status'));
$sumParams = $params;
unset($sumParams[':status']);
$sumSql = 'SELECT e.employment_status, COUNT(*) c FROM employees e ' . ($sumWhere ? 'WHERE ' . implode(' AND ', $sumWhere) : '') . ' GROUP BY e.employment_status';
$sst = db()->prepare($sumSql);
$sst->execute($sumParams);
$summary = array_fill_keys($validStatus, 0);
foreach ($sst->fetchAll() as $s) {
    $summary[$s['employment_status']] = (int) $s['c'];
}

$branches = db()->query('SELECT id, code, name FROM branches ORDER BY is_active DESC, id')->fetchAll();
$branchName = '';
foreach ($branches as $b) {
    if ((int) $b['id'] === $branch) {
        $branchName = $b['name'];
    }
}

require __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0"><?= $isAdmin ? 'Daftar Karyawan' : 'Karyawan ' . e($branchName) ?></h2>
        <p class="text-muted small mb-0">
            <?= number_format($pg['total'], 0, ',', '.') ?> karyawan ditemukan
            <?php if (isset($tenureOptions[$tenure])): ?>
                &middot; Masa kerja <strong><?= e($tenureOptions[$tenure]) ?></strong>
            <?php endif; ?>
        </p>
    </div>
    <?php if ($isAdmin): ?>
        <a href="<?= e(url('modules/employees/form.php')) ?>" class="btn btn-primary rounded-pill px-3"><i class="bi bi-person-plus me-1"></i>Tambah Karyawan</a>
    <?php endif; ?>
</div>

<div class="d-flex flex-wrap gap-2 mb-3">
    <?php
    $chips = ['' => ['Semua', array_sum($summary)], 'aktif' => ['Aktif', $summary['aktif']], 'magang' => ['Magang', $summary['magang']], 'resign' => ['Resign', $summary['resign']]];
    foreach ($chips as $key => [$label, $count]):
        $active = $status === $key; ?>
        <a href="<?= e(query_with(['status' => $key, 'page' => null])) ?>"
           class="btn btn-sm rounded-pill px-3 <?= $active ? 'btn-primary' : 'btn-light' ?>">
            <?= e($label) ?> <span class="opacity-75 ms-1"><?= $count ?></span>
        </a>
    <?php endforeach; ?>
</div>

<div class="card-soft">
    <form class="filter-bar" method="get">
        <div class="search-input">
            <i class="bi bi-search"></i>
            <input type="search" name="q" class="form-control" placeholder="Cari nama, NIK, PIN, jabatan, telepon..." value="<?= e($q) ?>">
        </div>
        <?php if ($isAdmin): ?>
            <select name="branch" class="form-select w-auto rounded-pill" data-autosubmit aria-label="Cabang asal">
                <option value="">Semua cabang asal</option>
                <?php foreach ($branches as $b): ?>
                    <option value="<?= (int) $b['id'] ?>" <?= $branch === (int) $b['id'] ? 'selected' : '' ?>><?= e($b['name']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <select name="status" class="form-select w-auto rounded-pill" data-autosubmit aria-label="Status">
            <option value="">Semua status</option>
            <?php foreach ($validStatus as $s): ?>
                <option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="tenure" class="form-select w-auto rounded-pill" data-autosubmit aria-label="Masa kerja">
            <option value="">Semua masa kerja</option>
            <?php foreach ($tenureOptions as $tk => $tl): ?>
                <option value="<?= $tk ?>" <?= $tenure === $tk ? 'selected' : '' ?>><?= e($tl) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn-soft rounded-pill px-3" type="submit">Cari</button>
        <?php if ($q !== '' || $status !== '' || $tenure !== '' || ($isAdmin && $branch > 0)): ?>
            <a href="<?= e(url('modules/employees/index.php')) ?>" class="btn btn-light rounded-pill px-3">Reset</a>
        <?php endif; ?>
    </form>

    <?php if (!$rows): ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="bi bi-people"></i></div>
            <p class="mt-3 mb-0">Tidak ada karyawan yang cocok dengan filter.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-modern">
                <thead>
                <tr>
                    <th>Karyawan</th>
                    <th class="d-none d-md-table-cell">Cabang Asal</th>
                    <th class="d-none d-lg-table-cell">Kontak</th>
                    <th class="d-none d-md-table-cell">Tgl Bergabung</th>
                    <th class="d-none d-md-table-cell">Masa Kerja</th>
                    <th>Status</th>
                    <th class="d-none d-lg-table-cell">Kontrak</th>
                    <?php if ($isAdmin): ?><th class="text-end">Aksi</th><?php endif; ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r):
                    $tenureText  = format_tenure($r['join_date'] ?? null, ($r['employment_status'] === 'resign' ? ($r['resign_date'] ?? null) : null));
                    $isOneYearUp = isset($r['tenure_months']) && (int) $r['tenure_months'] >= 12;
                    ?>
                    <tr>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <span class="avatar avatar-sm"><?= e(initials($r['full_name'])) ?></span>
                                <div class="min-w-0">
                                    <div class="fw-semibold text-truncate">
                                        <?= e($r['full_name']) ?>
                                        <?php if ($r['active_sp']): ?><span class="badge-soft badge-soft-danger ms-1"><?= e($r['active_sp']) ?></span><?php endif; ?>
                                    </div>
                                    <div class="small text-muted">
                                        <?= e($r['nik']) ?><?= $r['position'] ? ' &middot; ' . e($r['position']) : '' ?>
                                        <span class="d-md-none"> &middot; <?= e($r['branch_name'] ?? '-') ?></span>
                                    </div>
                                    <?php if ($r['join_date']): ?>
                                        <div class="d-md-none small text-muted mt-1">
                                            Masuk: <?= e(tgl_id($r['join_date'], true)) ?>
                                            <span class="badge-soft <?= $isOneYearUp ? 'badge-soft-success' : 'badge-soft-secondary' ?> ms-1"><?= e($tenureText) ?></span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td class="d-none d-md-table-cell"><?= e($r['branch_name'] ?? '-') ?></td>
                        <td class="d-none d-lg-table-cell small">
                            <?php if ($r['phone']): ?><div><i class="bi bi-telephone text-muted me-1"></i><?= e($r['phone']) ?></div><?php endif; ?>
                            <?php if ($r['email']): ?><div class="text-muted text-truncate" style="max-width:220px"><i class="bi bi-envelope me-1"></i><?= e($r['email']) ?></div><?php endif; ?>
                            <?php if (!$r['phone'] && !$r['email']): ?><span class="text-muted">-</span><?php endif; ?>
                        </td>
                        <td class="d-none d-md-table-cell small text-nowrap" data-sort="<?= e($r['join_date'] ?? '') ?>">
                            <?= $r['join_date'] ? e(tgl_id($r['join_date'], true)) : '<span class="text-muted">-</span>' ?>
                        </td>
                        <td class="d-none d-md-table-cell small text-nowrap" data-sort="<?= $r['join_date'] ? e((string) ($r['tenure_months'] ?? 0)) : '' ?>">
                            <?php if ($r['join_date']): ?>
                                <span class="badge-soft <?= $isOneYearUp ? 'badge-soft-success' : 'badge-soft-secondary' ?>"><?= e($tenureText) ?></span>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td><?= status_badge($r['employment_status']) ?></td>
                        <td class="d-none d-lg-table-cell small">
                            <?php if ($r['contract_end_date']):
                                $d = (int) $r['days_left'];
                                $cls = $d < 0 ? 'secondary' : ($d <= 30 ? 'danger' : 'light'); ?>
                                <span class="badge-soft badge-soft-<?= $cls ?>" title="<?= $d < 0 ? 'Sudah berakhir' : $d . ' hari lagi' ?>"><?= e(tgl_id($r['contract_end_date'], true)) ?></span>
                            <?php else: ?><span class="text-muted">Tetap</span><?php endif; ?>
                        </td>
                        <?php if ($isAdmin): ?>
                            <td class="text-end text-nowrap">
                                <a href="<?= e(url('modules/employees/form.php?id=' . $r['id'])) ?>" class="btn btn-light btn-action" title="Ubah"><i class="bi bi-pencil"></i></a>
                                <form method="post" action="<?= e(url('modules/employees/delete.php')) ?>" class="d-inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                    <button type="submit" class="btn btn-light btn-action text-danger" title="Hapus"
                                            data-confirm-title="Hapus karyawan?"
                                            data-confirm="Data <?= e($r['full_name']) ?> beserta jadwal, absensi, dan slip gajinya akan dihapus permanen. Untuk karyawan keluar, sebaiknya ubah status menjadi Resign.">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="d-flex justify-content-between align-items-center p-3 border-top">
            <small class="text-muted">Halaman <?= $pg['page'] ?> dari <?= $pg['pages'] ?></small>
            <?= render_pagination($pg) ?>
        </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
