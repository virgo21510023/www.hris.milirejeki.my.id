<?php
/**
 * PayrollHelper — Terbilang Rupiah, sinkronisasi skema payroll, & generator PDF Slip Gaji A5 Landscape.
 */

declare(strict_types=1);

if (!defined('HRIS_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../../libs/SimplePDF.php';

final class PayrollHelper
{
    public static function ensureSchema(PDO $pdo): void
    {
        static $checked = false;
        if ($checked) return;
        $checked = true;
        try {
            $col = $pdo->query("SHOW COLUMNS FROM payroll_periods LIKE 'status'")->fetch();
            if ($col && !str_contains((string) $col['Type'], 'sending')) {
                $pdo->exec("ALTER TABLE payroll_periods MODIFY `status` ENUM('draft','locked','sending','sent') NOT NULL DEFAULT 'draft'");
            }
        } catch (Throwable) {
        }
    }

    /** Konversi angka ke teks terbilang bahasa Indonesia. */
    public static function terbilang(float|int $angka): string
    {
        $n = (int) abs(round($angka));
        if ($n === 0) return 'Nol Rupiah';
        $words = ['', 'Satu', 'Dua', 'Tiga', 'Empat', 'Lima', 'Enam', 'Tujuh', 'Delapan', 'Sembilan', 'Sepuluh', 'Sebelas'];

        $conv = static function (int $v) use (&$conv, $words): string {
            if ($v < 12) return $words[$v];
            if ($v < 20) return $conv($v - 10) . ' Belas';
            if ($v < 100) return trim($conv(intdiv($v, 10)) . ' Puluh ' . $conv($v % 10));
            if ($v < 200) return trim('Seratus ' . $conv($v - 100));
            if ($v < 1000) return trim($conv(intdiv($v, 100)) . ' Ratus ' . $conv($v % 100));
            if ($v < 2000) return trim('Seribu ' . $conv($v - 1000));
            if ($v < 1000000) return trim($conv(intdiv($v, 1000)) . ' Ribu ' . $conv($v % 1000));
            if ($v < 1000000000) return trim($conv(intdiv($v, 1000000)) . ' Juta ' . $conv($v % 1000000));
            return trim($conv(intdiv($v, 1000000000)) . ' Miliar ' . $conv($v % 1000000000));
        };
        return ($angka < 0 ? 'Minus ' : '') . trim(preg_replace('/\s+/', ' ', $conv($n))) . ' Rupiah';
    }

    /** Generate PDF Slip Gaji A5 Landscape ke temp/slips/{Y}-{m}/ dan kembalikan path relatif. */
    public static function generateSlipPdf(PDO $pdo, array $row): string
    {
        $year  = (int) $row['period_year'];
        $month = (int) $row['period_month'];
        $sub   = sprintf('temp/slips/%04d-%02d', $year, $month);
        $dir   = ROOT_PATH . '/' . $sub;
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        // Gunakan nama file yang sudah ada atau buat nama acak aman
        if (!empty($row['pdf_path']) && str_starts_with($row['pdf_path'], 'temp/slips/')) {
            $relPath = $row['pdf_path'];
        } else {
            $relPath = $sub . '/slip_' . bin2hex(random_bytes(8)) . '.pdf';
        }
        $fullPath = ROOT_PATH . '/' . $relPath;

        $pdf = new SimplePDF(595.28, 419.53); // A5 Landscape

        // Kop Perusahaan
        $pdf->setFillColor(26, 115, 232);
        $pdf->rect(24, 20, 547.28, 44, 'F');
        $pdf->setTextColor(255, 255, 255);
        $pdf->text(36, 38, 'CV. MILI REJEKI', 14, 'F2');
        $pdf->text(36, 53, 'Distribution Center & Jaringan Retail · HRD Internal', 8.5, 'F1');
        $pdf->text(558, 38, 'SLIP GAJI KARYAWAN', 12, 'F2', 'R');
        $pdf->text(558, 53, 'Periode: ' . BULAN_ID[$month] . ' ' . $year, 9, 'F1', 'R');

        // Identitas Karyawan
        $pdf->setTextColor(31, 41, 55);
        $pdf->setDrawColor(226, 232, 240);
        $pdf->rect(24, 72, 547.28, 52, 'S');
        $pdf->text(34, 88,  'NIK', 8.5, 'F2');           $pdf->text(95, 88,  ': ' . $row['nik'], 8.5);
        $pdf->text(34, 102, 'Nama', 8.5, 'F2');          $pdf->text(95, 102, ': ' . $row['full_name'], 8.5, 'F2');
        $pdf->text(34, 116, 'Jabatan', 8.5, 'F2');       $pdf->text(95, 116, ': ' . ($row['position'] ?: '-'), 8.5);
        $pdf->text(320, 88,  'Cabang Asal', 8.5, 'F2');  $pdf->text(390, 88,  ': ' . ($row['branch_name'] ?: '-'), 8.5);
        $pdf->text(320, 102, 'Status', 8.5, 'F2');       $pdf->text(390, 102, ': ' . ucfirst($row['employment_status']), 8.5);
        $pdf->text(320, 116, 'Tgl Cetak', 8.5, 'F2');    $pdf->text(390, 116, ': ' . tgl_id(date('Y-m-d')), 8.5);

        // Header 2 kolom: PENERIMAAN & POTONGAN
        $pdf->setFillColor(241, 245, 249);
        $pdf->rect(24, 134, 268, 20, 'FD');
        $pdf->rect(303.28, 134, 268, 20, 'FD');
        $pdf->setTextColor(26, 115, 232);
        $pdf->text(34, 147, 'PENERIMAAN', 9, 'F2');
        $pdf->setTextColor(217, 48, 37);
        $pdf->text(313.28, 147, 'POTONGAN', 9, 'F2');

        // Isi tabel
        $pdf->setTextColor(31, 41, 55);
        $pdf->rect(24, 154, 268, 108, 'S');
        $pdf->rect(303.28, 154, 268, 108, 'S');

        $incomes = [
            ['Gaji Pokok', (float) $row['base_salary']],
            ['Tunjangan', (float) $row['allowance']],
            ['Lembur / Bonus', (float) $row['overtime']],
            ['Insentif Perbantuan (BKO)', (float) $row['bko_incentive']],
        ];
        $deductions = [
            ['Potongan Terlambat', (float) $row['deduction_late']],
            ['Potongan Kasbon / Pinjaman', (float) $row['deduction_loan']],
            ['Potongan BPJS / Lainnya', (float) $row['deduction_bpjs']],
        ];

        $y = 172;
        $totIn = 0.0;
        foreach ($incomes as [$lbl, $val]) {
            $totIn += $val;
            $pdf->text(34, $y, $lbl, 8.5);
            $pdf->text(282, $y, rupiah($val), 8.5, 'F1', 'R');
            $y += 18;
        }
        $pdf->line(32, 242, 284, 242, 0.5);
        $pdf->text(34, 255, 'Total Penerimaan', 9, 'F2');
        $pdf->text(282, 255, rupiah($totIn), 9, 'F2', 'R');

        $y = 172;
        $totDed = 0.0;
        foreach ($deductions as [$lbl, $val]) {
            $totDed += $val;
            $pdf->text(313.28, $y, $lbl, 8.5);
            $pdf->text(561, $y, rupiah($val), 8.5, 'F1', 'R');
            $y += 18;
        }
        $pdf->line(311, 242, 563, 242, 0.5);
        $pdf->text(313.28, 255, 'Total Potongan', 9, 'F2');
        $pdf->text(561, 255, rupiah($totDed), 9, 'F2', 'R');

        // Kotak sorotan TOTAL DITERIMA (TAKE HOME PAY)
        $net = (float) $row['net_salary'];
        $pdf->setFillColor(232, 240, 254);
        $pdf->setDrawColor(26, 115, 232);
        $pdf->rect(24, 274, 547.28, 48, 'FD');
        $pdf->setTextColor(21, 87, 176);
        $pdf->text(36, 293, 'TOTAL DITERIMA (TAKE HOME PAY)', 10, 'F2');
        $pdf->text(558, 295, rupiah($net), 14, 'F2', 'R');
        $pdf->setTextColor(55, 65, 81);
        $pdf->text(36, 312, 'Terbilang: ' . self::terbilang($net), 8.5, 'F1');

        // Footer catatan
        $pdf->setTextColor(107, 114, 128);
        $pdf->text(24, 344, 'Catatan: Slip gaji ini diterbitkan secara elektronik oleh sistem HRIS CV. Mili Rejeki dan sah tanpa tanda tangan basah.', 7.5);
        $pdf->text(24, 356, 'Harap jaga kerahasiaan informasi penghasilan Anda. Hubungi HRD jika terdapat ketidaksesuaian.', 7.5);

        $pdf->save($fullPath);
        $pdo->prepare('UPDATE payrolls SET pdf_path = ? WHERE id = ?')->execute([$relPath, $row['id']]);
        return $relPath;
    }
}
