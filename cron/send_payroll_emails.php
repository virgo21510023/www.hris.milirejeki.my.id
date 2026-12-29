<?php
/**
 * Cron Job Pengiriman Slip Gaji via Email (Antrean maks. 5 slip per eksekusi).
 * Jalankan via cPanel Cron Jobs setiap 1 atau 2 menit:
 *   (contoh: setiap 2 menit) /usr/local/bin/php /home/cpaneluser/public_html/cron/send_payroll_emails.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../modules/payroll/PayrollHelper.php';
require_once __DIR__ . '/../libs/SimpleSMTP.php';

$pdo = db();
PayrollHelper::ensureSchema($pdo);

// Ambil maksimal 5 slip berstatus 'pending' dari periode yang sedang 'sending'
$st = $pdo->query(
    "SELECT p.*, pp.period_month, pp.period_year,
            e.nik, e.full_name, e.email, e.position, e.employment_status, b.name AS branch_name
       FROM payrolls p
       JOIN payroll_periods pp ON pp.id = p.period_id
       JOIN employees e ON e.id = p.employee_id
  LEFT JOIN branches b ON b.id = e.origin_branch_id
      WHERE pp.status = 'sending'
        AND p.email_status = 'pending'
        AND e.email IS NOT NULL AND e.email <> ''
   ORDER BY p.id ASC
      LIMIT 5"
);
$batch = $st->fetchAll();

if (!$batch) {
    // Tandai periode 'sending' yang sudah tidak punya antrean pending sebagai 'sent'
    $pdo->exec(
        "UPDATE payroll_periods pp
            SET pp.status = 'sent'
          WHERE pp.status = 'sending'
            AND NOT EXISTS (
                SELECT 1 FROM payrolls p JOIN employees e ON e.id = p.employee_id
                 WHERE p.period_id = pp.id AND p.email_status = 'pending'
                   AND e.email IS NOT NULL AND e.email <> ''
            )"
    );
    echo "[" . date('Y-m-d H:i:s') . "] Tidak ada antrean slip gaji.\n";
    exit(0);
}

$sentCount = 0;
$failCount = 0;

foreach ($batch as $row) {
    $periodLabel = BULAN_ID[(int) $row['period_month']] . ' ' . $row['period_year'];
    try {
        // Pastikan PDF slip tersedia
        $relPath  = $row['pdf_path'];
        $fullPath = $relPath ? ROOT_PATH . '/' . ltrim($relPath, '/') : '';
        if (!$relPath || !is_file($fullPath)) {
            $relPath  = PayrollHelper::generateSlipPdf($pdo, $row);
            $fullPath = ROOT_PATH . '/' . $relPath;
        }

        $portalUrl = BASE_URL !== '' ? BASE_URL : 'https://www.hris.milirejeki.my.id';
        $subject = "Slip Gaji {$periodLabel} — " . APP_COMPANY;
        $pdfName = sprintf('Slip_Gaji_%s_%04d-%02d.pdf', preg_replace('/[^A-Za-z0-9_\-]/', '_', $row['nik']), (int) $row['period_year'], (int) $row['period_month']);
        $html = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:auto;color:#1f2937">'
            . '<div style="background:#0f2942;color:#fff;padding:18px 22px;border-radius:12px 12px 0 0;border-bottom:3px solid #f59e0b">'
            . '<h2 style="margin:0;font-size:18px;letter-spacing:.3px">' . e(APP_COMPANY) . '</h2>'
            . '<div style="font-size:12px;color:#cbd5e1;margin-top:2px">Slip Gaji Karyawan &middot; ' . e($periodLabel) . '</div></div>'
            . '<div style="border:1px solid #e5e7eb;border-top:0;padding:22px;border-radius:0 0 12px 12px;background:#ffffff">'
            . '<p style="margin-top:0">Halo <strong>' . e($row['full_name']) . '</strong>,</p>'
            . '<p>Terlampir adalah <strong>Slip Gaji periode ' . e($periodLabel) . '</strong> Anda dalam format PDF.</p>'
            . '<div style="background:#eff6ff;border-left:4px solid #f59e0b;padding:12px 14px;border-radius:6px;font-size:14px;margin:16px 0">'
            . '<span style="color:#475569;font-size:12px;display:block">Total Diterima (Take Home Pay)</span>'
            . '<strong style="color:#0f2942;font-size:17px">' . e(rupiah($row['net_salary'])) . '</strong></div>'
            . '<div style="background:#f8fafc;border:1px solid #e2e8f0;padding:14px;border-radius:8px;font-size:13px;margin:16px 0">'
            . '<strong>Arsip Slip Gaji Bulan Sebelumnya</strong><br>'
            . 'Slip gaji periode bulan-bulan sebelumnya juga dapat Anda lihat dan unduh kapan saja melalui website HRIS internal:<br>'
            . '<a href="' . e($portalUrl) . '/modules/payroll/index.php" style="display:inline-block;margin-top:10px;background:#0f2942;color:#fff;text-decoration:none;padding:8px 16px;border-radius:999px;font-size:12px;font-weight:bold">Buka Portal HRIS &rarr;</a>'
            . '<div style="margin-top:6px;font-size:11px;color:#64748b">' . e($portalUrl) . '</div>'
            . '</div>'
            . '<p style="font-size:11px;color:#6b7280;margin-bottom:0">Dokumen ini bersifat <strong>RAHASIA</strong>. Jika terdapat pertanyaan atau ketidaksesuaian data, silakan hubungi Admin DC / HRD.</p>'
            . '</div></div>';

        if (MAIL_MODE === 'log') {
            write_log('email_simulasi', sprintf(
                'SIMULASI SENT to=%s name="%s" period="%s" thp="%s" pdf=%s',
                $row['email'], $row['full_name'], $periodLabel, rupiah($row['net_salary']), $relPath
            ));
        } else {
            SimpleSMTP::send($row['email'], $row['full_name'], $subject, $html, $fullPath, $pdfName);
            write_log('email_smtp', "SENT to={$row['email']} payroll_id={$row['id']} period={$periodLabel}");
        }

        $pdo->prepare("UPDATE payrolls SET email_status = 'sent', sent_at = NOW() WHERE id = ?")->execute([$row['id']]);
        $sentCount++;
    } catch (Throwable $e) {
        $pdo->prepare("UPDATE payrolls SET email_status = 'failed' WHERE id = ?")->execute([$row['id']]);
        write_log('email_error', "FAILED payroll_id={$row['id']} to={$row['email']} err=" . $e->getMessage());
        $failCount++;
    }
}

echo "[" . date('Y-m-d H:i:s') . "] Selesai: {$sentCount} terkirim, {$failCount} gagal (MAIL_MODE=" . MAIL_MODE . ").\n";
