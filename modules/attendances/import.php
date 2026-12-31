<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/AttendanceImportHelper.php';

require_role('admin_dc', 'spv', 'admin_cabang');

$pdo = db();
$u   = current_user();
$isAdmin = $u['role'] === 'admin_dc';
$allowedBranchIds = user_branch_ids($u);
if (!$isAdmin && empty($allowedBranchIds)) {
    abort(403, 'Akun Anda belum terhubung ke cabang. Hubungi Admin DC.');
}
$pageTitle = 'Import Mesin Absen';
$activeMenu = 'attendances';

$preview = null;
$empMap  = [];
if ($isAdmin) {
    $allEmployees = $pdo->query(
        'SELECT e.id, e.full_name AS name, b.name AS branch_name
         FROM employees e
         LEFT JOIN branches b ON b.id = e.origin_branch_id
         WHERE e.employment_status <> "resign"
         ORDER BY e.full_name ASC'
    )->fetchAll();
} else {
    $in = implode(',', array_map('intval', $allowedBranchIds));
    $allEmployees = $pdo->query(
        "SELECT e.id, e.full_name AS name, b.name AS branch_name
         FROM employees e
         LEFT JOIN branches b ON b.id = e.origin_branch_id
         WHERE e.employment_status <> \"resign\"
           AND e.origin_branch_id IN ({$in})
         ORDER BY e.full_name ASC"
    )->fetchAll();
}

if (is_post()) {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? 'preview');

    if ($action === 'preview') {
        $uploaded = [];
        if (!empty($_FILES['att_files']['tmp_name']) && is_array($_FILES['att_files']['tmp_name'])) {
            foreach ($_FILES['att_files']['tmp_name'] as $idx => $tmp) {
                $err = (int) ($_FILES['att_files']['error'][$idx] ?? UPLOAD_ERR_NO_FILE);
                if ($err === UPLOAD_ERR_OK && $tmp !== '') {
                    $uploaded[] = [
                        'tmp'  => $tmp,
                        'name' => (string) ($_FILES['att_files']['name'][$idx] ?? ('file_' . $idx)),
                    ];
                }
            }
        } elseif (!empty($_FILES['att_file']['tmp_name']) && (int) ($_FILES['att_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $uploaded[] = [
                'tmp'  => $_FILES['att_file']['tmp_name'],
                'name' => (string) $_FILES['att_file']['name'],
            ];
        }

        if (empty($uploaded)) {
            flash('danger', 'Pilih minimal satu file absensi (.xls, .xlsx, .csv, atau .zip).');
            redirect('modules/attendances/import.php');
        }

        $filesSummary = [];
        $dedup = [];
        foreach ($uploaded as $file) {
            try {
                $res = AttendanceImportHelper::parseUpload($file['tmp'], $file['name']);
                array_push($filesSummary, ...$res['files']);
                foreach ($res['records'] as $r) {
                    $key = mb_strtolower($r['raw_name']) . '|' . $r['dept'] . '|' . $r['att_date'];
                    if (!isset($dedup[$key]) || $r['scan_count'] > $dedup[$key]['scan_count']) {
                        $dedup[$key] = $r;
                    }
                }
            } catch (Throwable $e) {
                $filesSummary[] = ['name' => $file['name'], 'records' => 0, 'error' => $e->getMessage()];
            }
        }

        $records = array_values($dedup);
        if (empty($records)) {
            flash('warning', 'Tidak ada data scan absensi yang terbaca dari file yang diunggah.');
            redirect('modules/attendances/import.php');
        }

        $empMap = AttendanceImportHelper::matchEmployees($records, $pdo);
        $_SESSION['att_import_records'] = $records;
        $preview = [
            'files'   => $filesSummary,
            'records' => $records,
        ];
    } elseif ($action === 'commit') {
        $records = $_SESSION['att_import_records'] ?? [];
        if (empty($records)) {
            flash('danger', 'Sesi preview tidak ditemukan. Silakan upload ulang file.');
            redirect('modules/attendances/import.php');
        }
        $postedMap = is_array($_POST['emp_map'] ?? null) ? $_POST['emp_map'] : [];
        if (!$isAdmin) {
            $allowedEmpIds = array_flip(array_map(static fn($e) => (int) $e['id'], $allEmployees));
            foreach ($postedMap as $k => $eid) {
                if (!isset($allowedEmpIds[(int) $eid])) {
                    $postedMap[$k] = 0;
                }
            }
        }
        $saved = AttendanceImportHelper::saveRecords($records, $postedMap, $pdo);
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
<div class="card-soft p-4" style="max-width: 720px;">
    <form method="post" enctype="multipart/form-data" id="attImportForm" data-once>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="preview">
        <div class="mb-3">
            <label class="form-label fw-semibold" for="att_files">Pilih / Tarik File Mesin Absensi (Bisa Banyak Sekaligus)</label>
            <div class="upload-dropzone" id="attDropzone" role="button" tabindex="0" aria-label="Area unggah file absensi">
                <input type="file" class="d-none" id="att_files" name="att_files[]" accept=".xls,.xlsx,.csv,.zip" multiple>
                <div class="upload-dropzone-icon"><i class="bi bi-cloud-arrow-up"></i></div>
                <div class="fw-semibold mb-1">Tarik &amp; lepas file di sini, atau klik untuk memilih</div>
                <div class="text-muted small">Mendukung banyak file <code>.xls</code>, <code>.xlsx</code>, <code>.csv</code>, atau <code>.zip</code> cabang sekaligus</div>
            </div>
            <div id="attFileList" class="mt-3 d-none">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <span class="small fw-semibold"><span id="attFileCount">0</span> file dipilih</span>
                    <button type="button" class="btn btn-link btn-sm text-danger p-0 text-decoration-none" id="attClearFiles">Hapus semua</button>
                </div>
                <ul class="list-group list-group-flush border rounded-3 overflow-hidden" id="attFileItems"></ul>
            </div>
            <div class="form-text mt-2">
                Format otomatis dikenali: Laporan Clock / Punch / Detail Absensi (ZKTeco / Fingerspot) per cabang maupun arsip <code>.zip</code>.
            </div>
        </div>
        <button type="submit" class="btn btn-primary rounded-pill px-4" id="attSubmitBtn" disabled>
            <i class="bi bi-search me-1"></i>Baca &amp; Preview Data
        </button>
    </form>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var zone = document.getElementById('attDropzone');
    var input = document.getElementById('att_files');
    var listWrap = document.getElementById('attFileList');
    var listEl = document.getElementById('attFileItems');
    var countEl = document.getElementById('attFileCount');
    var clearBtn = document.getElementById('attClearFiles');
    var submitBtn = document.getElementById('attSubmitBtn');
    if (!zone || !input) return;

    var allowed = /\.(xls|xlsx|csv|zip)$/i;
    var selectedFiles = [];

    function formatSize(bytes) {
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
    }

    function syncInput() {
        if (typeof DataTransfer !== 'undefined') {
            var dt = new DataTransfer();
            selectedFiles.forEach(function (f) { dt.items.add(f); });
            input.files = dt.files;
        }
        renderList();
    }

    function renderList() {
        listEl.innerHTML = '';
        if (selectedFiles.length === 0) {
            listWrap.classList.add('d-none');
            submitBtn.disabled = true;
            return;
        }
        listWrap.classList.remove('d-none');
        submitBtn.disabled = false;
        countEl.textContent = selectedFiles.length;
        selectedFiles.forEach(function (f, idx) {
            var li = document.createElement('li');
            li.className = 'list-group-item d-flex align-items-center justify-content-between py-2 px-3 bg-transparent';
            var info = document.createElement('div');
            info.className = 'text-truncate me-2';
            var icon = document.createElement('i');
            icon.className = (/\.zip$/i.test(f.name) ? 'bi bi-file-earmark-zip' : 'bi bi-file-earmark-spreadsheet') + ' text-primary me-2';
            var name = document.createElement('span');
            name.className = 'small fw-medium';
            name.textContent = f.name;
            var size = document.createElement('span');
            size.className = 'text-muted ms-2';
            size.style.fontSize = '.75rem';
            size.textContent = formatSize(f.size);
            info.appendChild(icon);
            info.appendChild(name);
            info.appendChild(size);

            var rm = document.createElement('button');
            rm.type = 'button';
            rm.className = 'btn btn-sm btn-link text-muted p-0';
            rm.setAttribute('aria-label', 'Hapus file');
            rm.innerHTML = '<i class="bi bi-x-lg"></i>';
            rm.addEventListener('click', function () {
                selectedFiles.splice(idx, 1);
                syncInput();
            });

            li.appendChild(info);
            li.appendChild(rm);
            listEl.appendChild(li);
        });
    }

    function addFiles(fileList) {
        Array.prototype.forEach.call(fileList, function (f) {
            if (!allowed.test(f.name)) return;
            var exists = selectedFiles.some(function (s) {
                return s.name === f.name && s.size === f.size && s.lastModified === f.lastModified;
            });
            if (!exists) selectedFiles.push(f);
        });
        syncInput();
    }

    zone.addEventListener('click', function () { input.click(); });
    zone.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            input.click();
        }
    });
    input.addEventListener('change', function () {
        if (input.files && input.files.length) addFiles(input.files);
    });
    clearBtn.addEventListener('click', function () {
        selectedFiles = [];
        syncInput();
    });

    ['dragenter', 'dragover'].forEach(function (ev) {
        zone.addEventListener(ev, function (e) {
            e.preventDefault();
            e.stopPropagation();
            zone.classList.add('is-dragover');
        });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
        zone.addEventListener(ev, function (e) {
            e.preventDefault();
            e.stopPropagation();
            zone.classList.remove('is-dragover');
        });
    });
    zone.addEventListener('drop', function (e) {
        if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
            addFiles(e.dataTransfer.files);
        }
    });
});
</script>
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
