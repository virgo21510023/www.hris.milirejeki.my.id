<?php
/**
 * Modul Jadwal Shift & Perbantuan (BKO).
 * - Admin DC, SPV & Admin Cabang (terkunci ke cabang sendiri): Matriks Mingguan / Bulanan + Modal Edit & BKO + Copy Minggu Lalu.
 * - Karyawan: Kartu jadwal mobile-friendly dengan badge Perbantuan (BKO).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_login();

$pdo  = db();
$u    = current_user();
$role = $u['role'];

const HARI_ID = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
const SHIFT_OPTIONS = [
    'Pagi'      => ['label' => 'Pagi',      'cls' => 'shift-pagi'],
    'Siang'     => ['label' => 'Siang',     'cls' => 'shift-siang'],
    'Middle'    => ['label' => 'Middle',    'cls' => 'shift-middle'],
    'Full'      => ['label' => 'Full',      'cls' => 'shift-full'],
    'Longshift' => ['label' => 'Longshift', 'cls' => 'shift-longshift'],
    'Libur'     => ['label' => 'Libur',     'cls' => 'shift-libur'],
];

function shift_pill_class(string $shiftName): string
{
    $low = strtolower($shiftName);
    if (str_contains($low, 'pagi'))      return 'shift-pagi';
    if (str_contains($low, 'siang'))     return 'shift-siang';
    if (str_contains($low, 'middle'))    return 'shift-middle';
    if (str_contains($low, 'full'))      return 'shift-full';
    if (str_contains($low, 'longshift')) return 'shift-longshift';
    if (str_contains($low, 'libur'))     return 'shift-libur';
    return 'shift-other';
}

$pageTitle  = $role === 'karyawan' ? 'Jadwal Saya' : 'Jadwal & Perbantuan (BKO)';
$activeMenu = 'schedules';

/* =====================================================================
   TAMPILAN KARYAWAN (Mobile-Friendly)
   ===================================================================== */
if ($role === 'karyawan') {
    $month = max(1, min(12, (int) input('month', date('n'))));
    $year  = max(2020, min(2035, (int) input('year', date('Y'))));
    $start = sprintf('%04d-%02d-01', $year, $month);
    $end   = date('Y-m-t', strtotime($start));

    $schedules = [];
    if ($u['employee_id']) {
        $st = $pdo->prepare(
            'SELECT s.*, b.name AS assigned_name
               FROM schedules s
          LEFT JOIN branches b ON b.id = s.assigned_branch_id
              WHERE s.employee_id = ? AND s.work_date BETWEEN ? AND ?
           ORDER BY s.work_date ASC'
        );
        $st->execute([$u['employee_id'], $start, $end]);
        $schedules = $st->fetchAll();
    }

    $bkoCount = count(array_filter($schedules, static fn($s) => (int) $s['is_bko'] === 1));
    $today    = date('Y-m-d');

    require __DIR__ . '/../../includes/header.php';
    ?>
    <div class="mx-auto" style="max-width:640px">
        <div class="d-flex align-items-center justify-content-between mb-3">
            <div>
                <h2 class="h5 fw-bold mb-0">Jadwal Kerja</h2>
                <p class="text-muted small mb-0"><?= e(BULAN_ID[$month] . ' ' . $year) ?><?= $bkoCount ? " &middot; {$bkoCount} hari BKO" : '' ?></p>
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

        <?php if (!$u['employee_id']): ?>
            <div class="alert alert-warning alert-soft small">Akun Anda belum terhubung ke data karyawan. Hubungi Admin DC.</div>
        <?php elseif (!$schedules): ?>
            <div class="card-soft">
                <div class="empty-state">
                    <div class="empty-icon"><i class="bi bi-calendar-x"></i></div>
                    <h6 class="mt-3 text-dark">Belum ada jadwal</h6>
                    <p class="small mb-0">Jadwal untuk <?= e(BULAN_ID[$month] . ' ' . $year) ?> belum dipublikasikan.</p>
                </div>
            </div>
        <?php else: ?>
            <div class="d-grid gap-2">
                <?php foreach ($schedules as $s):
                    $ts      = strtotime($s['work_date']);
                    $isToday = $s['work_date'] === $today;
                    $isBko   = (int) $s['is_bko'] === 1;
                    $cls     = shift_pill_class($s['shift_name']);
                    ?>
                    <div class="card-soft p-3 <?= $isToday ? 'border-primary' : '' ?>" style="<?= $isToday ? 'border-width:2px' : '' ?>">
                        <div class="d-flex align-items-center gap-3">
                            <div class="date-box <?= $isToday ? 'is-today' : '' ?>">
                                <small><?= e(HARI_ID[(int) date('w', $ts)]) ?></small>
                                <strong><?= date('d', $ts) ?></strong>
                            </div>
                            <div class="flex-grow-1 min-w-0">
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                    <span class="shift-pill <?= $cls ?>"><?= e($s['shift_name']) ?></span>
                                    <?php if ($isToday): ?><span class="badge-soft badge-soft-info">Hari ini</span><?php endif; ?>
                                </div>
                                <?php if ($isBko): ?>
                                    <div class="mt-1">
                                        <span class="badge-bko"><i class="bi bi-arrow-left-right me-1"></i>Perbantuan di <?= e($s['assigned_name'] ?? '-') ?></span>
                                    </div>
                                <?php elseif (strcasecmp($s['shift_name'], 'Libur') !== 0): ?>
                                    <div class="small text-muted mt-1"><i class="bi bi-shop me-1"></i><?= e($s['assigned_name'] ?? '-') ?></div>
                                <?php endif; ?>
                                <?php if (!empty($s['notes'])): ?>
                                    <div class="small text-muted mt-1"><i class="bi bi-chat-left-text me-1"></i><?= e($s['notes']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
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
   TAMPILAN ADMIN DC & SPV (Matriks Mingguan / Bulanan)
   ===================================================================== */
$isAdmin = $role === 'admin_dc';
$allowedBranchIds = user_branch_ids($u);
$view    = input('view', 'week') === 'month' ? 'month' : 'week';
$month   = max(1, min(12, (int) input('month', date('n'))));
$year    = max(2020, min(2035, (int) input('year', date('Y'))));
$branch  = (int) input('branch', 0);

if (!$isAdmin && empty($allowedBranchIds)) {
    abort(403, 'Akun Anda belum terhubung ke cabang. Hubungi Admin DC.');
}
if (!$isAdmin && $branch > 0 && !in_array($branch, $allowedBranchIds, true)) {
    $branch = 0;
}

// Hitung rentang tanggal
if ($view === 'week') {
    $weekParam = (string) input('week');
    if (valid_date($weekParam)) {
        $ts = strtotime($weekParam);
    } else {
        $ts = strtotime(sprintf('%04d-%02d-%02d', $year, $month, ($year === (int) date('Y') && $month === (int) date('n')) ? (int) date('j') : 1));
    }
    // Senin pada minggu tersebut
    $dow   = (int) date('N', $ts); // 1=Sen .. 7=Min
    $start = date('Y-m-d', strtotime('-' . ($dow - 1) . ' days', $ts));
    $end   = date('Y-m-d', strtotime('+6 days', strtotime($start)));
    $month = (int) date('n', strtotime($start));
    $year  = (int) date('Y', strtotime($start));
} else {
    $start = sprintf('%04d-%02d-01', $year, $month);
    $end   = date('Y-m-t', strtotime($start));
}

$dates = [];
for ($d = strtotime($start); $d <= strtotime($end); $d = strtotime('+1 day', $d)) {
    $dates[] = date('Y-m-d', $d);
}

// Daftar cabang (seluruhnya untuk pilihan BKO, dan subset untuk filter area SPV)
$branches = $pdo->query('SELECT id, code, name FROM branches WHERE is_active = 1 ORDER BY id')->fetchAll();
$filterBranches = $isAdmin
    ? $branches
    : array_values(array_filter($branches, static fn($b) => in_array((int) $b['id'], $allowedBranchIds, true)));
$branchMap = [];
foreach ($branches as $b) {
    $branchMap[(int) $b['id']] = $b['name'];
}

// Daftar karyawan (aktif & magang)
$empSql = "SELECT e.id, e.nik, e.full_name, e.position, e.origin_branch_id, b.name AS branch_name
             FROM employees e
        LEFT JOIN branches b ON b.id = e.origin_branch_id
            WHERE e.employment_status <> 'resign'";
$empParams = [];
if ($branch > 0) {
    $empSql .= ' AND e.origin_branch_id = ?';
    $empParams[] = $branch;
} elseif (!$isAdmin) {
    $inB = implode(',', array_map('intval', $allowedBranchIds));
    $empSql .= " AND e.origin_branch_id IN ({$inB})";
}
$empSql .= ' ORDER BY b.id, e.full_name';
$stEmp = $pdo->prepare($empSql);
$stEmp->execute($empParams);
$employees = $stEmp->fetchAll();

// Ambil jadwal untuk rentang tanggal & karyawan tersebut
$grid = [];
if ($employees) {
    $empIds = array_column($employees, 'id');
    $in     = implode(',', array_fill(0, count($empIds), '?'));
    $stSch  = $pdo->prepare(
        "SELECT s.*, b.name AS assigned_name
           FROM schedules s
      LEFT JOIN branches b ON b.id = s.assigned_branch_id
          WHERE s.employee_id IN ($in) AND s.work_date BETWEEN ? AND ?"
    );
    $stSch->execute([...$empIds, $start, $end]);
    foreach ($stSch->fetchAll() as $s) {
        $grid[(int) $s['employee_id']][$s['work_date']] = $s;
    }
}

$currentRelUrl = 'modules/schedules/index.php' . query_with([]);
$today = date('Y-m-d');

require __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0"><?= $role === 'admin_cabang' ? 'Jadwal Shift Cabang' : 'Jadwal Shift &amp; Perbantuan (BKO)' ?></h2>
        <p class="text-muted small mb-0">
            <?= $view === 'week'
                ? tgl_id($start, true) . ' – ' . tgl_id($end, true)
                : BULAN_ID[$month] . ' ' . $year ?>
            &middot; <?= count($employees) ?> karyawan
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($view === 'week'): ?>
            <form method="post" action="<?= e(url('modules/schedules/save.php')) ?>" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="copy_prev_week">
                <input type="hidden" name="week_start" value="<?= e($start) ?>">
                <input type="hidden" name="branch" value="<?= (int) $branch ?>">
                <input type="hidden" name="back_url" value="<?= e($currentRelUrl) ?>">
                <button type="submit" class="btn btn-soft btn-sm rounded-pill px-3"
                        data-confirm-title="Salin jadwal minggu lalu?"
                        data-confirm="Pola jadwal minggu sebelumnya akan disalin ke minggu <?= e(tgl_id($start, true)) ?> – <?= e(tgl_id($end, true)) ?> (jadwal yang sudah ada akan diperbarui).">
                    <i class="bi bi-copy me-1"></i>Copy Minggu Lalu
                </button>
            </form>
        <?php endif; ?>
        <a href="<?= e(url('modules/schedules/longshift_report.php?month=' . $month . '&year=' . $year)) ?>" class="btn btn-soft btn-sm rounded-pill px-3">
            <i class="bi bi-clock-history me-1"></i>Laporan Longshift
        </a>
        <a href="<?= e(url('modules/schedules/bko_report.php?month=' . $month . '&year=' . $year)) ?>" class="btn btn-primary btn-sm rounded-pill px-3">
            <i class="bi bi-file-earmark-bar-graph me-1"></i>Rekap BKO
        </a>
    </div>
</div>

<div class="card-soft">
    <form class="filter-bar align-items-center" method="get">
        <div class="btn-group btn-group-sm" role="group">
            <a href="<?= e(query_with(['view' => 'week', 'week' => $start])) ?>" class="btn <?= $view === 'week' ? 'btn-primary' : 'btn-light' ?>">Mingguan</a>
            <a href="<?= e(query_with(['view' => 'month', 'week' => null, 'month' => $month, 'year' => $year])) ?>" class="btn <?= $view === 'month' ? 'btn-primary' : 'btn-light' ?>">Bulanan</a>
        </div>

        <?php if ($view === 'week'): ?>
            <div class="btn-group btn-group-sm">
                <a class="btn btn-light" href="<?= e(query_with(['view' => 'week', 'week' => date('Y-m-d', strtotime($start . ' -7 days'))])) ?>" title="Minggu sebelumnya"><i class="bi bi-chevron-left"></i></a>
                <a class="btn btn-light" href="<?= e(query_with(['view' => 'week', 'week' => date('Y-m-d')])) ?>">Minggu Ini</a>
                <a class="btn btn-light" href="<?= e(query_with(['view' => 'week', 'week' => date('Y-m-d', strtotime($start . ' +7 days'))])) ?>" title="Minggu berikutnya"><i class="bi bi-chevron-right"></i></a>
            </div>
            <input type="hidden" name="view" value="week">
            <input type="hidden" name="week" value="<?= e($start) ?>">
        <?php else: ?>
            <input type="hidden" name="view" value="month">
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
        <?php endif; ?>

        <input type="search" id="schQuickSearch" class="form-control form-control-sm rounded-pill" style="max-width:190px" placeholder="Cari karyawan...">

        <?php if ($isAdmin || count($filterBranches) > 1): ?>
            <select name="branch" class="form-select form-select-sm w-auto rounded-pill ms-md-auto" data-autosubmit>
                <option value=""><?= $isAdmin ? 'Semua cabang' : 'Semua cabang saya' ?></option>
                <?php foreach ($filterBranches as $b): ?>
                    <option value="<?= (int) $b['id'] ?>" <?= $branch === (int) $b['id'] ? 'selected' : '' ?>><?= e($b['name']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
    </form>

    <?php if (!$employees): ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="bi bi-calendar-week"></i></div>
            <p class="mt-3 mb-0">Tidak ada karyawan aktif pada cabang ini.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive schedule-matrix-wrap">
            <table class="table table-modern schedule-matrix">
                <thead>
                <tr>
                    <th class="sticky-col">Karyawan</th>
                    <?php foreach ($dates as $dt):
                        $ts = strtotime($dt);
                        $isSun = (int) date('w', $ts) === 0;
                        $isTod = $dt === $today;
                        ?>
                        <th class="text-center <?= $isTod ? 'col-today' : '' ?> <?= $isSun ? 'text-danger' : '' ?>">
                            <div style="font-size:.68rem"><?= e(HARI_ID[(int) date('w', $ts)]) ?></div>
                            <div class="fw-bold"><?= date('d', $ts) ?></div>
                        </th>
                    <?php endforeach; ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($employees as $emp): ?>
                    <tr>
                        <td class="sticky-col">
                            <div class="fw-semibold text-truncate" style="max-width:170px"><?= e($emp['full_name']) ?></div>
                            <div class="text-muted text-truncate" style="font-size:.72rem;max-width:170px"><?= e($emp['branch_name'] ?? '-') ?></div>
                        </td>
                        <?php foreach ($dates as $dt):
                            $s = $grid[(int) $emp['id']][$dt] ?? null;
                            $isTod = $dt === $today;
                            ?>
                            <td class="schedule-cell text-center <?= $isTod ? 'col-today' : '' ?>"
                                data-emp-id="<?= (int) $emp['id'] ?>"
                                data-emp-name="<?= e($emp['full_name']) ?>"
                                data-origin-branch="<?= (int) ($emp['origin_branch_id'] ?? 0) ?>"
                                data-origin-name="<?= e($emp['branch_name'] ?? '-') ?>"
                                data-date="<?= e($dt) ?>"
                                data-date-label="<?= e(tgl_id($dt, true)) ?>"
                                data-shift="<?= e($s['shift_name'] ?? '') ?>"
                                data-assigned-branch="<?= (int) ($s['assigned_branch_id'] ?? ($emp['origin_branch_id'] ?? 0)) ?>"
                                data-notes="<?= e($s['notes'] ?? '') ?>"
                                role="button" tabindex="0">
                                <?php if ($s): ?>
                                    <span class="shift-pill <?= shift_pill_class($s['shift_name']) ?>"><?= e($s['shift_name']) ?></span>
                                    <?php if ((int) $s['is_bko'] === 1): ?>
                                        <span class="badge-bko d-block mt-1 text-truncate" title="BKO: <?= e($s['assigned_name'] ?? '') ?>">BKO: <?= e($s['assigned_name'] ?? '-') ?></span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="cell-empty"><i class="bi bi-plus"></i></span>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="p-3 border-top d-flex flex-wrap gap-3 small text-muted align-items-center">
            <span><i class="bi bi-hand-index-thumb me-1"></i>Klik kotak tanggal untuk mengisi/mengubah shift.</span>
            <span class="ms-auto d-flex flex-wrap gap-2">
                <span class="shift-pill shift-pagi">Pagi</span>
                <span class="shift-pill shift-siang">Siang</span>
                <span class="shift-pill shift-middle">Middle</span>
                <span class="shift-pill shift-full">Full</span>
                <span class="shift-pill shift-longshift">Longshift (08-16)</span>
                <span class="shift-pill shift-libur">Libur</span>
                <span class="badge-bko">BKO</span>
            </span>
        </div>
    <?php endif; ?>
</div>

<!-- Modal Tambah / Edit Jadwal -->
<div class="modal fade" id="scheduleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form id="scheduleForm" class="modal-content border-0 rounded-4">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="employee_id" id="schEmpId">
            <input type="hidden" name="work_date" id="schDate">
            <div class="modal-header border-0 pb-0">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="schEmpName">Atur Jadwal</h5>
                    <small class="text-muted" id="schMeta"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label required">Pilih Shift</label>
                    <div class="d-flex flex-wrap gap-2 mb-2" id="quickShifts">
                        <?php foreach (array_keys(SHIFT_OPTIONS) as $sh): ?>
                            <button type="button" class="btn btn-sm btn-light rounded-pill px-3 quick-shift" data-shift="<?= e($sh) ?>"><?= e($sh === 'Longshift' ? 'Longshift (08–16)' : $sh) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <input type="text" class="form-control" name="shift_name" id="schShift" required maxlength="50" placeholder="Atau ketik nama shift (mis. Pagi 07:00-15:00)">
                    <div id="longshiftHint" class="alert alert-warning alert-soft py-2 px-3 small mt-2 mb-0 d-none">
                        <i class="bi bi-clock-history me-1"></i><strong>Longshift (08:00 – 16:00):</strong> Toko beroperasi 1 shift pagi–sore karena ada karyawan yang tidak masuk. Tuliskan alasannya di catatan.
                    </div>
                </div>

                <?php if ($isAdmin || $role === 'admin_cabang'): ?>
                    <div class="mb-3">
                        <label class="form-label" for="schBranch">Cabang Tugas</label>
                        <select class="form-select" name="assigned_branch_id" id="schBranch">
                            <?php foreach ($branches as $b): ?>
                                <option value="<?= (int) $b['id'] ?>"><?= e($b['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div id="bkoPreview" class="mt-2 d-none">
                            <span class="badge-bko"><i class="bi bi-arrow-left-right me-1"></i>Otomatis ditandai Perbantuan (BKO)</span>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="mb-1">
                    <label class="form-label" for="schNotes">Catatan (opsional)</label>
                    <input type="text" class="form-control" name="notes" id="schNotes" maxlength="255" placeholder="Mis. Gantikan kasir izin / Longshift 08:00-16:00">
                </div>
            </div>
            <div class="modal-footer border-0 pt-0 d-flex">
                <button type="button" class="btn btn-outline-danger rounded-pill me-auto d-none" id="schDeleteBtn"><i class="bi bi-trash me-1"></i>Hapus</button>
                <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary rounded-pill px-4" id="schSaveBtn">Simpan</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Pencarian cepat nama karyawan (tanpa reload, nyaman di mobile)
    var qInput = document.getElementById('schQuickSearch');
    if (qInput) {
        qInput.addEventListener('input', function () {
            var term = qInput.value.trim().toLowerCase();
            document.querySelectorAll('.schedule-matrix tbody tr').forEach(function (tr) {
                var name = (tr.querySelector('.sticky-col')?.textContent || '').toLowerCase();
                tr.style.display = term === '' || name.indexOf(term) !== -1 ? '' : 'none';
            });
        });
    }

    // Auto-scroll horizontal ke kolom hari ini pada layar mobile
    var wrap = document.querySelector('.schedule-matrix-wrap');
    var todayTh = wrap ? wrap.querySelector('thead th.col-today') : null;
    if (wrap && todayTh && window.innerWidth < 768) {
        var stickyW = (wrap.querySelector('.sticky-col')?.offsetWidth || 115);
        wrap.scrollLeft = Math.max(0, todayTh.offsetLeft - stickyW - 8);
    }

    var modalEl = document.getElementById('scheduleModal');
    if (!modalEl) return;
    var modal     = bootstrap.Modal.getOrCreateInstance(modalEl);
    var form      = document.getElementById('scheduleForm');
    var empIdIn   = document.getElementById('schEmpId');
    var dateIn    = document.getElementById('schDate');
    var shiftIn   = document.getElementById('schShift');
    var branchIn  = document.getElementById('schBranch');
    var notesIn   = document.getElementById('schNotes');
    var bkoPrev   = document.getElementById('bkoPreview');
    var longHint  = document.getElementById('longshiftHint');
    var delBtn    = document.getElementById('schDeleteBtn');
    var saveBtn   = document.getElementById('schSaveBtn');
    var activeCell = null;
    var originBranchId = 0;

    function shiftClass(name) {
        var l = (name || '').toLowerCase();
        if (l.indexOf('pagi') !== -1) return 'shift-pagi';
        if (l.indexOf('siang') !== -1) return 'shift-siang';
        if (l.indexOf('middle') !== -1) return 'shift-middle';
        if (l.indexOf('full') !== -1) return 'shift-full';
        if (l.indexOf('longshift') !== -1) return 'shift-longshift';
        if (l.indexOf('libur') !== -1) return 'shift-libur';
        return 'shift-other';
    }

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function updateBkoPreview() {
        if (!branchIn || !bkoPrev) return;
        var isLibur = shiftIn.value.trim().toLowerCase() === 'libur';
        var isBko = !isLibur && originBranchId > 0 && Number(branchIn.value) !== originBranchId;
        bkoPrev.classList.toggle('d-none', !isBko);
    }

    function highlightQuick(val) {
        var norm = (val || '').trim().toLowerCase();
        document.querySelectorAll('.quick-shift').forEach(function (b) {
            var active = b.dataset.shift.toLowerCase() === norm;
            b.classList.toggle('btn-primary', active);
            b.classList.toggle('btn-light', !active);
        });
        if (longHint) {
            longHint.classList.toggle('d-none', norm.indexOf('longshift') === -1);
        }
    }

    document.querySelectorAll('.quick-shift').forEach(function (btn) {
        btn.addEventListener('click', function () {
            shiftIn.value = btn.dataset.shift;
            highlightQuick(shiftIn.value);
            updateBkoPreview();
        });
    });
    shiftIn.addEventListener('input', function () { highlightQuick(shiftIn.value); updateBkoPreview(); });
    if (branchIn) branchIn.addEventListener('change', updateBkoPreview);

    document.querySelectorAll('.schedule-cell').forEach(function (cell) {
        cell.addEventListener('click', function () {
            activeCell     = cell;
            originBranchId = Number(cell.dataset.originBranch || 0);
            empIdIn.value  = cell.dataset.empId;
            dateIn.value   = cell.dataset.date;
            shiftIn.value  = cell.dataset.shift || '';
            notesIn.value  = cell.dataset.notes || '';
            if (branchIn) branchIn.value = cell.dataset.assignedBranch || originBranchId;
            document.getElementById('schEmpName').textContent = cell.dataset.empName;
            document.getElementById('schMeta').textContent = cell.dataset.dateLabel + ' · Asal: ' + cell.dataset.originName;
            delBtn.classList.toggle('d-none', !cell.dataset.shift);
            highlightQuick(shiftIn.value);
            updateBkoPreview();
            modal.show();
        });
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (!shiftIn.value.trim()) { shiftIn.focus(); return; }
        saveBtn.disabled = true;
        var fd = new FormData(form);
        fd.set('action', 'save');
        fetch('<?= e(url('modules/schedules/save.php')) ?>', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd
        }).then(function (r) { return r.json(); }).then(function (res) {
            saveBtn.disabled = false;
            if (!res.ok) { window.appToast(res.message || 'Gagal menyimpan jadwal.'); return; }
            var d = res.data;
            activeCell.dataset.shift = d.shift_name;
            activeCell.dataset.assignedBranch = d.assigned_branch_id || '';
            activeCell.dataset.notes = d.notes || '';
            var html = '<span class="shift-pill ' + shiftClass(d.shift_name) + '">' + esc(d.shift_name) + '</span>';
            if (Number(d.is_bko) === 1) {
                html += '<span class="badge-bko d-block mt-1 text-truncate" title="BKO: ' + esc(d.assigned_branch_name) + '">BKO: ' + esc(d.assigned_branch_name) + '</span>';
            }
            activeCell.innerHTML = html;
            modal.hide();
            window.appToast('Jadwal disimpan.');
        }).catch(function () {
            saveBtn.disabled = false;
            window.appToast('Terjadi kesalahan jaringan.');
        });
    });

    delBtn.addEventListener('click', function () {
        if (!activeCell) return;
        delBtn.disabled = true;
        var fd = new FormData(form);
        fd.set('action', 'delete');
        fetch('<?= e(url('modules/schedules/save.php')) ?>', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd
        }).then(function (r) { return r.json(); }).then(function (res) {
            delBtn.disabled = false;
            if (!res.ok) { window.appToast(res.message || 'Gagal menghapus.'); return; }
            activeCell.dataset.shift = '';
            activeCell.dataset.notes = '';
            activeCell.innerHTML = '<span class="cell-empty"><i class="bi bi-plus"></i></span>';
            modal.hide();
            window.appToast('Jadwal dihapus.');
        }).catch(function () {
            delBtn.disabled = false;
            window.appToast('Terjadi kesalahan jaringan.');
        });
    });
});
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
