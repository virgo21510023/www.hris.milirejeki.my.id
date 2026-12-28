<?php
/**
 * Modul Surat Peringatan (SP-1, SP-2, SP-3).
 * - Admin DC: Tambah & hapus SP.
 * - SPV: Melihat daftar SP karyawan di cabangnya.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc', 'spv');

$pdo     = db();
$u       = current_user();
$isAdmin = $u['role'] === 'admin_dc';

if (is_post()) {
    require_role('admin_dc');
    verify_csrf();
    $action = (string) input('action');

    if ($action === 'create') {
        $empId = (int) input('employee_id', 0);
        $level = (string) input('level');
        $start = (string) input('start_date');
        $end   = (string) input('end_date');
        $desc  = (string) input('description');

        if ($empId <= 0 || !in_array($level, ['SP-1', 'SP-2', 'SP-3'], true) || !valid_date($start) || !valid_date($end) || $end < $start) {
            flash('danger', 'Data Surat Peringatan tidak valid.');
        } else {
            $pdo->prepare('INSERT INTO warnings (employee_id, level, start_date, end_date, description) VALUES (?, ?, ?, ?, ?)')
                ->execute([$empId, $level, $start, $end, $desc !== '' ? $desc : null]);
            write_log('audit', "CREATE warning emp={$empId} level={$level} by={$u['username']}");
            flash('success', "Surat Peringatan {$level} berhasil dicatat.");
        }
        redirect('modules/warnings/index.php');
    }

    if ($action === 'delete') {
        $id = (int) input('id', 0);
        $pdo->prepare('DELETE FROM warnings WHERE id = ?')->execute([$id]);
        flash('success', 'Data Surat Peringatan dihapus.');
        redirect('modules/warnings/index.php');
    }
}

$where = $isAdmin ? '' : 'WHERE e.origin_branch_id = ' . (int) ($u['branch_id'] ?? -1);
$rows = $pdo->query(
    "SELECT w.*, e.nik, e.full_name, b.name AS branch_name
       FROM warnings w
       JOIN employees e ON e.id = w.employee_id
  LEFT JOIN branches b ON b.id = e.origin_branch_id
       {$where}
   ORDER BY w.end_date DESC, w.id DESC"
)->fetchAll();

$employees = $isAdmin ? $pdo->query("SELECT id, nik, full_name FROM employees WHERE employment_status <> 'resign' ORDER BY full_name")->fetchAll() : [];

$pageTitle  = 'Surat Peringatan (SP)';
$activeMenu = 'warnings';
require __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0">Surat Peringatan (SP)</h2>
        <p class="text-muted small mb-0"><?= count($rows) ?> catatan SP</p>
    </div>
    <?php if ($isAdmin): ?>
        <button type="button" class="btn btn-primary btn-sm rounded-pill px-3" data-bs-toggle="modal" data-bs-target="#spModal">
            <i class="bi bi-plus-lg me-1"></i>Catat SP
        </button>
    <?php endif; ?>
</div>

<div class="card-soft">
    <?php if (!$rows): ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="bi bi-shield-check"></i></div>
            <p class="mt-3 mb-0">Belum ada catatan Surat Peringatan.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-modern">
                <thead>
                <tr>
                    <th>Karyawan</th>
                    <th>Tingkat</th>
                    <th>Masa Berlaku</th>
                    <th>Keterangan</th>
                    <?php if ($isAdmin): ?><th class="text-end">Aksi</th><?php endif; ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r):
                    $active = $r['end_date'] >= date('Y-m-d');
                    ?>
                    <tr>
                        <td>
                            <div class="fw-semibold"><?= e($r['full_name']) ?></div>
                            <div class="small text-muted"><?= e($r['nik']) ?> &middot; <?= e($r['branch_name'] ?? '-') ?></div>
                        </td>
                        <td>
                            <span class="badge-soft badge-soft-<?= $r['level'] === 'SP-3' ? 'danger' : ($r['level'] === 'SP-2' ? 'warning' : 'info') ?>"><?= e($r['level']) ?></span>
                            <?= $active ? '<span class="badge-soft badge-soft-danger ms-1">Aktif</span>' : '<span class="badge-soft badge-soft-secondary ms-1">Berakhir</span>' ?>
                        </td>
                        <td class="small text-nowrap"><?= e(tgl_id($r['start_date'], true)) ?> – <?= e(tgl_id($r['end_date'], true)) ?></td>
                        <td class="small"><?= nl2br(e($r['description'] ?: '-')) ?></td>
                        <?php if ($isAdmin): ?>
                            <td class="text-end">
                                <form method="post" class="d-inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                    <button type="submit" class="btn btn-light btn-action text-danger" data-confirm-title="Hapus SP?" data-confirm="Catatan SP untuk <?= e($r['full_name']) ?> akan dihapus."><i class="bi bi-trash"></i></button>
                                </form>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php if ($isAdmin): ?>
<div class="modal fade" id="spModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content border-0 rounded-4 needs-validation" novalidate data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold">Catat Surat Peringatan</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label required">Karyawan</label>
                    <select name="employee_id" class="form-select" required>
                        <option value="">— Pilih karyawan —</option>
                        <?php foreach ($employees as $e): ?>
                            <option value="<?= (int) $e['id'] ?>"><?= e($e['full_name']) ?> (<?= e($e['nik']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-4">
                        <label class="form-label required">Tingkat</label>
                        <select name="level" class="form-select" required>
                            <option value="SP-1">SP-1</option>
                            <option value="SP-2">SP-2</option>
                            <option value="SP-3">SP-3</option>
                        </select>
                    </div>
                    <div class="col-4">
                        <label class="form-label required">Mulai</label>
                        <input type="date" name="start_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="col-4">
                        <label class="form-label required">Berakhir</label>
                        <input type="date" name="end_date" class="form-control" value="<?= date('Y-m-d', strtotime('+6 months')) ?>" required>
                    </div>
                </div>
                <div>
                    <label class="form-label required">Keterangan / Pelanggaran</label>
                    <textarea name="description" class="form-control" rows="3" required placeholder="Alasan pemberian SP..."></textarea>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary rounded-pill px-4">Simpan</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
