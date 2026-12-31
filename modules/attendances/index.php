<?php
/**
 * Rekap Absensi Bulanan & Sinkronisasi Otomatis (attendances + leave_requests + schedules).
 * - Admin DC: Rekap semua cabang, Detail Harian + Edit Manual, Export CSV, tombol Import.
 * - SPV: Rekap cabang yang dinaungi (read-only), Detail Harian, Export CSV.
 * - Karyawan: Riwayat Absensi Saya (mobile-friendly).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_login();
require_once __DIR__ . '/AttendanceHelper.php';

$pdo  = db();
$u    = current_user();
$role = $u['role'];
AttendanceHelper::ensureSchema($pdo);

$month = max(1, min(12, (int) input('month', date('n'))));
$year  = max(2020, min(2035, (int) input('year', date('Y'))));
$start = sprintf('%04d-%02d-01', $year, $month);
$end   = date('Y-m-t', strtotime($start));
$today = date('Y-m-d');

$activeMenu = 'attendance';

/* =====================================================================
   TAMPILAN KARYAWAN — Riwayat Absensi Saya (Mobile-Friendly)
   ===================================================================== */
if ($role === 'karyawan') {
    $pageTitle = 'Riwayat Absensi Saya';
    $days = [];
    if ($u['employee_id']) {
        $empId = (int) $u['employee_id'];
        $attMap = [];
        $stA = $pdo->prepare('SELECT * FROM attendances WHERE employee_id = ? AND work_date BETWEEN ? AND ?');
        $stA->execute([$empId, $start, $end]);
        foreach ($stA->fetchAll() as $a) $attMap[$a['work_date']] = $a;

        $leaveMap = [];
        $stL = $pdo->prepare("SELECT type, start_date, end_date, reason FROM leave_requests WHERE employee_id = ? AND status = 'disetujui' AND start_date <= ? AND end_date >= ?");
        $stL->execute([$empId, $end, $start]);
        foreach ($stL->fetchAll() as $l) {
            for ($d = max(strtotime($start), strtotime($l['start_date'])); $d <= min(strtotime($end), strtotime($l['end_date'])); $d = strtotime('+1 day', $d)) {
                $leaveMap[date('Y-m-d', $d)] = $l;
            }
        }

        $schMap = [];
        $stS = $pdo->prepare('SELECT work_date, shift_name FROM schedules WHERE employee_id = ? AND work_date BETWEEN ? AND ?');
        $stS->execute([$empId, $start, $end]);
        foreach ($stS->fetchAll() as $s) $schMap[$s['work_date']] = $s['shift_name'];

        for ($d = strtotime($end); $d >= strtotime($start); $d = strtotime('-1 day', $d)) {
            $dt  = date('Y-m-d', $d);
            if ($dt > $today) continue;
            $att = $attMap[$dt] ?? null;
            $lv  = $leaveMap[$dt] ?? null;
            $sch = $schMap[$dt] ?? null;

            if ($att) $status = $att['status'];
            elseif ($lv) $status = $lv['type'];
            elseif ($sch && strcasecmp($sch, 'Libur') === 0) $status = 'libur';
            elseif ($sch) $status = 'alpa';
            else continue;

            $days[] = ['date' => $dt, 'att' => $att, 'lv' => $lv, 'status' => $status];
        }
    }

    require __DIR__ . '/../../includes/header.php';
    ?>
    <div class="mx-auto" style="max-width:640px">
        <div class="d-flex align-items-center justify-content-between mb-3">
            <div>
                <h2 class="h5 fw-bold mb-0">Riwayat Absensi Saya</h2>
                <p class="text-muted small mb-0"><?= e(BULAN_ID[$month] . ' ' . $year) ?></p>
            </div>
            <form class="d-flex gap-1" method="get">
                <select name="month" class="form-select form-select-sm rounded-pill" data-autosubmit>
                    <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?= $m ?>" <?= $m === $month ? 'selected' : '' ?>><?= e(substr(BULAN_ID[$m], 0, 3)) ?></option>
                    <?php endfor; ?>
                </select>
                <select name="year" class="form-select form-select-sm rounded-pill" data-autosubmit>
                    <?php for ($y = (int) date('Y') - 1; $y <= (int) date('Y') + 1; $y++): ?>
                        <option value="<?= $y ?>" <?= $y === $year ? 'selected' : '' ?>><?= $y ?></option>
                    <?php endfor; ?>
                </select>
            </form>
        </div>

        <?php if (!$days): ?>
            <div class="card-soft">
                <div class="empty-state">
                    <div class="empty-icon"><i class="bi bi-fingerprint"></i></div>
                    <h6 class="mt-3 text-dark">Belum ada riwayat absensi</h6>
                    <p class="small mb-0">Data absensi untuk <?= e(BULAN_ID[$month] . ' ' . $year) ?> belum tersedia.</p>
                </div>
            </div>
        <?php else: ?>
            <div class="d-grid gap-2">
                <?php foreach ($days as $item):
                    $a = $item['att'];
                    ?>
                    <div class="card-soft p-3">
                        <div class="d-flex align-items-center justify-content-between mb-1">
                            <span class="fw-semibold"><?= e(tgl_id($item['date'])) ?></span>
                            <?= AttendanceHelper::statusBadge($item['status']) ?>
                        </div>
                        <div class="d-flex gap-4 small text-muted">
                            <span><i class="bi bi-box-arrow-in-right me-1 text-success"></i>Masuk: <strong class="text-dark font-monospace"><?= $a && $a['clock_in'] ? e(substr($a['clock_in'], 0, 5)) : '-' ?></strong></span>
                            <span><i class="bi bi-box-arrow-right me-1 text-primary"></i>Pulang: <strong class="text-dark font-monospace"><?= $a && $a['clock_out'] ? e(substr($a['clock_out'], 0, 5)) : '-' ?></strong></span>
                        </div>
                        <?php if ($a && (int) $a['late_minutes'] > 0): ?>
                            <div class="small text-warning mt-1"><i class="bi bi-clock-history me-1"></i>Terlambat <?= (int) $a['late_minutes'] ?> menit</div>
                        <?php endif; ?>
                        <?php if (!empty($a['notes'])): ?>
                            <div class="small text-muted mt-1"><i class="bi bi-pencil-square me-1"></i><?= e($a['notes']) ?></div>
                        <?php elseif (!empty($item['lv']['reason'])): ?>
                            <div class="small text-muted mt-1"><i class="bi bi-chat-left-text me-1"></i><?= e($item['lv']['reason']) ?></div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php
    require __DIR__ . '/../../includes/footer.php';
    exit;
}

/* =====================================================================
   TAMPILAN ADMIN DC & SPV — Rekap Absensi Bulanan
   ===================================================================== */
$isAdmin = $role === 'admin_dc';
$isSpv   = $role === 'spv';
$allowedBranchIds = user_branch_ids($u);
$branch  = (int) input('branch', 0);
$q       = (string) input('q');

if (!$isAdmin && empty($allowedBranchIds)) {
    abort(403, 'Akun Anda belum terhubung ke cabang. Hubungi Admin DC.');
}
if (!$isAdmin && $branch > 0 && !in_array($branch, $allowedBranchIds, true)) {
    $branch = 0;
}

$empWhere  = ["e.employment_status <> 'resign'"];
$empParams = [];
if ($branch > 0) {
    $empWhere[] = 'e.origin_branch_id = :branch';
    $empParams[':branch'] = $branch;
} elseif (!$isAdmin) {
    $inB = implode(',', array_map('intval', $allowedBranchIds));
    $empWhere[] = "e.origin_branch_id IN ({$inB})";
}
if ($q !== '') {
    $empWhere[] = '(e.full_name LIKE :q1 OR e.nik LIKE :q2)';
    $empParams[':q1'] = $empParams[':q2'] = '%' . $q . '%';
}

$stEmp = $pdo->prepare(
    'SELECT e.id, e.nik, e.full_name, b.name AS branch_name
       FROM employees e
  LEFT JOIN branches b ON b.id = e.origin_branch_id
      WHERE ' . implode(' AND ', $empWhere) . '
   ORDER BY b.id, e.full_name'
);
$stEmp->execute($empParams);
$employees = $stEmp->fetchAll();

// Ambil data 3 tabel untuk karyawan yang tampil
$recap = [];
if ($employees) {
    $empIds = array_map(static fn($e) => (int) $e['id'], $employees);
    $in     = implode(',', array_fill(0, count($empIds), '?'));

    $attByEmp = [];
    $stA = $pdo->prepare("SELECT employee_id, work_date, status, late_minutes FROM attendances WHERE employee_id IN ($in) AND work_date BETWEEN ? AND ?");
    $stA->execute([...$empIds, $start, $end]);
    foreach ($stA->fetchAll() as $a) {
        $attByEmp[(int) $a['employee_id']][$a['work_date']] = $a;
    }

    $leaveByEmp = [];
    $stL = $pdo->prepare("SELECT employee_id, type, start_date, end_date FROM leave_requests WHERE employee_id IN ($in) AND status = 'disetujui' AND start_date <= ? AND end_date >= ?");
    $stL->execute([...$empIds, $end, $start]);
    foreach ($stL->fetchAll() as $l) {
        for ($d = max(strtotime($start), strtotime($l['start_date'])); $d <= min(strtotime($end), strtotime($l['end_date'])); $d = strtotime('+1 day', $d)) {
            $leaveByEmp[(int) $l['employee_id']][date('Y-m-d', $d)] = $l['type'];
        }
    }

    $schByEmp = [];
    $stS = $pdo->prepare("SELECT employee_id, work_date, shift_name FROM schedules WHERE employee_id IN ($in) AND work_date BETWEEN ? AND ?");
    $stS->execute([...$empIds, $start, $end]);
    foreach ($stS->fetchAll() as $s) {
        $schByEmp[(int) $s['employee_id']][$s['work_date']] = $s['shift_name'];
    }

    // Gabungkan per karyawan per tanggal
    foreach ($employees as $e) {
        $eid = (int) $e['id'];
        $r = [
            'id' => $eid, 'nik' => $e['nik'], 'full_name' => $e['full_name'], 'branch_name' => $e['branch_name'] ?? '-',
            'hadir' => 0, 'terlambat_cnt' => 0, 'terlambat_min' => 0,
            'izin' => 0, 'sakit' => 0, 'cuti' => 0, 'alpa' => 0, 'tidak_lengkap' => 0,
        ];
        for ($d = strtotime($start); $d <= strtotime($end); $d = strtotime('+1 day', $d)) {
            $dt  = date('Y-m-d', $d);
            $att = $attByEmp[$eid][$dt] ?? null;
            $lv  = $leaveByEmp[$eid][$dt] ?? null;
            $sch = $schByEmp[$eid][$dt] ?? null;

            if ($att) {
                $st = $att['status'];
                if ($st === 'hadir') {
                    $r['hadir']++;
                } elseif ($st === 'terlambat') {
                    $r['hadir']++;
                    $r['terlambat_cnt']++;
                    $r['terlambat_min'] += (int) $att['late_minutes'];
                } elseif ($st === 'tidak_lengkap') {
                    $r['tidak_lengkap']++;
                } elseif (isset($r[$st])) {
                    $r[$st]++;
                }
            } elseif ($lv && isset($r[$lv])) {
                $r[$lv]++;
            } elseif ($sch && strcasecmp($sch, 'Libur') !== 0 && $dt <= $today) {
                $r['alpa']++;
            }
        }
        $recap[] = $r;
    }
}

/* ---------- Export CSV ---------- */
if (input('export') === 'csv') {
    $filename = sprintf('rekap_absensi_%04d_%02d.csv', $year, $month);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['NIK', 'Nama', 'Cabang Asal', 'Hadir', 'Terlambat (Kali)', 'Terlambat (Menit)', 'Izin', 'Sakit', 'Cuti', 'Alpa', 'Tidak Lengkap']);
    foreach ($recap as $r) {
        fputcsv($out, [$r['nik'], $r['full_name'], $r['branch_name'], $r['hadir'], $r['terlambat_cnt'], $r['terlambat_min'], $r['izin'], $r['sakit'], $r['cuti'], $r['alpa'], $r['tidak_lengkap']]);
    }
    fclose($out);
    exit;
}

if ($isAdmin) {
    $branches = $pdo->query('SELECT id, name FROM branches ORDER BY is_active DESC, id')->fetchAll();
} else {
    $inB = implode(',', array_map('intval', $allowedBranchIds));
    $branches = $pdo->query("SELECT id, name FROM branches WHERE id IN ({$inB}) ORDER BY is_active DESC, id")->fetchAll();
}
$pageTitle = 'Rekap Absensi Bulanan';
require __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0">Rekap Absensi Bulanan</h2>
        <p class="text-muted small mb-0"><?= e(BULAN_ID[$month] . ' ' . $year) ?> &middot; <?= count($recap) ?> karyawan</p>
    </div>
    <div class="d-flex gap-2">
        <?php if (in_array($role, ['admin_dc', 'spv', 'admin_cabang'], true)): ?>
            <a href="<?= e(url('modules/attendances/import.php')) ?>" class="btn btn-primary btn-sm rounded-pill px-3"><i class="bi bi-upload me-1"></i>Import Mesin Absen</a>
        <?php endif; ?>
        <a href="<?= e(query_with(['export' => 'csv'])) ?>" class="btn btn-soft btn-sm rounded-pill px-3"><i class="bi bi-download me-1"></i>Export CSV</a>
    </div>
</div>

<div class="card-soft">
    <form class="filter-bar align-items-center" method="get">
        <div class="search-input">
            <i class="bi bi-search"></i>
            <input type="search" name="q" class="form-control" placeholder="Cari nama atau NIK..." value="<?= e($q) ?>">
        </div>
        <select name="month" class="form-select form-select-sm w-auto rounded-pill" data-autosubmit>
            <?php for ($m = 1; $m <= 12; $m++): ?>
                <option value="<?= $m ?>" <?= $m === $month ? 'selected' : '' ?>><?= e(BULAN_ID[$m]) ?></option>
            <?php endfor; ?>
        </select>
        <select name="year" class="form-select form-select-sm w-auto rounded-pill" data-autosubmit>
            <?php for ($y = (int) date('Y') - 1; $y <= (int) date('Y') + 1; $y++): ?>
                <option value="<?= $y ?>" <?= $y === $year ? 'selected' : '' ?>><?= $y ?></option>
            <?php endfor; ?>
        </select>
        <?php if ($isAdmin || count($branches) > 1): ?>
            <select name="branch" class="form-select form-select-sm w-auto rounded-pill" data-autosubmit>
                <option value=""><?= $isAdmin ? 'Semua cabang' : 'Semua cabang saya' ?></option>
                <?php foreach ($branches as $b): ?>
                    <option value="<?= (int) $b['id'] ?>" <?= $branch === (int) $b['id'] ? 'selected' : '' ?>><?= e($b['name']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <button class="btn btn-soft btn-sm rounded-pill px-3" type="submit">Cari</button>
    </form>

    <?php if (!$recap): ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="bi bi-fingerprint"></i></div>
            <p class="mt-3 mb-0">Tidak ada data karyawan yang cocok.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-modern">
                <thead>
                <tr>
                    <th>Karyawan</th>
                    <th>Cabang Asal</th>
                    <th class="text-center">Hadir</th>
                    <th class="text-center">Terlambat</th>
                    <th class="text-center">Izin</th>
                    <th class="text-center">Sakit</th>
                    <th class="text-center">Cuti</th>
                    <th class="text-center">Alpa</th>
                    <th class="text-center">Tdk Lengkap</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($recap as $r): ?>
                    <tr>
                        <td>
                            <a href="#" class="fw-semibold btn-detail" data-emp-id="<?= (int) $r['id'] ?>"><?= e($r['full_name']) ?></a>
                            <div class="small text-muted"><?= e($r['nik']) ?></div>
                        </td>
                        <td class="small"><?= e($r['branch_name']) ?></td>
                        <td class="text-center"><span class="badge-soft badge-soft-success"><?= (int) $r['hadir'] ?></span></td>
                        <td class="text-center small">
                            <?php if ($r['terlambat_cnt'] > 0): ?>
                                <span class="badge-soft badge-soft-warning"><?= (int) $r['terlambat_cnt'] ?>x / <?= (int) $r['terlambat_min'] ?>m</span>
                            <?php else: ?><span class="text-muted">-</span><?php endif; ?>
                        </td>
                        <td class="text-center"><?= (int) $r['izin'] ?: '<span class="text-muted">0</span>' ?></td>
                        <td class="text-center"><?= (int) $r['sakit'] ?: '<span class="text-muted">0</span>' ?></td>
                        <td class="text-center"><?= (int) $r['cuti'] ?: '<span class="text-muted">0</span>' ?></td>
                        <td class="text-center">
                            <?= $r['alpa'] > 0 ? '<span class="badge-soft badge-soft-danger">' . (int) $r['alpa'] . '</span>' : '<span class="text-muted">0</span>' ?>
                        </td>
                        <td class="text-center">
                            <?= $r['tidak_lengkap'] > 0 ? '<span class="badge-soft badge-soft-warning">' . (int) $r['tidak_lengkap'] . '</span>' : '<span class="text-muted">0</span>' ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="p-3 border-top small text-muted">
            <i class="bi bi-info-circle me-1"></i>Klik nama karyawan untuk melihat <strong>Detail Harian</strong><?= $isAdmin ? ' dan melakukan koreksi manual' : '' ?>.
        </div>
    <?php endif; ?>
</div>

<!-- Modal Detail Harian -->
<div class="modal fade" id="detailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4">
            <div class="modal-header border-0 pb-2">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="detName">Detail Harian</h5>
                    <small class="text-muted" id="detMeta"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body pt-0" id="detBody">
                <div class="text-center py-4 text-muted">Memuat...</div>
            </div>
        </div>
    </div>
</div>

<?php if ($isAdmin): ?>
<!-- Modal Koreksi Manual (Admin DC) -->
<div class="modal fade" id="editAttModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <form id="editAttForm" class="modal-content border-0 rounded-4">
            <?= csrf_field() ?>
            <input type="hidden" name="employee_id" id="eaEmpId">
            <input type="hidden" name="work_date" id="eaDate">
            <div class="modal-header border-0 pb-0">
                <div>
                    <h6 class="modal-title fw-bold mb-0">Koreksi Absensi</h6>
                    <small class="text-muted" id="eaLabel"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label">Jam Masuk</label>
                        <input type="time" name="clock_in" id="eaIn" class="form-control form-control-sm">
                    </div>
                    <div class="col-6">
                        <label class="form-label">Jam Pulang</label>
                        <input type="time" name="clock_out" id="eaOut" class="form-control form-control-sm">
                    </div>
                </div>
                <div class="mb-2">
                    <label class="form-label required">Status</label>
                    <select name="status" id="eaStatus" class="form-select form-select-sm" required>
                        <option value="hadir">Hadir</option>
                        <option value="terlambat">Terlambat</option>
                        <option value="tidak_lengkap">Tidak Lengkap</option>
                        <option value="izin">Izin</option>
                        <option value="sakit">Sakit</option>
                        <option value="cuti">Cuti</option>
                        <option value="alpa">Alpa</option>
                        <option value="libur">Libur</option>
                    </select>
                </div>
                <div>
                    <label class="form-label">Catatan Koreksi</label>
                    <input type="text" name="notes" id="eaNotes" class="form-control form-control-sm" maxlength="255" placeholder="Mis. Dinas luar / listrik mati">
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-light btn-sm rounded-pill px-3" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary btn-sm rounded-pill px-3" id="eaSave">Simpan</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var detEl = document.getElementById('detailModal');
    if (!detEl) return;
    var detModal = bootstrap.Modal.getOrCreateInstance(detEl);
    var isAdmin  = <?= $isAdmin ? 'true' : 'false' ?>;
    var curMonth = <?= (int) $month ?>;
    var curYear  = <?= (int) $year ?>;
    var curEmpId = 0;

    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    function badge(st) {
        var map = {
            hadir: ['success', 'Hadir'], terlambat: ['warning', 'Terlambat'], tidak_lengkap: ['danger', 'Tdk Lengkap'],
            izin: ['info', 'Izin'], sakit: ['info', 'Sakit'], cuti: ['info', 'Cuti'], alpa: ['danger', 'Alpa'], libur: ['secondary', 'Libur']
        };
        if (!st || !map[st]) return '<span class="text-muted small">-</span>';
        return '<span class="badge-soft badge-soft-' + map[st][0] + '">' + map[st][1] + '</span>';
    }

    function loadDetail(empId) {
        curEmpId = empId;
        document.getElementById('detBody').innerHTML = '<div class="text-center py-4 text-muted">Memuat...</div>';
        detModal.show();
        fetch('<?= e(url('modules/attendances/detail.php')) ?>?employee_id=' + empId + '&month=' + curMonth + '&year=' + curYear)
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res.ok) { document.getElementById('detBody').innerHTML = '<div class="alert alert-danger alert-soft">' + esc(res.message) + '</div>'; return; }
                document.getElementById('detName').textContent = res.employee.full_name;
                document.getElementById('detMeta').textContent = res.employee.nik + ' · ' + res.employee.branch + ' · <?= e(BULAN_ID[$month] . ' ' . $year) ?>';
                var html = '<div class="table-responsive"><table class="table table-modern table-sm"><thead><tr>'
                    + '<th>Tanggal</th><th>Masuk</th><th>Pulang</th><th>Status</th><th>Keterangan</th>' + (isAdmin ? '<th></th>' : '') + '</tr></thead><tbody>';
                res.days.forEach(function (d) {
                    var ket = [];
                    if (d.bko_branch) ket.push('<span class="badge-bko">BKO: ' + esc(d.bko_branch) + '</span>');
                    if (d.late > 0) ket.push('<span class="text-warning small">Telat ' + d.late + 'm</span>');
                    if (d.leave_note) ket.push('<span class="small text-info">' + esc(d.leave_note) + '</span>');
                    if (d.notes) ket.push('<span class="small text-muted">' + esc(d.notes) + '</span>');
                    html += '<tr>'
                        + '<td class="text-nowrap small">' + esc(d.date_label) + '</td>'
                        + '<td class="font-monospace small">' + (d.clock_in || '-') + '</td>'
                        + '<td class="font-monospace small">' + (d.clock_out || '-') + '</td>'
                        + '<td>' + badge(d.status) + '</td>'
                        + '<td>' + (ket.join(' ') || '<span class="text-muted small">-</span>') + '</td>'
                        + (isAdmin ? '<td class="text-end"><button type="button" class="btn btn-light btn-sm py-0 px-2 btn-ea" data-date="' + d.date + '" data-label="' + esc(d.date_label) + '" data-in="' + d.clock_in + '" data-out="' + d.clock_out + '" data-status="' + (d.status || 'hadir') + '" data-notes="' + esc(d.notes) + '"><i class="bi bi-pencil"></i></button></td>' : '')
                        + '</tr>';
                });
                html += '</tbody></table></div>';
                document.getElementById('detBody').innerHTML = html;
            });
    }

    document.addEventListener('click', function (e) {
        var a = e.target.closest('.btn-detail');
        if (!a) return;
        e.preventDefault();
        loadDetail(a.dataset.empId);
    });

    if (isAdmin) {
        var eaEl = document.getElementById('editAttModal');
        var eaModal = bootstrap.Modal.getOrCreateInstance(eaEl);
        document.getElementById('detBody').addEventListener('click', function (e) {
            var btn = e.target.closest('.btn-ea');
            if (!btn) return;
            document.getElementById('eaEmpId').value  = curEmpId;
            document.getElementById('eaDate').value   = btn.dataset.date;
            document.getElementById('eaLabel').textContent = btn.dataset.label;
            document.getElementById('eaIn').value     = btn.dataset.in;
            document.getElementById('eaOut').value    = btn.dataset.out;
            document.getElementById('eaStatus').value = btn.dataset.status || 'hadir';
            document.getElementById('eaNotes').value  = btn.dataset.notes || '';
            eaModal.show();
        });

        document.getElementById('editAttForm').addEventListener('submit', function (e) {
            e.preventDefault();
            var btn = document.getElementById('eaSave');
            btn.disabled = true;
            fetch('<?= e(url('modules/attendances/detail.php')) ?>', { method: 'POST', body: new FormData(e.target) })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    btn.disabled = false;
                    if (!res.ok) { window.appToast(res.message || 'Gagal menyimpan.'); return; }
                    eaModal.hide();
                    window.appToast('Koreksi absensi disimpan.');
                    loadDetail(curEmpId);
                }).catch(function () { btn.disabled = false; window.appToast('Kesalahan jaringan.'); });
        });
    }
});
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
