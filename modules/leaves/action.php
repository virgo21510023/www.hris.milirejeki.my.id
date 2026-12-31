<?php
/**
 * Handler POST untuk persetujuan/penolakan (Admin DC & SPV) dan pembatalan (Karyawan).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_login();

if (!is_post()) {
    redirect('modules/leaves/index.php');
}
verify_csrf();

$pdo    = db();
$u      = current_user();
$role   = $u['role'];
$id     = (int) input('id', 0);
$action = (string) input('action');
$note   = (string) input('approval_note');

$st = $pdo->prepare(
    'SELECT l.*, e.full_name, e.origin_branch_id
       FROM leave_requests l
       JOIN employees e ON e.id = l.employee_id
      WHERE l.id = ?'
);
$st->execute([$id]);
$leave = $st->fetch();

if (!$leave) {
    flash('danger', 'Data pengajuan tidak ditemukan.');
    redirect('modules/leaves/index.php');
}

/* ---------- Karyawan: batalkan pengajuan sendiri yang masih menunggu ---------- */
if ($action === 'cancel') {
    if ((int) $leave['employee_id'] !== (int) ($u['employee_id'] ?? -1)) {
        abort(403, 'Anda tidak berhak membatalkan pengajuan ini.');
    }
    if ($leave['status'] !== 'menunggu') {
        flash('warning', 'Pengajuan yang sudah diproses tidak dapat dibatalkan.');
        redirect('modules/leaves/index.php');
    }
    if (!empty($leave['attachment_path'])) {
        $full = ROOT_PATH . '/' . ltrim($leave['attachment_path'], '/');
        if (is_file($full)) @unlink($full);
    }
    $pdo->prepare('DELETE FROM leave_requests WHERE id = ?')->execute([$id]);
    write_log('leave', "CANCEL id={$id} by={$u['username']}");
    flash('success', 'Pengajuan berhasil dibatalkan.');
    redirect('modules/leaves/index.php');
}

/* ---------- Admin DC & SPV: Setujui / Tolak ---------- */
if (!in_array($role, ['admin_dc', 'spv'], true)) {
    abort(403, 'Anda tidak memiliki akses untuk memproses pengajuan.');
}
if ($role === 'spv' && !user_can_access_branch((int) $leave['origin_branch_id'], $u)) {
    abort(403, 'Anda hanya dapat memproses pengajuan karyawan di area cabang Anda.');
}
if (!in_array($action, ['approve', 'reject'], true)) {
    flash('warning', 'Aksi tidak dikenal.');
    redirect('modules/leaves/index.php');
}
if ($action === 'reject' && $note === '') {
    flash('danger', 'Catatan alasan penolakan wajib diisi.');
    redirect('modules/leaves/index.php');
}
if (mb_strlen($note) > 255) {
    $note = mb_substr($note, 0, 255);
}

$newStatus = $action === 'approve' ? 'disetujui' : 'ditolak';
$pdo->prepare('UPDATE leave_requests SET status = ?, approved_by = ?, approval_note = ? WHERE id = ?')
    ->execute([$newStatus, $u['id'], $note !== '' ? $note : null, $id]);

write_log('leave', strtoupper($action) . " id={$id} emp={$leave['employee_id']} by={$u['username']} note={$note}");
flash('success', 'Pengajuan ' . $leave['full_name'] . ' berhasil ' . ($action === 'approve' ? 'disetujui.' : 'ditolak.'));
redirect('modules/leaves/index.php');
