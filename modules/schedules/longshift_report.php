<?php
/**
 * Laporan Rekap Longshift (08:00 - 16:00) bulanan + Export CSV.
 * Dapat diakses oleh Admin DC, SPV, dan Admin Cabang (terkunci ke cabang sendiri).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc', 'spv', 'admin_cabang');

$pdo     = db();
$u       = current_user();
$isAdmin = $u['role'] === 'admin_dc';

$month  = max(1, min(12, (int) input('month', date('n'))));
$year   = max(2020, min(2035, (int) input('year', date('Y'))));
$allowedBranchIds = user_branch_ids($u);
$branch = (int) input('branch', 0);

if (!$isAdmin && empty($allowedBranchIds)) {
    abort(403, 'Akun Anda belum terhubung ke cabang. Hubungi Admin DC.');
}
if (!$isAdmin && $branch > 0 && !in_array($branch, $allowedBranchIds, true)) {
    $branch = 0;
}

$start = sprintf('%04d-%02d-01', $year, $month);
$end   = date('Y-m-t', strtotime($start));

$sql = "SELECT s.work_date, s.shift_name, s.notes,
               e.id AS emp_id, e.nik, e.full_name,
               COALESCE(ba.name, bo.name, '-') AS branch_name
          FROM schedules s
          JOIN employees e ON e.id = s.employee_id
     LEFT JOIN branches bo ON bo.id = e.origin_branch_id
     LEFT JOIN branches ba ON ba.id = s.assigned_branch_id
         WHERE s.work_date BETWEEN :start AND :end
           AND LOWER(s.shift_name) LIKE '%longshift%'";
$params = [':start' => $start, ':end' => $end];
if ($branch > 0) {
    $sql .= ' AND e.origin_branch_id = :branch';
    $params[':branch'] = $branch;
} elseif (!$isAdmin) {
    $inB = implode(',', array_map('intval', $allowedBranchIds));
    $sql .= " AND e.origin_branch_id IN ({$inB})";
}
$sql .= ' ORDER BY s.work_date DESC, branch_name ASC, e.full_name ASC';

$st = $pdo->prepare($sql);
$st->execute($params);
$details = $st->fetchAll();

// Ringkasan jumlah Longshift per karyawan
$recap = [];
foreach ($details as $d) {
    $eid = (int) $d['emp_id'];
    if (!isset($recap[$eid])) {
        $recap[$eid] = [
            'nik'         => $d['nik'],
            'full_name'   => $d['full_name'],
            'branch_name' => $d['branch_name'],
            'total_days'  => 0,
        ];
    }
    $recap[$eid]['total_days']++;
}
$summaryRows = array_values($recap);
usort($summaryRows, static fn($a, $b) => ($b['total_days'] <=> $a['total_days']) ?: strcmp($a['full_name'], $b['full_name']));

/* ---------- Export CSV ---------- */
if (input('export') === 'csv') {
    $filename = sprintf('laporan_longshift_%04d_%02d.csv', $year, $month);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Tanggal', 'NIK', 'Nama Karyawan', 'Cabang', 'Shift', 'Catatan / Alasan']);
    foreach ($details as $d) {
        fputcsv($out, [$d['work_date'], $d['nik'], $d['full_name'], $d['branch_name'], $d['shift_name'], $d['notes'] ?? '']);
    }
    fclose($out);
    exit;
}

$branches = $pdo->query('SELECT id, name FROM branches ORDER BY is_active DESC, id')->fetchAll();
$totalEvents = count($details);
$totalEmp    = count($summaryRows);

$pageTitle  = 'Laporan Longshift';
$activeMenu = 'longshift_report';
require __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0">Laporan Longshift (08:00 – 16:00)</h2>
        <p class="text-muted small mb-0"><?= e(BULAN_ID[$month] . ' ' . $year) ?> &middot; <?= $totalEmp ?> karyawan &middot; <?= $totalEvents ?> kejadian longshift</p>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= e(url('modules/schedules/index.php?month=' . $month . '&year=' . $year)) ?>" class="btn btn-light btn-sm rounded-pill px-3"><i class="bi bi-calendar-week me-1"></i>Atur Jadwal</a>
        <a href="<?= e(query_with(['export' => 'csv'])) ?>" class="btn btn-primary btn-sm rounded-pill px-3"><i class="bi bi-download me-1"></i>Export CSV</a>
    </div>
</div>

<div class="card-soft mb-3">
    <form class="filter-bar align-items-center" method="get">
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
        <?php if ($isAdmin): ?>
            <select name="branch" class="form-select form-select-sm w-auto rounded-pill" data-autosubmit>
                <option value="">Semua cabang</option>
                <?php foreach ($branches as $b): ?>
                    <option value="<?= (int) $b['id'] ?>" <?= $branch === (int) $b['id'] ? 'selected' : '' ?>><?= e($b['name']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <span class="small text-muted ms-md-auto">
            <i class="bi bi-info-circle me-1"></i>Operasional 1 shift pagi–sore (08:00 – 16:00)
        </span>
    </form>

    <?php if (!$details): ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="bi bi-clock-history"></i></div>
            <p class="mt-3 mb-0">Tidak ada catatan Longshift pada periode <?= e(BULAN_ID[$month] . ' ' . $year) ?>.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-modern">
                <thead>
                <tr>
                    <th>Tanggal</th>
                    <th>Karyawan</th>
                    <th>Cabang</th>
                    <th>Shift</th>
                    <th>Catatan / Alasan</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($details as $d): ?>
                    <tr>
                        <td class="text-nowrap fw-semibold"><?= e(tgl_id($d['work_date'], true)) ?></td>
                        <td>
                            <div class="fw-semibold"><?= e($d['full_name']) ?></div>
                            <div class="small text-muted"><?= e($d['nik']) ?></div>
                        </td>
                        <td class="small"><?= e($d['branch_name']) ?></td>
                        <td><span class="shift-pill shift-longshift"><?= e($d['shift_name']) ?></span></td>
                        <td class="small text-muted"><?= e($d['notes'] ?: '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php if ($summaryRows): ?>
<div class="card-soft">
    <div class="card-header"><i class="bi bi-bar-chart me-1 text-primary"></i> Ringkasan Longshift per Karyawan</div>
    <div class="table-responsive">
        <table class="table table-modern">
            <thead>
            <tr>
                <th>Karyawan</th>
                <th>Cabang</th>
                <th class="text-center">Total Longshift</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($summaryRows as $sr): ?>
                <tr>
                    <td>
                        <div class="fw-semibold"><?= e($sr['full_name']) ?></div>
                        <div class="small text-muted"><?= e($sr['nik']) ?></div>
                    </td>
                    <td class="small"><?= e($sr['branch_name']) ?></td>
                    <td class="text-center"><span class="shift-pill shift-longshift"><?= (int) $sr['total_days'] ?> hari</span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
