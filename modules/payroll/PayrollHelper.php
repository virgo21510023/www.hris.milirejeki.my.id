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
            $det = $pdo->query("SHOW COLUMNS FROM payrolls LIKE 'detail_json'")->fetch();
            if (!$det) {
                $pdo->exec("ALTER TABLE payrolls ADD COLUMN `detail_json` TEXT NULL AFTER `net_salary`");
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

        if (!empty($row['pdf_path']) && str_starts_with($row['pdf_path'], 'temp/slips/')) {
            $relPath = $row['pdf_path'];
        } else {
            $relPath = $sub . '/slip_' . bin2hex(random_bytes(8)) . '.pdf';
        }
        $fullPath = ROOT_PATH . '/' . $relPath;

        $detail = [];
        if (!empty($row['detail_json'])) {
            $decoded = json_decode((string) $row['detail_json'], true);
            if (is_array($decoded)) {
                $detail = $decoded;
            }
        }
        $isMR = ($detail['format'] ?? '') === 'mili_rejeki';

        $pdf = new SimplePDF(595.28, 419.53); // A5 Landscape

        // Kop Perusahaan
        $pdf->setFillColor(26, 115, 232);
        $pdf->rect(24, 18, 547.28, 42, 'F');
        $pdf->setTextColor(255, 255, 255);
        $pdf->text(36, 35, 'CV. MILI REJEKI', 14, 'F2');
        $pdf->text(36, 49, 'Distribution Center & Jaringan Retail · HRD Internal', 8.5, 'F1');
        $pdf->text(558, 35, 'SLIP GAJI KARYAWAN', 12, 'F2', 'R');
        $pdf->text(558, 49, 'Periode: ' . BULAN_ID[$month] . ' ' . $year, 9, 'F1', 'R');

        // Identitas Karyawan
        $pdf->setTextColor(31, 41, 55);
        $pdf->setDrawColor(226, 232, 240);
        $pdf->rect(24, 68, 547.28, 52, 'S');
        $branchDisp = !empty($detail['penempatan']) ? (string) $detail['penempatan'] : (string) ($row['branch_name'] ?: '-');
        $posDisp    = !empty($detail['jabatan']) ? (string) $detail['jabatan'] : (string) ($row['position'] ?: '-');
        $statDisp   = !empty($detail['status']) ? ucfirst(strtolower((string) $detail['status'])) : ucfirst((string) $row['employment_status']);

        $pdf->text(34, 83,  'NIK', 8.2, 'F2');       $pdf->text(90, 83,  ': ' . $row['nik'], 8.2);
        $pdf->text(34, 97,  'Nama', 8.2, 'F2');      $pdf->text(90, 97,  ': ' . $row['full_name'], 8.2, 'F2');
        $pdf->text(34, 111, 'Jabatan', 8.2, 'F2');   $pdf->text(90, 111, ': ' . $posDisp, 8.2);

        $pdf->text(318, 83,  'Penempatan', 8.2, 'F2'); $pdf->text(392, 83,  ': ' . $branchDisp, 8.2);
        if ($isMR) {
            $hadir = (string) ($detail['kehadiran'] ?? '-');
            $izin  = (string) ($detail['izin'] ?? '0');
            $kat   = (string) ($detail['kategori'] ?? '-');
            $pdf->text(318, 97,  'Status', 8.2, 'F2');      $pdf->text(392, 97,  ': ' . $statDisp . ($kat !== '' && $kat !== '-' ? " ({$kat})" : ''), 8.2);
            $pdf->text(318, 111, 'Kehadiran', 8.2, 'F2');   $pdf->text(392, 111, ': ' . $hadir . ' hr  |  Izin: ' . ($izin !== '' ? $izin : '0') . ' hr', 8.2);
        } else {
            $pdf->text(318, 97,  'Status', 8.2, 'F2');    $pdf->text(392, 97,  ': ' . $statDisp, 8.2);
            $pdf->text(318, 111, 'Tgl Cetak', 8.2, 'F2'); $pdf->text(392, 111, ': ' . tgl_id(date('Y-m-d')), 8.2);
        }

        // Susun rincian penerimaan & potongan
        if ($isMR) {
            $incomes = [
                ['Gaji Pokok (GP)', (float) ($detail['gp'] ?? $row['base_salary'])],
                ['Bonus', (float) ($detail['bonus'] ?? 0)],
                ['Insentif Pesan Antar', (float) ($detail['insentif_pesan_antar'] ?? 0)],
                [
                    'Lembur' . (!empty($detail['lembur_hari']) ? ' (' . $detail['lembur_hari'] . ' hari)' : ''),
                    (float) ($detail['lembur_nominal'] ?? 0),
                ],
                ['Transport', (float) ($detail['transport'] ?? 0)],
                ['Tunjangan Keluarga', (float) ($detail['tunjangan_keluarga'] ?? 0)],
                ['Tunjangan Admin', (float) ($detail['tunjangan_admin'] ?? 0)],
            ];
            $deductions = [
                ['Potongan BPJS', (float) ($detail['bpjs'] ?? $row['deduction_bpjs'])],
                ['Potongan Kasbon', (float) ($detail['kasbon'] ?? 0)],
            ];
            $tabungan = (float) ($detail['tabungan'] ?? 0);
            if (!empty($detail['is_resign']) && $tabungan > 0) {
                $incomes[] = ['Pengembalian Tabungan', $tabungan];
            } else {
                $deductions[] = ['Tabungan', $tabungan];
            }
            $rowStep = 13.5;
            $boxH    = 134;
            $lineY   = 258;
            $totY    = 271;
            $netBoxY = 286;
            $footY   = 350;
        } else {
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
            $rowStep = 18;
            $boxH    = 112;
            $lineY   = 240;
            $totY    = 253;
            $netBoxY = 272;
            $footY   = 342;
        }

        // Header 2 kolom: PENERIMAAN & POTONGAN
        $pdf->setFillColor(241, 245, 249);
        $pdf->rect(24, 128, 268, 19, 'FD');
        $pdf->rect(303.28, 128, 268, 19, 'FD');
        $pdf->setTextColor(26, 115, 232);
        $pdf->text(34, 140.5, 'PENERIMAAN', 8.8, 'F2');
        $pdf->setTextColor(217, 48, 37);
        $pdf->text(313.28, 140.5, 'POTONGAN', 8.8, 'F2');

        // Isi tabel
        $pdf->setTextColor(31, 41, 55);
        $pdf->rect(24, 147, 268, $boxH, 'S');
        $pdf->rect(303.28, 147, 268, $boxH, 'S');

        $y = $isMR ? 160 : 168;
        $totIn = 0.0;
        $fontSz = $isMR ? 7.8 : 8.5;
        foreach ($incomes as [$lbl, $val]) {
            $totIn += $val;
            $pdf->text(34, $y, $lbl, $fontSz);
            $pdf->text(282, $y, rupiah($val), $fontSz, 'F1', 'R');
            $y += $rowStep;
        }
        $pdf->line(32, $lineY, 284, $lineY, 0.5);
        $pdf->text(34, $totY, 'Total Penerimaan', 8.8, 'F2');
        $pdf->text(282, $totY, rupiah($totIn), 8.8, 'F2', 'R');

        $y = $isMR ? 160 : 168;
        $totDed = 0.0;
        foreach ($deductions as [$lbl, $val]) {
            $totDed += $val;
            $pdf->text(313.28, $y, $lbl, $fontSz);
            $pdf->text(561, $y, rupiah($val), $fontSz, 'F1', 'R');
            $y += $rowStep;
        }
        $pdf->line(311, $lineY, 563, $lineY, 0.5);
        $pdf->text(313.28, $totY, 'Total Potongan', 8.8, 'F2');
        $pdf->text(561, $totY, rupiah($totDed), 8.8, 'F2', 'R');

        // Kotak sorotan TOTAL DITERIMA (TAKE HOME PAY)
        $net = (float) $row['net_salary'];
        $pdf->setFillColor(232, 240, 254);
        $pdf->setDrawColor(26, 115, 232);
        $pdf->rect(24, $netBoxY, 547.28, 46, 'FD');
        $pdf->setTextColor(21, 87, 176);
        $pdf->text(36, $netBoxY + 18, 'TOTAL DITERIMA (TAKE HOME PAY)', 9.5, 'F2');
        $pdf->text(558, $netBoxY + 20, rupiah($net), 13.5, 'F2', 'R');
        $pdf->setTextColor(55, 65, 81);
        $pdf->text(36, $netBoxY + 35, 'Terbilang: ' . self::terbilang($net), 8.2, 'F1');

        // Footer catatan
        $pdf->setTextColor(107, 114, 128);
        $pdf->text(24, $footY, 'Catatan: Slip gaji ini diterbitkan secara elektronik oleh sistem HRIS CV. Mili Rejeki dan sah tanpa tanda tangan basah.', 7.5);
        $pdf->text(24, $footY + 12, 'Harap jaga kerahasiaan informasi penghasilan Anda. Hubungi HRD jika terdapat ketidaksesuaian.', 7.5);

        $pdf->save($fullPath);
        $pdo->prepare('UPDATE payrolls SET pdf_path = ? WHERE id = ?')->execute([$relPath, $row['id']]);
        return $relPath;
    }
}
