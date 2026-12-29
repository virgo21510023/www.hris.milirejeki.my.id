<?php
/**
 * Download / Preview PDF Slip Gaji dengan validasi session login (hanya Admin DC atau pemilik slip).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_login();
require_once __DIR__ . '/PayrollHelper.php';

$pdo = db();
$u   = current_user();
$id  = (int) input('id', 0);

$st = $pdo->prepare(
    'SELECT p.*, pp.period_month, pp.period_year, pp.status AS period_status,
            e.nik, e.full_name, e.position, e.employment_status, b.name AS branch_name
       FROM payrolls p
       JOIN payroll_periods pp ON pp.id = p.period_id
       JOIN employees e ON e.id = p.employee_id
  LEFT JOIN branches b ON b.id = e.origin_branch_id
      WHERE p.id = ?'
);
$st->execute([$id]);
$row = $st->fetch();

if (!$row) {
    abort(404, 'Slip gaji tidak ditemukan.');
}

// Validasi hak akses: hanya Admin DC atau karyawan pemilik slip (dan periode sudah dipublikasikan)
$isAdmin = $u['role'] === 'admin_dc';
if (!$isAdmin && (int) $row['employee_id'] !== (int) ($u['employee_id'] ?? -1)) {
    abort(403, 'Anda tidak berhak mengakses slip gaji ini.');
}
if (!$isAdmin && !in_array($row['period_status'], ['locked', 'sending', 'sent'], true)) {
    abort(403, 'Slip gaji periode ini belum diterbitkan oleh HRD.');
}

$relPath   = $row['pdf_path'];
$fullPath  = $relPath ? ROOT_PATH . '/' . ltrim($relPath, '/') : '';
$forceRegen = $isAdmin && input('regen') === '1';
if ($forceRegen || !$relPath || !is_file($fullPath)) {
    $relPath  = PayrollHelper::generateSlipPdf($pdo, $row);
    $fullPath = ROOT_PATH . '/' . $relPath;
}

$dlName = sprintf('Slip_Gaji_%s_%04d-%02d.pdf', preg_replace('/[^A-Za-z0-9_\-]/', '_', $row['nik']), (int) $row['period_year'], (int) $row['period_month']);
$disp   = input('download') === '1' ? 'attachment' : 'inline';

header('Content-Type: application/pdf');
header('Content-Disposition: ' . $disp . '; filename="' . $dlName . '"');
header('Content-Length: ' . filesize($fullPath));
header('Cache-Control: private, no-store');
readfile($fullPath);
exit;
