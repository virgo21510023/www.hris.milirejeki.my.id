<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_login();

$u    = current_user();
$role = $u['role'];
$pdo  = db();
$today = date('Y-m-d');

$pageTitle  = $role === 'karyawan' ? 'Beranda' : 'Dashboard';
$activeMenu = 'dashboard';

$announcements = $pdo->query(
    'SELECT title, content, created_at FROM announcements WHERE is_active = 1 ORDER BY created_at DESC LIMIT 3'
)->fetchAll();

/* =====================================================================
   ADMIN DC & SPV
   ===================================================================== */
$branchScoped = in_array($role, ['spv', 'admin_cabang'], true);
if ($role === 'admin_dc' || $branchScoped) {
    $branchIds = $branchScoped ? user_branch_ids($u) : [];
    $branchId  = $branchIds[0] ?? null;
    $scope     = $branchIds ? ' AND e.origin_branch_id IN (' . implode(',', array_map('intval', $branchIds)) . ')' : '';
    $branchName = null;
    if ($branchIds) {
        $inB = implode(',', array_map('intval', $branchIds));
        $bNames = $pdo->query("SELECT name FROM branches WHERE id IN ({$inB}) ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        if ($bNames) {
            $branchName = count($bNames) <= 3 ? implode(', ', $bNames) : (count($bNames) . ' Outlet Area');
        }
    }
    $spvNoBranch = $branchScoped && empty($branchIds);

    // Jadwal shift hari ini (khusus Admin Cabang): karyawan cabang sendiri
    $todaySchedule = [];
    if ($role === 'admin_cabang' && $branchId) {
        $stTs = $pdo->prepare(
            "SELECT e.full_name, s.shift_name, s.is_bko, ba.name AS assigned_name
               FROM employees e
          LEFT JOIN schedules s ON s.employee_id = e.id AND s.work_date = CURDATE()
          LEFT JOIN branches ba ON ba.id = s.assigned_branch_id
              WHERE e.origin_branch_id = ? AND e.employment_status <> 'resign'
           ORDER BY e.full_name"
        );
        $stTs->execute([(int) $branchId]);
        $todaySchedule = $stTs->fetchAll();
    }

    if (!$spvNoBranch) {
        $stats = [
            'branches'       => (int) $pdo->query('SELECT COUNT(*) FROM branches WHERE is_active = 1')->fetchColumn(),
            'aktif'          => (int) $pdo->query("SELECT COUNT(*) FROM employees e WHERE e.employment_status = 'aktif'" . $scope)->fetchColumn(),
            'magang'         => (int) $pdo->query("SELECT COUNT(*) FROM employees e WHERE e.employment_status = 'magang'" . $scope)->fetchColumn(),
            'sp'             => (int) $pdo->query("SELECT COUNT(*) FROM warnings w JOIN employees e ON e.id = w.employee_id WHERE w.end_date >= CURDATE() AND e.employment_status <> 'resign'" . $scope)->fetchColumn(),
            'pending_leaves' => (int) $pdo->query("SELECT COUNT(*) FROM leave_requests l JOIN employees e ON e.id = l.employee_id WHERE l.status = 'menunggu'" . $scope)->fetchColumn(),
        ];

        $pendingLeaveList = $pdo->query(
            "SELECT l.id, l.type, l.start_date, l.end_date, e.full_name, b.name AS branch_name
               FROM leave_requests l
               JOIN employees e ON e.id = l.employee_id
          LEFT JOIN branches b ON b.id = e.origin_branch_id
              WHERE l.status = 'menunggu'" . $scope . '
           ORDER BY l.created_at DESC LIMIT 6'
        )->fetchAll();

        // Ringkasan absensi bulan ini
        $attSum = ['hadir' => 0, 'terlambat' => 0, 'izin_sakit' => 0, 'alpa' => 0];
        $attRows = $pdo->query(
            "SELECT a.status, COUNT(*) c
               FROM attendances a
               JOIN employees e ON e.id = a.employee_id
              WHERE YEAR(a.work_date) = YEAR(CURDATE()) AND MONTH(a.work_date) = MONTH(CURDATE())" . $scope . '
           GROUP BY a.status'
        )->fetchAll();
        foreach ($attRows as $ar) {
            if ($ar['status'] === 'hadir') $attSum['hadir'] += (int) $ar['c'];
            elseif ($ar['status'] === 'terlambat') $attSum['terlambat'] += (int) $ar['c'];
            elseif (in_array($ar['status'], ['izin', 'sakit', 'cuti'], true)) $attSum['izin_sakit'] += (int) $ar['c'];
            elseif ($ar['status'] === 'alpa') $attSum['alpa'] += (int) $ar['c'];
        }
        // Tambahkan izin/sakit/cuti disetujui bulan ini jika belum tercatat di attendances
        $attSum['izin_sakit'] += (int) $pdo->query(
            "SELECT COUNT(*) FROM leave_requests l JOIN employees e ON e.id = l.employee_id
              WHERE l.status = 'disetujui' AND YEAR(l.start_date) = YEAR(CURDATE()) AND MONTH(l.start_date) = MONTH(CURDATE())" . $scope
        )->fetchColumn();

        // BKO hari ini (masuk ke cabang / keluar dari cabang)
        $bkoSql = 'SELECT s.shift_name, s.notes, e.full_name, bo.name AS origin_name, ba.name AS assigned_name
                     FROM schedules s
                     JOIN employees e ON e.id = s.employee_id
                LEFT JOIN branches bo ON bo.id = e.origin_branch_id
                LEFT JOIN branches ba ON ba.id = s.assigned_branch_id
                    WHERE s.work_date = CURDATE() AND s.is_bko = 1';
        if ($branchIds) {
            $inB = implode(',', array_map('intval', $branchIds));
            $bkoSql .= " AND (s.assigned_branch_id IN ({$inB}) OR e.origin_branch_id IN ({$inB}))";
        }
        $bkoToday = $pdo->query($bkoSql . ' ORDER BY e.full_name LIMIT 8')->fetchAll();

        $birthdays = $pdo->query(
            "SELECT e.id, e.full_name, e.birth_date, b.name AS branch_name
               FROM employees e LEFT JOIN branches b ON b.id = e.origin_branch_id
              WHERE e.birth_date IS NOT NULL AND MONTH(e.birth_date) = MONTH(CURDATE())
                AND e.employment_status <> 'resign'" . $scope . '
           ORDER BY DAY(e.birth_date), e.full_name LIMIT 15'
        )->fetchAll();

        $contracts = $role === 'admin_cabang' ? [] : $pdo->query(
            "SELECT e.id, e.full_name, e.contract_end_date, e.employment_status, b.name AS branch_name,
                    DATEDIFF(e.contract_end_date, CURDATE()) AS days_left
               FROM employees e LEFT JOIN branches b ON b.id = e.origin_branch_id
              WHERE e.contract_end_date IS NOT NULL
                AND e.contract_end_date BETWEEN CURDATE() AND (CURDATE() + INTERVAL 30 DAY)
                AND e.employment_status <> 'resign'" . $scope . '
           ORDER BY e.contract_end_date LIMIT 15'
        )->fetchAll();
    }

    require __DIR__ . '/../../includes/header.php';
    ?>
    <div class="d-flex flex-wrap align-items-end justify-content-between gap-2 mb-3">
        <div>
            <h2 class="h4 fw-bold mb-1">Halo, <?= e(explode(' ', $u['name'])[0]) ?> 👋</h2>
            <p class="text-muted mb-0 small">
                <?= e(tgl_id($today)) ?>
                <?php if ($branchName): ?> &middot; Cabang <strong><?= e($branchName) ?></strong><?php endif; ?>
            </p>
        </div>
        <?php if ($role === 'admin_dc'): ?>
            <div class="d-flex flex-wrap gap-2">
                <a href="<?= e(url('modules/attendances/import.php')) ?>" class="btn btn-primary btn-sm rounded-pill px-3"><i class="bi bi-upload me-1"></i>Import File Absen</a>
                <a href="<?= e(url('modules/employees/form.php')) ?>" class="btn btn-soft btn-sm rounded-pill px-3"><i class="bi bi-person-plus me-1"></i>Karyawan</a>
                <a href="<?= e(url('modules/branches/form.php')) ?>" class="btn btn-light btn-sm rounded-pill px-3"><i class="bi bi-plus-lg me-1"></i>Cabang</a>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($spvNoBranch): ?>
        <div class="card-soft"><div class="empty-state">
            <div class="empty-icon"><i class="bi bi-shop"></i></div>
            <h6 class="mt-3 text-dark">Cabang belum ditetapkan</h6>
            <p class="small mb-0">Akun Anda belum terhubung ke cabang. Hubungi Admin DC.</p>
        </div></div>
    <?php else: ?>

    <div class="row g-3 mb-3">
        <?php
        $cards = [
            ['Cabang Aktif', $stats['branches'], 'bi-shop', 'bg-blue', $role === 'admin_dc'],
            ['Karyawan Aktif', $stats['aktif'], 'bi-people', 'bg-green', true],
            ['Karyawan Magang', $stats['magang'], 'bi-mortarboard', 'bg-purple', true],
            ['SP Berjalan', $stats['sp'], 'bi-exclamation-triangle', 'bg-red', true],
            ['Ulang Tahun Bulan Ini', count($birthdays), 'bi-gift', 'bg-amber', $branchScoped],
        ];
        foreach ($cards as [$label, $value, $icon, $bg, $show]):
            if (!$show) continue; ?>
            <div class="col-6 col-xl-3">
                <div class="card-soft stat-card">
                    <div class="stat-icon <?= $bg ?>"><i class="bi <?= $icon ?>"></i></div>
                    <div>
                        <div class="stat-value"><?= number_format($value, 0, ',', '.') ?></div>
                        <div class="stat-label"><?= e($label) ?></div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card-soft mb-3">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <span><i class="bi bi-fingerprint me-1 text-primary"></i> Ringkasan Absensi Bulan <?= e(BULAN_ID[(int) date('n')]) ?></span>
            <a href="<?= e(url('modules/attendances/index.php')) ?>" class="small fw-normal">Lihat rekap &rarr;</a>
        </div>
        <div class="card-body py-3">
            <div class="row g-2 text-center">
                <div class="col-3"><div class="p-2 rounded-3 bg-green"><div class="h5 fw-bold mb-0"><?= number_format($attSum['hadir']) ?></div><div style="font-size:.72rem">Hadir</div></div></div>
                <div class="col-3"><div class="p-2 rounded-3 bg-amber"><div class="h5 fw-bold mb-0"><?= number_format($attSum['terlambat']) ?></div><div style="font-size:.72rem">Terlambat</div></div></div>
                <div class="col-3"><div class="p-2 rounded-3 bg-blue"><div class="h5 fw-bold mb-0"><?= number_format($attSum['izin_sakit']) ?></div><div style="font-size:.72rem">Izin/Sakit</div></div></div>
                <div class="col-3"><div class="p-2 rounded-3 bg-red"><div class="h5 fw-bold mb-0"><?= number_format($attSum['alpa']) ?></div><div style="font-size:.72rem">Alpa</div></div></div>
            </div>
        </div>
    </div>

    <?php if ($role === 'admin_cabang'): ?>
    <div class="card-soft mb-3">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <span><i class="bi bi-calendar-check me-1 text-primary"></i> Jadwal Hari Ini</span>
            <a href="<?= e(url('modules/schedules/index.php')) ?>" class="small fw-normal">Atur jadwal &rarr;</a>
        </div>
        <?php if (!$todaySchedule): ?>
            <div class="empty-state"><p class="small mb-0">Belum ada karyawan di cabang ini.</p></div>
        <?php else: ?>
            <ul class="list-soft">
                <?php foreach ($todaySchedule as $ts): ?>
                    <li>
                        <span class="avatar avatar-sm"><?= e(initials($ts['full_name'])) ?></span>
                        <div class="flex-grow-1 min-w-0">
                            <div class="fw-semibold text-truncate"><?= e($ts['full_name']) ?></div>
                            <?php if (!empty($ts['is_bko'])): ?><div class="small text-muted">BKO: <?= e($ts['assigned_name'] ?? '-') ?></div><?php endif; ?>
                        </div>
                        <?php if ($ts['shift_name']): ?>
                            <span class="badge-soft badge-soft-info"><?= e($ts['shift_name']) ?></span>
                        <?php else: ?>
                            <span class="badge-soft badge-soft-secondary">Belum dijadwalkan</span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="row g-3">
        <div class="col-lg-6">
            <div class="card-soft h-100">
                <div class="card-header d-flex align-items-center gap-2">
                    <span class="stat-icon bg-amber" style="width:32px;height:32px;font-size:1rem;border-radius:10px"><i class="bi bi-gift"></i></span>
                    Ulang Tahun Bulan <?= e(BULAN_ID[(int) date('n')]) ?>
                    <span class="badge-soft badge-soft-warning ms-auto"><?= count($birthdays) ?></span>
                </div>
                <?php if (!$birthdays): ?>
                    <div class="empty-state"><div class="empty-icon"><i class="bi bi-balloon"></i></div><p class="small mt-2 mb-0">Tidak ada yang berulang tahun bulan ini.</p></div>
                <?php else: ?>
                    <ul class="list-soft">
                        <?php foreach ($birthdays as $b):
                            $isToday = date('m-d', strtotime($b['birth_date'])) === date('m-d');
                            $age = (int) date('Y') - (int) date('Y', strtotime($b['birth_date'])); ?>
                            <li>
                                <span class="avatar avatar-sm"><?= e(initials($b['full_name'])) ?></span>
                                <div class="flex-grow-1 min-w-0">
                                    <div class="fw-semibold text-truncate"><?= e($b['full_name']) ?></div>
                                    <div class="small text-muted"><?= e($b['branch_name'] ?? '-') ?></div>
                                </div>
                                <div class="text-end">
                                    <?php if ($isToday): ?><span class="badge-soft badge-soft-warning">🎉 Hari ini</span>
                                    <?php else: ?><div class="small fw-semibold"><?= e(date('j', strtotime($b['birth_date']))) ?> <?= e(substr(BULAN_ID[(int) date('n')], 0, 3)) ?></div><?php endif; ?>
                                    <div class="small text-muted"><?= $age ?> th</div>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($role !== 'admin_cabang'): ?>
        <div class="col-lg-6">
            <div class="card-soft h-100">
                <div class="card-header d-flex align-items-center gap-2">
                    <span class="stat-icon bg-red" style="width:32px;height:32px;font-size:1rem;border-radius:10px"><i class="bi bi-hourglass-split"></i></span>
                    Kontrak Berakhir &le; 30 Hari
                    <span class="badge-soft badge-soft-danger ms-auto"><?= count($contracts) ?></span>
                </div>
                <?php if (!$contracts): ?>
                    <div class="empty-state"><div class="empty-icon"><i class="bi bi-check2-circle"></i></div><p class="small mt-2 mb-0">Tidak ada kontrak yang segera berakhir.</p></div>
                <?php else: ?>
                    <ul class="list-soft">
                        <?php foreach ($contracts as $c):
                            $d = (int) $c['days_left'];
                            $cls = $d <= 7 ? 'danger' : ($d <= 14 ? 'warning' : 'info'); ?>
                            <li>
                                <span class="avatar avatar-sm"><?= e(initials($c['full_name'])) ?></span>
                                <div class="flex-grow-1 min-w-0">
                                    <div class="fw-semibold text-truncate">
                                        <?php if ($role === 'admin_dc'): ?><a class="text-reset" href="<?= e(url('modules/employees/form.php?id=' . $c['id'])) ?>"><?= e($c['full_name']) ?></a>
                                        <?php else: ?><?= e($c['full_name']) ?><?php endif; ?>
                                    </div>
                                    <div class="small text-muted"><?= e($c['branch_name'] ?? '-') ?> &middot; <?= e(tgl_id($c['contract_end_date'], true)) ?></div>
                                </div>
                                <span class="badge-soft badge-soft-<?= $cls ?>"><?= $d === 0 ? 'Hari ini' : $d . ' hari' ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="col-lg-6">
            <div class="card-soft h-100">
                <div class="card-header d-flex align-items-center gap-2">
                    <span class="stat-icon bg-amber" style="width:32px;height:32px;font-size:1rem;border-radius:10px"><i class="bi bi-envelope-paper"></i></span>
                    Pengajuan Izin Menunggu
                    <span class="badge-soft badge-soft-warning ms-auto"><?= (int) $stats['pending_leaves'] ?></span>
                </div>
                <?php if (!$pendingLeaveList): ?>
                    <div class="empty-state"><div class="empty-icon"><i class="bi bi-check2-circle"></i></div><p class="small mt-2 mb-0">Tidak ada pengajuan izin yang menunggu persetujuan.</p></div>
                <?php else: ?>
                    <ul class="list-soft">
                        <?php foreach ($pendingLeaveList as $lv): ?>
                            <li>
                                <span class="avatar avatar-sm"><?= e(initials($lv['full_name'])) ?></span>
                                <div class="flex-grow-1 min-w-0">
                                    <div class="fw-semibold text-truncate"><?= e($lv['full_name']) ?></div>
                                    <div class="small text-muted"><?= e($lv['branch_name'] ?? '-') ?> &middot; <?= e(tgl_id($lv['start_date'], true)) ?><?= $lv['end_date'] !== $lv['start_date'] ? ' – ' . e(tgl_id($lv['end_date'], true)) : '' ?></div>
                                </div>
                                <a href="<?= e(url('modules/leaves/index.php?status=menunggu')) ?>" class="badge-soft badge-soft-warning text-capitalize"><?= e($lv['type']) ?></a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="p-2 px-3 border-top text-end">
                        <a href="<?= e(url('modules/leaves/index.php?status=menunggu')) ?>" class="small fw-semibold"><?= $role === 'admin_cabang' ? 'Lihat semua' : 'Proses semua' ?> &rarr;</a>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card-soft h-100">
                <div class="card-header d-flex align-items-center gap-2">
                    <span class="stat-icon bg-blue" style="width:32px;height:32px;font-size:1rem;border-radius:10px"><i class="bi bi-arrow-left-right"></i></span>
                    Karyawan Perbantuan (BKO) Hari Ini
                    <a href="<?= e(url('modules/schedules/bko_report.php')) ?>" class="small fw-normal ms-auto">Rekap &rarr;</a>
                </div>
                <?php if (!$bkoToday): ?>
                    <div class="empty-state"><div class="empty-icon"><i class="bi bi-arrow-left-right"></i></div><p class="small mt-2 mb-0">Tidak ada jadwal perbantuan hari ini.</p></div>
                <?php else: ?>
                    <ul class="list-soft">
                        <?php foreach ($bkoToday as $s): ?>
                            <li>
                                <span class="avatar avatar-sm"><?= e(initials($s['full_name'])) ?></span>
                                <div class="flex-grow-1 min-w-0">
                                    <div class="fw-semibold text-truncate"><?= e($s['full_name']) ?></div>
                                    <div class="small text-muted text-truncate"><?= e($s['origin_name'] ?? '-') ?> <i class="bi bi-arrow-right"></i> <strong><?= e($s['assigned_name'] ?? '-') ?></strong></div>
                                </div>
                                <span class="badge-soft badge-soft-info"><?= e($s['shift_name']) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card-soft h-100">
                <div class="card-header d-flex align-items-center gap-2">
                    <span class="stat-icon bg-gray" style="width:32px;height:32px;font-size:1rem;border-radius:10px"><i class="bi bi-megaphone"></i></span>
                    Pengumuman
                </div>
                <?php if (!$announcements): ?>
                    <div class="empty-state"><p class="small mb-0">Belum ada pengumuman.</p></div>
                <?php else: ?>
                    <ul class="list-soft">
                        <?php foreach ($announcements as $a): ?>
                            <li class="d-block">
                                <div class="fw-semibold"><?= e($a['title']) ?></div>
                                <div class="small text-muted"><?= nl2br(e($a['content'])) ?></div>
                                <div class="text-muted mt-1" style="font-size:.72rem"><?= e(tgl_id($a['created_at'])) ?></div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <?php
    require __DIR__ . '/../../includes/footer.php';
    exit;
}

/* =====================================================================
   KARYAWAN (mobile-first)
   ===================================================================== */
$emp = null;
$todaySchedule = null;
$activeSp = null;
if ($u['employee_id']) {
    $st = $pdo->prepare(
        'SELECT e.*, b.name AS branch_name FROM employees e
      LEFT JOIN branches b ON b.id = e.origin_branch_id WHERE e.id = ?'
    );
    $st->execute([$u['employee_id']]);
    $emp = $st->fetch() ?: null;

    $st = $pdo->prepare(
        'SELECT s.*, b.name AS assigned_name FROM schedules s
      LEFT JOIN branches b ON b.id = s.assigned_branch_id
          WHERE s.employee_id = ? AND s.work_date = CURDATE() LIMIT 1'
    );
    $st->execute([$u['employee_id']]);
    $todaySchedule = $st->fetch() ?: null;

    $st = $pdo->prepare('SELECT level, end_date FROM warnings WHERE employee_id = ? AND end_date >= CURDATE() ORDER BY end_date DESC LIMIT 1');
    $st->execute([$u['employee_id']]);
    $activeSp = $st->fetch() ?: null;
}

require __DIR__ . '/../../includes/header.php';
?>
<div class="mx-auto" style="max-width:640px">
    <div class="profile-hero mb-3">
        <div class="d-flex align-items-center gap-3 position-relative" style="z-index:1">
            <span class="avatar avatar-lg"><?= e(initials($emp['full_name'] ?? $u['name'])) ?></span>
            <div class="min-w-0">
                <div class="small opacity-75">Selamat datang,</div>
                <div class="h5 fw-bold mb-0 text-truncate"><?= e($emp['full_name'] ?? $u['name']) ?></div>
                <div class="small opacity-75"><?= e($emp['position'] ?? 'Karyawan') ?> &middot; <?= e($emp['branch_name'] ?? '-') ?></div>
            </div>
        </div>
        <?php if ($emp): ?>
        <div class="row g-2 mt-3 position-relative small" style="z-index:1">
            <div class="col-4"><div class="opacity-75">NIK</div><div class="fw-semibold text-truncate"><?= e($emp['nik']) ?></div></div>
            <div class="col-4"><div class="opacity-75">Bergabung</div><div class="fw-semibold"><?= e(tgl_id($emp['join_date'], true)) ?></div></div>
            <div class="col-4"><div class="opacity-75">Status</div><div class="fw-semibold text-capitalize"><?= e($emp['employment_status']) ?></div></div>
        </div>
        <?php endif; ?>
    </div>

    <?php if (!$emp): ?>
        <div class="alert alert-warning alert-soft small"><i class="bi bi-info-circle me-1"></i>Akun Anda belum terhubung ke data karyawan. Hubungi Admin DC.</div>
    <?php endif; ?>

    <?php if ($activeSp): ?>
        <div class="alert alert-danger alert-soft small d-flex align-items-center gap-2">
            <i class="bi bi-exclamation-triangle-fill"></i>
            <div>Anda memiliki <strong><?= e($activeSp['level']) ?></strong> yang berlaku hingga <?= e(tgl_id($activeSp['end_date'])) ?>.</div>
        </div>
    <?php endif; ?>

    <div class="card-soft p-3 mb-3 d-flex align-items-center gap-3">
        <div class="stat-icon bg-blue"><i class="bi bi-calendar-check"></i></div>
        <div class="flex-grow-1">
            <div class="small text-muted">Jadwal kerja hari ini &middot; <?= e(tgl_id($today, true)) ?></div>
            <?php if ($todaySchedule): ?>
                <div class="fw-semibold"><?= e($todaySchedule['shift_name']) ?> &middot; <?= e($todaySchedule['assigned_name'] ?? '-') ?></div>
                <?php if ((int) $todaySchedule['is_bko'] === 1): ?>
                    <span class="badge-bko mt-1"><i class="bi bi-arrow-left-right me-1"></i>Perbantuan di <?= e($todaySchedule['assigned_name'] ?? '-') ?></span>
                <?php endif; ?>
                <?php if (!empty($todaySchedule['notes'])): ?>
                    <div class="small text-muted mt-1"><?= e($todaySchedule['notes']) ?></div>
                <?php endif; ?>
            <?php else: ?>
                <div class="fw-semibold text-muted">Belum ada jadwal</div>
            <?php endif; ?>
        </div>
        <a href="<?= e(url('modules/schedules/index.php')) ?>" class="btn btn-soft btn-sm rounded-pill px-3">Lihat</a>
    </div>

    <?php if ($emp): ?>
        <a href="<?= e(url('modules/leaves/create.php')) ?>" class="btn btn-primary w-100 rounded-pill py-2 mb-3 fw-semibold">
            <i class="bi bi-plus-lg me-1"></i>Ajukan Izin / Sakit / Cuti
        </a>
    <?php endif; ?>

    <div class="row g-2 mb-3">
        <?php foreach ([
            ['Jadwal', 'bi-calendar-week', 'bg-blue', url('modules/schedules/index.php'), false],
            ['Izin & Cuti', 'bi-envelope-paper', 'bg-green', url('modules/leaves/index.php'), false],
            ['Riwayat Absen', 'bi-fingerprint', 'bg-purple', url('modules/attendances/index.php'), false],
            ['Slip Gaji', 'bi-receipt', 'bg-amber', url('modules/payroll/index.php'), false],
        ] as [$label, $icon, $bg, $href, $isSoon]): ?>
            <div class="col-3">
                <a href="<?= e($href) ?>" class="menu-tile<?= $isSoon ? ' soon' : '' ?>"<?= $isSoon ? ' data-soon="' . e($label) . '"' : '' ?>>
                    <span class="stat-icon <?= $bg ?>"><i class="bi <?= $icon ?>"></i></span>
                    <span><?= e($label) ?></span>
                </a>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card-soft">
        <div class="card-header"><i class="bi bi-megaphone me-1 text-primary"></i> Pengumuman</div>
        <?php if (!$announcements): ?>
            <div class="empty-state"><p class="small mb-0">Belum ada pengumuman.</p></div>
        <?php else: ?>
            <ul class="list-soft">
                <?php foreach ($announcements as $a): ?>
                    <li class="d-block">
                        <div class="fw-semibold"><?= e($a['title']) ?></div>
                        <div class="small text-muted"><?= nl2br(e($a['content'])) ?></div>
                        <div class="text-muted mt-1" style="font-size:.72rem"><?= e(tgl_id($a['created_at'])) ?></div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
