<?php
/**
 * Cron Job Pengiriman Slip Gaji via Email (Antrean maks. 5 slip per eksekusi).
 * Jalankan via cPanel Cron Jobs setiap 1 atau 2 menit:
 *   */2 * * * * /usr/local/bin/php /home/cpaneluser/public_html/hris-milirejeki/cron/send_payroll_emails.php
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

        $subject = "Slip Gaji {$periodLabel} — " . APP_COMPANY;
        $pdfName = sprintf('Slip_Gaji_%s_%04d-%02d.pdf', preg_replace('/[^A-Za-z0-9_\-]/', '_', $row['nik']), (int) $row['period_year'], (int) $row['period_month']);
        $html = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:auto;color:#1f2937">'
            . '<div style="background:#1a73e8;color:#fff;padding:16px 20px;border-radius:12px 12px 0 0">'
            . '<h2 style="margin:0;font-size:18px">' . e(APP_COMPANY) . '</h2>'
            . '<div style="font-size:12px;opacity:.9">Slip Gaji Karyawan &middot; ' . e($periodLabel) . '</div></div>'
            . '<div style="border:1px solid #e5e7eb;border-top:0;padding:20px;border-radius:0 0 12px 12px">'
            . '<p>Halo <strong>' . e($row['full_name']) . '</strong>,</p>'
            . '<p>Terlampir adalah <strong>Slip Gaji periode ' . e($periodLabel) . '</strong> Anda dalam format PDF.</p>'
            . '<p style="background:#f3f4f6;padding:12px;border-radius:8px;font-size:13px">'
            . '<strong>Total Diterima (Take Home Pay):</strong> ' . e(rupiah($row['net_salary'])) . '</p>'
            . '<p style="font-size:12px;color:#6b7280">Dokumen ini bersifat rahasia. Jika terdapat pertanyaan atau ketidaksesuaian, silakan hubungi Admin DC / HRD.</p>'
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
