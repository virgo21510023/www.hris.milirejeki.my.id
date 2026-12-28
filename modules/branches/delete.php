<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc');

if (!is_post()) {
    redirect('modules/branches/index.php');
}
verify_csrf();

$id = (int) input('id', 0);
$st = db()->prepare('SELECT name FROM branches WHERE id = ?');
$st->execute([$id]);
$name = $st->fetchColumn();

if ($name === false) {
    flash('danger', 'Cabang tidak ditemukan.');
    redirect('modules/branches/index.php');
}

// Jangan hapus jika masih dipakai karyawan / jadwal — sarankan nonaktifkan.
$st = db()->prepare('SELECT
    (SELECT COUNT(*) FROM employees WHERE origin_branch_id = :a) +
    (SELECT COUNT(*) FROM schedules WHERE assigned_branch_id = :b) +
    (SELECT COUNT(*) FROM users WHERE branch_id = :c)');
$st->execute([':a' => $id, ':b' => $id, ':c' => $id]);
if ((int) $st->fetchColumn() > 0) {
    flash('warning', 'Cabang "' . $name . '" masih terhubung dengan data karyawan/jadwal/akun SPV. Nonaktifkan saja melalui menu Ubah.');
    redirect('modules/branches/index.php');
}

db()->prepare('DELETE FROM branches WHERE id = ?')->execute([$id]);
write_log('audit', 'DELETE branch id=' . $id . ' name=' . $name . ' by=' . current_user()['username']);
flash('success', 'Cabang "' . $name . '" berhasil dihapus.');
redirect('modules/branches/index.php');
