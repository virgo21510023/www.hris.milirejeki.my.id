<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc');

if (!is_post()) {
    redirect('modules/employees/index.php');
}
verify_csrf();

$pdo = db();
$id = (int) input('id', 0);
$st = $pdo->prepare('SELECT full_name, nik FROM employees WHERE id = ?');
$st->execute([$id]);
$emp = $st->fetch();

if (!$emp) {
    flash('danger', 'Karyawan tidak ditemukan.');
    redirect('modules/employees/index.php');
}

try {
    $pdo->beginTransaction();
    // Hapus akun login non-admin yang terhubung, lalu data karyawan (jadwal, absensi, slip ikut terhapus via FK CASCADE)
    $pdo->prepare("DELETE FROM users WHERE employee_id = ? AND role <> 'admin_dc'")->execute([$id]);
    $pdo->prepare('DELETE FROM employees WHERE id = ?')->execute([$id]);
    $pdo->commit();
} catch (Throwable $ex) {
    $pdo->rollBack();
    error_log('[employees.delete] ' . $ex->getMessage());
    flash('danger', 'Gagal menghapus karyawan.');
    redirect('modules/employees/index.php');
}

write_log('audit', 'DELETE employee id=' . $id . ' nik=' . $emp['nik'] . ' by=' . current_user()['username']);
flash('success', 'Karyawan "' . $emp['full_name'] . '" berhasil dihapus.');
redirect('modules/employees/index.php');
