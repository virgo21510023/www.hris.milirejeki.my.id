<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc');

$pageTitle  = 'Master Cabang';
$activeMenu = 'branches';

$q      = (string) input('q');
$status = (string) input('status');
$page   = max(1, (int) input('page', 1));
$perPage = 20;

$where  = [];
$params = [];
if ($q !== '') {
    $where[] = '(b.code LIKE :q1 OR b.name LIKE :q2 OR b.address LIKE :q3)';
    $params[':q1'] = $params[':q2'] = $params[':q3'] = '%' . $q . '%';
}
if ($status === '1' || $status === '0') {
    $where[] = 'b.is_active = :st';
    $params[':st'] = (int) $status;
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$cnt = db()->prepare("SELECT COUNT(*) FROM branches b $whereSql");
$cnt->execute($params);
$pg = paginate((int) $cnt->fetchColumn(), $perPage, $page);

$sql = "SELECT b.*,
               (SELECT COUNT(*) FROM employees e WHERE e.origin_branch_id = b.id AND e.employment_status <> 'resign') AS emp_count
          FROM branches b $whereSql
      ORDER BY b.is_active DESC, b.id ASC
         LIMIT {$perPage} OFFSET {$pg['offset']}";
$stmt = db()->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

require __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0">Daftar Cabang</h2>
        <p class="text-muted small mb-0"><?= number_format($pg['total'], 0, ',', '.') ?> cabang terdaftar</p>
    </div>
    <a href="<?= e(url('modules/branches/form.php')) ?>" class="btn btn-primary rounded-pill px-3"><i class="bi bi-plus-lg me-1"></i>Tambah Cabang</a>
</div>

<div class="card-soft">
    <form class="filter-bar" method="get">
        <div class="search-input">
            <i class="bi bi-search"></i>
            <input type="search" name="q" class="form-control" placeholder="Cari kode, nama, atau alamat..." value="<?= e($q) ?>">
        </div>
        <select name="status" class="form-select w-auto rounded-pill" data-autosubmit>
            <option value="">Semua status</option>
            <option value="1" <?= $status === '1' ? 'selected' : '' ?>>Aktif</option>
            <option value="0" <?= $status === '0' ? 'selected' : '' ?>>Nonaktif</option>
        </select>
        <button class="btn btn-soft rounded-pill px-3" type="submit">Cari</button>
        <?php if ($q !== '' || $status !== ''): ?>
            <a href="<?= e(url('modules/branches/index.php')) ?>" class="btn btn-light rounded-pill px-3">Reset</a>
        <?php endif; ?>
    </form>

    <?php if (!$rows): ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="bi bi-shop"></i></div>
            <p class="mt-3 mb-0">Tidak ada cabang yang cocok.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-modern">
                <thead>
                <tr>
                    <th>Kode</th>
                    <th>Nama Cabang</th>
                    <th class="d-none d-md-table-cell">Alamat</th>
                    <th class="text-center">Karyawan</th>
                    <th>Status</th>
                    <th class="text-end">Aksi</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><span class="badge-soft badge-soft-light font-monospace"><?= e($r['code']) ?></span></td>
                        <td class="fw-semibold"><?= e($r['name']) ?></td>
                        <td class="d-none d-md-table-cell text-muted small text-truncate" style="max-width:280px"><?= e($r['address'] ?: '-') ?></td>
                        <td class="text-center">
                            <a href="<?= e(url('modules/employees/index.php?branch=' . $r['id'])) ?>" class="badge-soft badge-soft-info"><?= (int) $r['emp_count'] ?></a>
                        </td>
                        <td><?= (int) $r['is_active'] === 1 ? '<span class="badge-soft badge-soft-success">Aktif</span>' : '<span class="badge-soft badge-soft-secondary">Nonaktif</span>' ?></td>
                        <td class="text-end text-nowrap">
                            <a href="<?= e(url('modules/branches/form.php?id=' . $r['id'])) ?>" class="btn btn-light btn-action" title="Ubah"><i class="bi bi-pencil"></i></a>
                            <form method="post" action="<?= e(url('modules/branches/delete.php')) ?>" class="d-inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                <button type="submit" class="btn btn-light btn-action text-danger" title="Hapus"
                                        data-confirm-title="Hapus cabang?"
                                        data-confirm="Cabang &quot;<?= e($r['name']) ?>&quot; akan dihapus permanen.">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                        </td>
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
