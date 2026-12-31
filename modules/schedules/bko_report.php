<?php
/**
 * Laporan Rekap Perbantuan (BKO) bulanan + Export CSV.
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
$onlyBko = input('only_bko', '0') === '1';

if (!$isAdmin && empty($allowedBranchIds)) {
    abort(403, 'Akun Anda belum terhubung ke cabang. Hubungi Admin DC.');
}
if (!$isAdmin && $branch > 0 && !in_array($branch, $allowedBranchIds, true)) {
    $branch = 0;
}

$start = sprintf('%04d-%02d-01', $year, $month);
$end   = date('Y-m-t', strtotime($start));

// Ambil seluruh jadwal kerja (non-Libur) pada periode ini
$sql = "SELECT e.id AS emp_id, e.nik, e.full_name, bo.name AS origin_branch,
               s.is_bko, ba.name AS assigned_branch
          FROM schedules s
          JOIN employees e ON e.id = s.employee_id
     LEFT JOIN branches bo ON bo.id = e.origin_branch_id
     LEFT JOIN branches ba ON ba.id = s.assigned_branch_id
         WHERE s.work_date BETWEEN :start AND :end
           AND LOWER(s.shift_name) <> 'libur'";
$params = [':start' => $start, ':end' => $end];
if ($branch > 0) {
    $sql .= ' AND e.origin_branch_id = :branch';
    $params[':branch'] = $branch;
} elseif (!$isAdmin) {
    $inB = implode(',', array_map('intval', $allowedBranchIds));
    $sql .= " AND e.origin_branch_id IN ({$inB})";
}
$sql .= ' ORDER BY bo.id, e.full_name';

$st = $pdo->prepare($sql);
$st->execute($params);

// Agregasi per karyawan
$recap = [];
foreach ($st->fetchAll() as $r) {
    $id = (int) $r['emp_id'];
    if (!isset($recap[$id])) {
        $recap[$id] = [
            'nik'           => $r['nik'],
            'full_name'     => $r['full_name'],
            'origin_branch' => $r['origin_branch'] ?? '-',
            'total_work'    => 0,
            'origin_days'   => 0,
            'bko_days'      => 0,
            'bko_targets'   => [],
        ];
    }
    $recap[$id]['total_work']++;
    if ((int) $r['is_bko'] === 1) {
        $recap[$id]['bko_days']++;
        $target = $r['assigned_branch'] ?? 'Lainnya';
        $recap[$id]['bko_targets'][$target] = ($recap[$id]['bko_targets'][$target] ?? 0) + 1;
    } else {
        $recap[$id]['origin_days']++;
    }
}

$rows = array_values($recap);
if ($onlyBko) {
    $rows = array_values(array_filter($rows, static fn($r) => $r['bko_days'] > 0));
}
// Urutkan: yang punya BKO paling banyak di atas
usort($rows, static fn($a, $b) => ($b['bko_days'] <=> $a['bko_days']) ?: strcmp($a['full_name'], $b['full_name']));

// Format rincian cabang tujuan
foreach ($rows as &$row) {
    $parts = [];
    foreach ($row['bko_targets'] as $tName => $cnt) {
        $parts[] = "{$cnt} hari {$tName}";
    }
    $row['bko_detail'] = $parts ? implode(', ', $parts) : '-';
}
unset($row);

/* ---------- Export CSV ---------- */
if (input('export') === 'csv') {
    $filename = sprintf('rekap_bko_%04d_%02d.csv', $year, $month);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    // UTF-8 BOM agar Excel membaca karakter dengan rapi
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['NIK', 'Nama Karyawan', 'Cabang Asal', 'Total Hari Kerja', 'Hari di Cabang Asal', 'Total Hari Perbantuan (BKO)', 'Rincian Cabang Tujuan']);
    foreach ($rows as $r) {
        fputcsv($out, [$r['nik'], $r['full_name'], $r['origin_branch'], $r['total_work'], $r['origin_days'], $r['bko_days'], $r['bko_detail']]);
    }
    fclose($out);
    exit;
}

$branches = $pdo->query('SELECT id, name FROM branches ORDER BY is_active DESC, id')->fetchAll();
$totalBkoDays = array_sum(array_column($rows, 'bko_days'));
$totalBkoEmp  = count(array_filter($rows, static fn($r) => $r['bko_days'] > 0));

$pageTitle  = 'Laporan Rekap BKO';
$activeMenu = 'bko_report';
require __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0">Rekap Perbantuan (BKO)</h2>
        <p class="text-muted small mb-0"><?= e(BULAN_ID[$month] . ' ' . $year) ?> &middot; <?= $totalBkoEmp ?> karyawan &middot; <?= $totalBkoDays ?> total hari BKO</p>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= e(url('modules/schedules/index.php?month=' . $month . '&year=' . $year)) ?>" class="btn btn-light btn-sm rounded-pill px-3"><i class="bi bi-calendar-week me-1"></i>Matriks Jadwal</a>
        <a href="<?= e(query_with(['export' => 'csv'])) ?>" class="btn btn-primary btn-sm rounded-pill px-3"><i class="bi bi-download me-1"></i>Export CSV</a>
    </div>
</div>

<div class="card-soft">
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
                <option value="">Semua cabang asal</option>
                <?php foreach ($branches as $b): ?>
                    <option value="<?= (int) $b['id'] ?>" <?= $branch === (int) $b['id'] ? 'selected' : '' ?>><?= e($b['name']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <div class="form-check form-switch ms-md-auto mb-0">
            <input class="form-check-input" type="checkbox" id="onlyBko" name="only_bko" value="1" <?= $onlyBko ? 'checked' : '' ?> data-autosubmit>
            <label class="form-check-label small" for="onlyBko">Hanya yang BKO</label>
        </div>
    </form>

    <?php if (!$rows): ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="bi bi-arrow-left-right"></i></div>
            <p class="mt-3 mb-0">Belum ada data jadwal pada periode <?= e(BULAN_ID[$month] . ' ' . $year) ?>.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-modern">
                <thead>
                <tr>
                    <th>Karyawan</th>
                    <th>Cabang Asal</th>
                    <th class="text-center">Total Hari Kerja</th>
                    <th class="text-center">Di Cabang Asal</th>
                    <th class="text-center">Hari BKO</th>
                    <th>Rincian Cabang Tujuan</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td>
                            <div class="fw-semibold"><?= e($r['full_name']) ?></div>
                            <div class="small text-muted"><?= e($r['nik']) ?></div>
                        </td>
                        <td><?= e($r['origin_branch']) ?></td>
                        <td class="text-center fw-semibold"><?= (int) $r['total_work'] ?></td>
                        <td class="text-center"><?= (int) $r['origin_days'] ?></td>
                        <td class="text-center">
                            <?php if ($r['bko_days'] > 0): ?>
                                <span class="badge-bko"><?= (int) $r['bko_days'] ?> hari</span>
                            <?php else: ?>
                                <span class="text-muted">0</span>
                            <?php endif; ?>
                        </td>
                        <td class="small"><?= e($r['bko_detail']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
