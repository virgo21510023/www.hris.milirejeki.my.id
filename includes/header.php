<?php
/**
 * Layout header: sidebar (desktop) + offcanvas (mobile) + bottom nav (karyawan).
 * Variabel opsional sebelum include: $pageTitle (string), $activeMenu (string)
 */
if (!defined('HRIS_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

$pageTitle  = $pageTitle  ?? 'Dashboard';
$activeMenu = $activeMenu ?? '';
$u    = current_user();
$role = $u['role'] ?? '';

// Hitung pengajuan izin berstatus 'menunggu' untuk badge notifikasi Admin DC & SPV
$pendingLeaves = 0;
if ($role === 'admin_dc') {
    $pendingLeaves = (int) db()->query("SELECT COUNT(*) FROM leave_requests WHERE status = 'menunggu'")->fetchColumn();
} elseif (in_array($role, ['spv', 'admin_cabang'], true) && !empty($u['branch_id'])) {
    $stP = db()->prepare("SELECT COUNT(*) FROM leave_requests l JOIN employees e ON e.id = l.employee_id WHERE l.status = 'menunggu' AND e.origin_branch_id = ?");
    $stP->execute([(int) $u['branch_id']]);
    $pendingLeaves = (int) $stP->fetchColumn();
}

// Definisi menu per role. 'soon' = placeholder fase berikutnya.
$menus = [];
if ($role === 'admin_dc') {
    $menus = [
        ['section' => 'Utama'],
        ['key' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'bi-grid-1x2', 'href' => 'modules/dashboard/index.php'],
        ['section' => 'Master Data'],
        ['key' => 'branches', 'label' => 'Cabang', 'icon' => 'bi-shop', 'href' => 'modules/branches/index.php'],
        ['key' => 'employees', 'label' => 'Karyawan', 'icon' => 'bi-people', 'href' => 'modules/employees/index.php'],
        ['key' => 'users', 'label' => 'Manajemen User', 'icon' => 'bi-person-lock', 'href' => 'modules/users/index.php'],
        ['section' => 'Operasional'],
        ['key' => 'schedules', 'label' => 'Jadwal & BKO', 'icon' => 'bi-calendar-week', 'href' => 'modules/schedules/index.php'],
        ['key' => 'bko_report', 'label' => 'Laporan BKO', 'icon' => 'bi-file-earmark-bar-graph', 'href' => 'modules/schedules/bko_report.php'],
        ['key' => 'longshift_report', 'label' => 'Laporan Longshift', 'icon' => 'bi-clock-history', 'href' => 'modules/schedules/longshift_report.php'],
        ['key' => 'leaves', 'label' => 'Izin & Cuti', 'icon' => 'bi-envelope-paper', 'href' => 'modules/leaves/index.php', 'badge' => $pendingLeaves],
        ['key' => 'attendance', 'label' => 'Rekap Absensi', 'icon' => 'bi-fingerprint', 'href' => 'modules/attendances/index.php'],
        ['key' => 'payroll', 'label' => 'Penggajian', 'icon' => 'bi-wallet2', 'href' => 'modules/payroll/index.php'],
        ['key' => 'warnings', 'label' => 'Surat Peringatan', 'icon' => 'bi-exclamation-triangle', 'href' => 'modules/warnings/index.php'],
        ['key' => 'announcements', 'label' => 'Pengumuman', 'icon' => 'bi-megaphone', 'href' => 'modules/announcements/index.php'],
    ];
    if (can_access_dev()) {
        $menus[] = ['section' => 'Sistem'];
        $menus[] = ['key' => 'developer', 'label' => 'Developer Options', 'icon' => 'bi-code-slash', 'href' => 'modules/developer/developer.php', 'dev' => true];
    }
} elseif ($role === 'spv') {
    $menus = [
        ['section' => 'Utama'],
        ['key' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'bi-grid-1x2', 'href' => 'modules/dashboard/index.php'],
        ['key' => 'employees', 'label' => 'Karyawan Cabang', 'icon' => 'bi-people', 'href' => 'modules/employees/index.php'],
        ['section' => 'Operasional'],
        ['key' => 'schedules', 'label' => 'Jadwal & BKO', 'icon' => 'bi-calendar-week', 'href' => 'modules/schedules/index.php'],
        ['key' => 'bko_report', 'label' => 'Laporan BKO', 'icon' => 'bi-file-earmark-bar-graph', 'href' => 'modules/schedules/bko_report.php'],
        ['key' => 'longshift_report', 'label' => 'Laporan Longshift', 'icon' => 'bi-clock-history', 'href' => 'modules/schedules/longshift_report.php'],
        ['key' => 'leaves', 'label' => 'Persetujuan Izin', 'icon' => 'bi-envelope-check', 'href' => 'modules/leaves/index.php', 'badge' => $pendingLeaves],
        ['key' => 'attendance', 'label' => 'Rekap Absensi', 'icon' => 'bi-fingerprint', 'href' => 'modules/attendances/index.php'],
        ['key' => 'warnings', 'label' => 'Surat Peringatan', 'icon' => 'bi-exclamation-triangle', 'href' => 'modules/warnings/index.php'],
    ];
} elseif ($role === 'admin_cabang') {
    $menus = [
        ['section' => 'Utama'],
        ['key' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'bi-grid-1x2', 'href' => 'modules/dashboard/index.php'],
        ['section' => 'Operasional Cabang'],
        ['key' => 'schedules', 'label' => 'Jadwal Cabang', 'icon' => 'bi-calendar-week', 'href' => 'modules/schedules/index.php'],
        ['key' => 'bko_report', 'label' => 'Laporan BKO', 'icon' => 'bi-file-earmark-bar-graph', 'href' => 'modules/schedules/bko_report.php'],
        ['key' => 'longshift_report', 'label' => 'Laporan Longshift', 'icon' => 'bi-clock-history', 'href' => 'modules/schedules/longshift_report.php'],
        ['key' => 'attendance', 'label' => 'Rekap Absensi Cabang', 'icon' => 'bi-fingerprint', 'href' => 'modules/attendances/index.php'],
        ['key' => 'leaves', 'label' => 'Riwayat Izin', 'icon' => 'bi-envelope-paper', 'href' => 'modules/leaves/index.php', 'badge' => $pendingLeaves],
    ];
    if (!empty($u['employee_id'])) {
        $menus[] = ['section' => 'Menu Pribadi'];
        $menus[] = ['key' => 'leave_create', 'label' => 'Ajukan Izin Saya', 'icon' => 'bi-plus-circle', 'href' => 'modules/leaves/create.php'];
        $menus[] = ['key' => 'payroll', 'label' => 'Slip Gaji Saya', 'icon' => 'bi-receipt', 'href' => 'modules/payroll/index.php'];
    }
} else {
    $menus = [
        ['key' => 'dashboard', 'label' => 'Beranda', 'icon' => 'bi-house', 'href' => 'modules/dashboard/index.php'],
        ['key' => 'schedules', 'label' => 'Jadwal Saya', 'icon' => 'bi-calendar-week', 'href' => 'modules/schedules/index.php'],
        ['key' => 'attendance', 'label' => 'Riwayat Absensi', 'icon' => 'bi-fingerprint', 'href' => 'modules/attendances/index.php'],
        ['key' => 'leaves', 'label' => 'Pengajuan Izin', 'icon' => 'bi-envelope-paper', 'href' => 'modules/leaves/index.php'],
        ['key' => 'payroll', 'label' => 'Slip Gaji', 'icon' => 'bi-receipt', 'href' => 'modules/payroll/index.php'],
    ];
}

if (!function_exists('render_menu')) {
function render_menu(array $menus, string $active): void
{
    foreach ($menus as $m) {
        if (isset($m['section'])) {
            echo '<div class="nav-section">' . e($m['section']) . '</div>';
            continue;
        }
        $isActive = $m['key'] === $active ? ' active' : '';
        if (!empty($m['soon'])) {
            echo '<a class="nav-link disabled-soon" href="#" tabindex="-1" aria-disabled="true">'
                . '<i class="bi ' . e($m['icon']) . '"></i><span>' . e($m['label']) . '</span>'
                . '<small class="soon-pill">' . e($m['soon']) . '</small></a>';
            continue;
        }
        $dev = !empty($m['dev']) ? ' nav-dev' : '';
        $badge = !empty($m['badge']) ? '<span class="badge rounded-pill bg-danger ms-auto">' . (int) $m['badge'] . '</span>' : '';
        echo '<a class="nav-link' . $isActive . $dev . '" href="' . e(url($m['href'])) . '">'
            . '<i class="bi ' . e($m['icon']) . '"></i><span>' . e($m['label']) . '</span>' . $badge . '</a>';
    }
}
}
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#ffffff">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="HRIS MR">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="app-base" content="<?= e(url('')) ?>">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($pageTitle) ?> &middot; <?= e(APP_NAME) ?></title>
    <?= theme_boot_script() ?>
    <link rel="manifest" href="<?= e(url('manifest.json')) ?>">
    <link rel="apple-touch-icon" href="<?= e(asset('img/icon-192.png')) ?>">
    <link rel="preconnect" href="https://cdn.jsdelivr.net">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="<?= e(asset('css/app.css')) ?>" rel="stylesheet">
</head>
<body class="role-<?= e($role) ?>">

<!-- Sidebar desktop -->
<aside class="app-sidebar d-none d-lg-flex">
    <a href="<?= e(url('modules/dashboard/index.php')) ?>" class="brand">
        <span class="brand-logo">MR</span>
        <span class="brand-text"><strong>Mili Rejeki</strong><small>HRIS Internal</small></span>
    </a>
    <nav class="nav flex-column app-nav">
        <?php render_menu($menus, $activeMenu); ?>
    </nav>
    <div class="sidebar-footer">
        <?php if (can_access_dev()): ?>
            <span class="badge-soft badge-soft-warning w-100 text-center mb-2"><i class="bi bi-bug"></i> DEV_MODE aktif</span>
        <?php endif; ?>
        <small class="text-muted">v<?= e(APP_VERSION) ?></small>
    </div>
</aside>

<!-- Offcanvas mobile -->
<div class="offcanvas offcanvas-start app-offcanvas" tabindex="-1" id="mobileNav">
    <div class="offcanvas-header">
        <div class="brand">
            <span class="brand-logo">MR</span>
            <span class="brand-text"><strong>Mili Rejeki</strong><small>HRIS Internal</small></span>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Tutup"></button>
    </div>
    <div class="offcanvas-body">
        <nav class="nav flex-column app-nav"><?php render_menu($menus, $activeMenu); ?></nav>
    </div>
</div>

<div class="app-main">
    <header class="app-topbar">
        <button class="btn btn-icon d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#mobileNav" aria-label="Menu">
            <i class="bi bi-list"></i>
        </button>
        <h1 class="topbar-title"><?= e($pageTitle) ?></h1>
        <div class="ms-auto dropdown">
            <button class="btn user-chip dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
                <span class="avatar avatar-sm"><?= e(initials($u['name'] ?? '?')) ?></span>
                <span class="d-none d-sm-inline text-start lh-sm">
                    <span class="d-block fw-semibold small"><?= e($u['name'] ?? '') ?></span>
                    <span class="d-block text-muted" style="font-size:.72rem"><?= e(role_label($role)) ?></span>
                </span>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0 rounded-4 p-2" style="min-width: 240px;">
                <li><span class="dropdown-item-text small text-muted">Masuk sebagai <strong>@<?= e($u['username'] ?? '') ?></strong></span></li>
                <li><hr class="dropdown-divider"></li>
                <li class="px-2 py-1">
                    <div class="small text-muted fw-semibold mb-1" style="font-size:.72rem;letter-spacing:.02em">TAMPILAN</div>
                    <div class="theme-switcher" role="group" aria-label="Pilih tema tampilan">
                        <button type="button" class="theme-opt" data-theme-set="system" title="Ikuti pengaturan perangkat">
                            <i class="bi bi-circle-half"></i><span>Sistem</span>
                        </button>
                        <button type="button" class="theme-opt" data-theme-set="light" title="Mode Terang">
                            <i class="bi bi-sun"></i><span>Terang</span>
                        </button>
                        <button type="button" class="theme-opt" data-theme-set="dark" title="Mode Gelap">
                            <i class="bi bi-moon-stars"></i><span>Gelap</span>
                        </button>
                    </div>
                </li>
                <li><hr class="dropdown-divider"></li>
                <li class="px-2 py-1">
                    <div class="d-flex align-items-center justify-content-between">
                        <span class="small"><i class="bi bi-bell me-2"></i>Notifikasi Pengumuman</span>
                        <div class="form-check form-switch mb-0">
                            <input class="form-check-input" type="checkbox" role="switch" id="pushNotifToggle" disabled>
                        </div>
                    </div>
                    <div id="pushNotifStatus" class="text-muted" style="font-size:.7rem;padding-left:1.5rem">Memeriksa dukungan...</div>
                </li>
                <li id="pwaInstallItem" class="d-none">
                    <button type="button" class="dropdown-item rounded-3 text-primary" id="pwaInstallBtn">
                        <i class="bi bi-phone-flip me-2"></i>Install Aplikasi (Home Screen)
                    </button>
                </li>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item rounded-3" href="<?= e(url('modules/auth/account.php')) ?>"><i class="bi bi-person-gear me-2"></i>Ubah Username &amp; Password</a></li>
                <?php if ($role === 'admin_dc'): ?>
                    <?php $devOn = is_dev_mode_enabled(); ?>
                    <li>
                        <form method="post" action="<?= e(url('modules/developer/toggle.php')) ?>" class="m-0">
                            <?= csrf_field() ?>
                            <input type="hidden" name="enable" value="<?= $devOn ? '0' : '1' ?>">
                            <button type="submit" class="dropdown-item rounded-3 d-flex align-items-center justify-content-between">
                                <span><i class="bi bi-code-slash me-2"></i>Mode Developer</span>
                                <span class="badge-soft <?= $devOn ? 'badge-soft-warning' : 'badge-soft-secondary' ?>" style="font-size:.68rem"><?= $devOn ? 'ON' : 'OFF' ?></span>
                            </button>
                        </form>
                    </li>
                <?php endif; ?>
                <li><a class="dropdown-item rounded-3 text-danger" href="<?= e(url('modules/auth/logout.php')) ?>"><i class="bi bi-box-arrow-right me-2"></i>Keluar</a></li>
            </ul>
        </div>
    </header>

    <main class="app-content">
        <?php foreach (flash_messages() as $f): ?>
            <div class="alert alert-<?= e($f['type']) ?> alert-dismissible fade show alert-soft" role="alert">
                <?= e($f['message']) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
            </div>
        <?php endforeach; ?>
