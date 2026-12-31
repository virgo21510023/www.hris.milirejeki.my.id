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

// Ambil maksimal 15 slip berstatus 'pending' dari periode yang sedang 'sending'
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
      LIMIT 15"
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

        $portalUrl   = BASE_URL !== '' ? BASE_URL : 'https://www.hris.milirejeki.my.id';
        $branchLabel = !empty($row['branch_name']) ? (string) $row['branch_name'] : '-';
        $subject     = "Slip Gaji {$periodLabel} — " . APP_COMPANY;
        $pdfName     = sprintf('Slip_Gaji_%s_%04d-%02d.pdf', preg_replace('/[^A-Za-z0-9_\-]/', '_', $row['nik']), (int) $row['period_year'], (int) $row['period_month']);
        $html = '<!doctype html><html lang="id"><body style="margin:0;padding:0;background:#f3f5f9;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Arial,sans-serif;color:#1f2937">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f3f5f9;padding:24px 12px">'
            . '<tr><td align="center">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:580px;background:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #e2e8f0">'
            // Header Korporat Navy + Emas
            . '<tr><td style="background:#0f2942;padding:22px 26px;border-bottom:4px solid #f59e0b">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>'
            . '<td width="46" valign="middle"><div style="width:38px;height:38px;line-height:38px;text-align:center;border-radius:9px;background:#f59e0b;color:#0f2942;font-weight:800;font-size:15px">MR</div></td>'
            . '<td valign="middle"><div style="color:#ffffff;font-size:18px;font-weight:700;letter-spacing:.3px">' . e(APP_COMPANY) . '</div>'
            . '<div style="color:#cbd5e1;font-size:12px;margin-top:2px">Slip Gaji Karyawan &middot; ' . e($periodLabel) . '</div></td>'
            . '</tr></table></td></tr>'
            // Body Utama
            . '<tr><td style="padding:26px">'
            . '<p style="margin:0 0 12px;font-size:15px">Halo <strong>' . e($row['full_name']) . '</strong>,</p>'
            . '<p style="margin:0 0 18px;font-size:14px;line-height:1.6;color:#374151">Terima kasih atas dedikasi dan kerja keras Anda bersama <strong>' . e(APP_COMPANY) . '</strong>. Terlampir pada email ini adalah <strong>Slip Gaji periode ' . e($periodLabel) . '</strong> Anda dalam format PDF.</p>'
            // Ringkasan Identitas
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;margin-bottom:16px;font-size:12.5px">'
            . '<tr>'
            . '<td style="padding:10px 14px;border-right:1px solid #e2e8f0" width="33%"><span style="color:#64748b;display:block;font-size:11px">NIK / ID</span><strong style="color:#0f2942">' . e($row['nik']) . '</strong></td>'
            . '<td style="padding:10px 14px;border-right:1px solid #e2e8f0" width="34%"><span style="color:#64748b;display:block;font-size:11px">Penempatan</span><strong style="color:#0f2942">' . e($branchLabel) . '</strong></td>'
            . '<td style="padding:10px 14px" width="33%"><span style="color:#64748b;display:block;font-size:11px">Periode</span><strong style="color:#0f2942">' . e($periodLabel) . '</strong></td>'
            . '</tr></table>'
            // Hero Take Home Pay
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#eff6ff;border:1px solid #bfdbfe;border-left:4px solid #f59e0b;border-radius:8px;margin-bottom:22px">'
            . '<tr><td style="padding:14px 16px">'
            . '<div style="font-size:11.5px;color:#475569;text-transform:uppercase;letter-spacing:.4px">Total Diterima (Take Home Pay)</div>'
            . '<div style="font-size:21px;font-weight:800;color:#0f2942;margin-top:3px">' . e(rupiah($row['net_salary'])) . '</div>'
            . '<div style="font-size:11.5px;color:#64748b;margin-top:3px">Rincian lengkap penerimaan &amp; potongan dapat dilihat pada lampiran PDF.</div>'
            . '</td></tr></table>'
            // Info & Tips Portal HRIS
            . '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:18px;margin-bottom:18px">'
            . '<div style="font-size:14px;font-weight:700;color:#0f2942;margin-bottom:8px">Akses Portal HRIS CV. Mili Rejeki</div>'
            . '<p style="margin:0 0 10px;font-size:13px;line-height:1.55;color:#475569">Sekarang Anda dapat memantau informasi kepegawaian langsung dari HP atau komputer melalui portal HRIS internal:</p>'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:12.5px;line-height:1.55;color:#334155">'
            . '<tr><td valign="top" width="18" style="padding:2px 0">&#8226;</td><td style="padding:2px 0"><strong>Jadwal Kerja &amp; BKO:</strong> Cek shift harian dan penugasan cabang terbaru di menu <em>Jadwal Saya</em>.</td></tr>'
            . '<tr><td valign="top" width="18" style="padding:2px 0">&#8226;</td><td style="padding:2px 0"><strong>Arsip Slip Gaji Sebelumnya:</strong> Lihat &amp; unduh kembali slip gaji bulan-bulan lalu kapan saja di menu <em>Slip Gaji</em>.</td></tr>'
            . '<tr><td valign="top" width="18" style="padding:2px 0">&#8226;</td><td style="padding:2px 0"><strong>Pengajuan Izin, Sakit &amp; Cuti:</strong> Ajukan izin dan unggah bukti langsung melalui menu <em>Pengajuan Izin</em>.</td></tr>'
            . '</table>'
            . '<div style="margin-top:14px">'
            . '<a href="' . e($portalUrl) . '/modules/auth/login.php" style="display:inline-block;background:#0f2942;color:#ffffff;text-decoration:none;padding:10px 20px;border-radius:999px;font-size:13px;font-weight:600">Buka Portal HRIS &rarr;</a>'
            . '</div>'
            . '<div style="margin-top:12px;padding-top:10px;border-top:1px dashed #cbd5e1;font-size:11.5px;line-height:1.55;color:#64748b">'
            . '<strong>Tips Login:</strong> Gunakan username (NIK: <strong>' . e($row['nik']) . '</strong>) &amp; password awal Anda (tanggal lahir format <code>DDMMYYYY</code> jika belum diubah). Setelah masuk, disarankan mengganti password melalui menu profil kanan atas &rarr; <em>Ubah Username &amp; Password</em>. Jika belum memiliki akun atau lupa password, silakan hubungi Admin DC / HRD.'
            . '</div></div>'
            // Catatan Kerahasiaan
            . '<p style="margin:0;font-size:11.5px;line-height:1.55;color:#6b7280">Dokumen ini bersifat <strong>RAHASIA</strong> dan hanya ditujukan kepada penerima yang bersangkutan. Apabila terdapat pertanyaan atau ketidaksesuaian data, silakan hubungi Admin DC / Divisi HRD.</p>'
            . '</td></tr>'
            // Footer
            . '<tr><td style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:14px 26px;text-align:center;font-size:11px;color:#94a3b8">'
            . '&copy; ' . date('Y') . ' ' . e(APP_COMPANY) . ' &middot; Email ini dikirim otomatis oleh sistem HRIS<br>'
            . '<a href="' . e($portalUrl) . '" style="color:#64748b;text-decoration:none">' . e($portalUrl) . '</a>'
            . '</td></tr>'
            . '</table></td></tr></table></body></html>';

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
