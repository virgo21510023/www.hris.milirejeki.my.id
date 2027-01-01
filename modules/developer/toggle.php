<?php
/**
 * Toggle Mode Developer dinamis (khusus Admin DC, wajib POST + CSRF).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc');

if (!is_post()) {
    redirect('modules/dashboard/index.php');
}
verify_csrf();

$me = current_user();
$enable = (string) input('enable', '0') === '1';

if (defined('DEV_MODE') && DEV_MODE === true && !$enable) {
    flash('warning', 'DEV_MODE saat ini dikunci aktif (true) di config/config.php. Ubah ke false di config jika ingin mematikannya permanen.');
    redirect('modules/developer/developer.php');
}

set_dev_mode_enabled($enable);
write_log('developer', 'DEV_MODE ' . ($enable ? 'ENABLED' : 'DISABLED') . ' by=@' . ($me['username'] ?? 'unknown'));

if ($enable) {
    flash('success', 'Mode Developer diaktifkan. Segera matikan kembali setelah selesai troubleshooting.');
    redirect('modules/developer/developer.php');
}

flash('info', 'Mode Developer berhasil dinonaktifkan.');
redirect('modules/dashboard/index.php');
