<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/AttendanceImportHelper.php';

require_role('admin_dc', 'spv');

$pdo = db();
$pageTitle = 'Import Mesin Absen';
$activeMenu = 'attendances';

$preview = null;
$empMap  = [];
$allEmployees = $pdo->query(
    'SELECT e.id, e.full_name AS name, b.name AS branch_name
     FROM employees e
     LEFT JOIN branches b ON b.id = e.origin_branch_id
     WHERE e.employment_status <> "resign"
     ORDER BY e.full_name ASC'
)->fetchAll();

if (is_post()) {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? 'preview');

    if ($action === 'preview') {
        if (empty($_FILES['att_file']['tmp_name']) || $_FILES['att_file']['error'] !== UPLOAD_ERR_OK) {
            flash('danger', 'Pilih file absensi terlebih dahulu (.xls, .xlsx, .csv, atau .zip).');
            redirect('modules/attendances/import.php');
        }
        try {
            $parsed = AttendanceImportHelper::parseUpload(
                $_FILES['att_file']['tmp_name'],
                (string) $_FILES['att_file']['name']
            );
            if (empty($parsed['records'])) {
                flash('warning', 'Tidak ada data scan absensi yang terbaca dari file tersebut.');
                redirect('modules/attendances/import.php');
            }
            $empMap = AttendanceImportHelper::matchEmployees($parsed['records'], $pdo);
            $_SESSION['att_import_records'] = $parsed['records'];
            $preview = $parsed;
        } catch (Throwable $e) {
            flash('danger', 'Gagal membaca file: ' . $e->getMessage());
            redirect('modules/attendances/import.php');
        }
    } elseif ($action === 'commit') {
        $records = $_SESSION['att_import_records'] ?? [];
        if (empty($records)) {
            flash('danger', 'Sesi preview tidak ditemukan. Silakan upload ulang file.');
            redirect('modules/attendances/import.php');
        }
        $postedMap = $_POST['emp_map'] ?? [];
        $saved = AttendanceImportHelper::saveRecords($records, is_array($postedMap) ? $postedMap : [], $pdo);
        unset($_SESSION['att_import_records']);
        flash('success', "Berhasil mengimpor {$saved} data absensi ke database.");
        redirect('modules/attendances/index.php');
    }
}

require __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex align-items-center justify-content-between mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0">Import Data Mesin Absensi</h2>
        <p class="text-muted small mb-0">Mendukung file <code>.xls</code> (BIFF8 &amp; XML), <code>.xlsx</code>, <code>.csv</code>, atau <code>.zip</code> berisi banyak file cabang sekaligus.</p>
    </div>
    <a href="<?= e(url('modules/attendances/index.php')) ?>" class="btn btn-light btn-sm rounded-pill px-3">
        <i class="bi bi-arrow-left me-1"></i>Kembali
    </a>
</div>

<?php if ($preview === null): ?>
<div class="card-soft p-4" style="max-width: 640px;">
    <form method="post" enctype="multipart/form-data" data-once>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="preview">
        <div class="mb-3">
            <label class="form-label fw-semibold" for="att_file">Pilih File Mesin Absensi / ZIP Cabang</label>
            <input type="file" class="form-control" id="att_file" name="att_file" accept=".xls,.xlsx,.csv,.zip" required>
            <div class="form-text">
                Format yang dikenali otomatis: Laporan Clock / Punch mesin absen (ZKTeco / Fingerspot) per cabang maupun arsip <code>.zip</code> gabungan semua cabang.
            </div>
        </div>
        <button type="submit" class="btn btn-primary rounded-pill px-4">
            <i class="bi bi-search me-1"></i>Baca &amp; Preview Data
        </button>
    </form>
</div>
<?php else: ?>
<div class="row g-3 mb-3">
    <div class="col-md-4">
        <div class="stat-card">
            <div class="stat-icon bg-blue"><i class="bi bi-file-earmark-spreadsheet"></i></div>
            <div>
                <div class="stat-value"><?= count($preview['files']) ?></div>
                <div class="stat-label">File Diproses</div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="stat-card">
            <div class="stat-icon bg-green"><i class="bi bi-calendar-check"></i></div>
            <div>
                <div class="stat-value"><?= count($preview['records']) ?></div>
                <div class="stat-label">Total Scan Harian</div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="stat-card">
            <div class="stat-icon bg-purple"><i class="bi bi-people"></i></div>
            <div>
                <div class="stat-value"><?= count($empMap) ?></div>
                <div class="stat-label">Karyawan Terdeteksi</div>
            </div>
        </div>
    </div>
</div>

<form method="post" data-once>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="commit">

    <div class="card-soft mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span><i class="bi bi-person-check me-1 text-primary"></i> Pencocokan Karyawan</span>
            <button type="submit" class="btn btn-primary btn-sm rounded-pill px-4">
                <i class="bi bi-check2-circle me-1"></i>Simpan <?= count($preview['records']) ?> Data Absensi
            </button>
        </div>
        <div class="table-responsive">
            <table class="table table-modern align-middle mb-0">
                <thead>
                    <tr>
                        <th>Nama di Mesin</th>
                        <th>Dept / Cabang</th>
                        <th>Status</th>
                        <th style="min-width:260px">Karyawan di HRIS</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($empMap as $key => $m): ?>
                    <tr>
                        <td class="fw-semibold"><?= e($m['raw_name']) ?></td>
                        <td><span class="badge-soft badge-soft-light"><?= e($m['dept'] ?: '-') ?></span></td>
                        <td>
                            <?php if ($m['match_type'] === 'exact'): ?>
                                <span class="badge-soft badge-soft-success">Cocok Otomatis</span>
                            <?php elseif ($m['match_type'] === 'fuzzy'): ?>
                                <span class="badge-soft badge-soft-warning">Mirip (Cek)</span>
                            <?php else: ?>
                                <span class="badge-soft badge-soft-danger">Belum Cocok</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <select name="emp_map[<?= e($key) ?>]" class="form-select form-select-sm">
                                <option value="0">-- Lewati / Jangan Simpan --</option>
                                <?php foreach ($allEmployees as $emp): ?>
                                    <option value="<?= (int) $emp['id'] ?>" <?= ((int) $emp['id'] === (int) $m['employee_id']) ? 'selected' : '' ?>>
                                        <?= e($emp['name']) ?><?= $emp['branch_name'] ? ' (' . e($emp['branch_name']) . ')' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card-soft">
        <div class="card-header"><i class="bi bi-list-ul me-1 text-primary"></i> Ringkasan File (<?= count($preview['files']) ?>)</div>
        <div class="table-responsive">
            <table class="table table-modern table-sm mb-0">
                <thead><tr><th>Nama File</th><th>Jumlah Scan</th><th>Keterangan</th></tr></thead>
                <tbody>
                    <?php foreach ($preview['files'] as $f): ?>
                    <tr>
                        <td class="font-monospace small"><?= e($f['name']) ?></td>
                        <td><?= (int) $f['records'] ?></td>
                        <td><?= $f['error'] ? '<span class="text-danger small">' . e($f['error']) . '</span>' : '<span class="text-success small">OK</span>' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</form>
<?php endif; ?>

<?php require __DIR__ . '/../../includes/footer.php'; ?>
