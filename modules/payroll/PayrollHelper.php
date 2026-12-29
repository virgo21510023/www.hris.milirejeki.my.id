<?php
/**
 * PayrollHelper — Terbilang Rupiah, sinkronisasi skema payroll, & generator PDF Slip Gaji A5 Landscape.
 * Desain modern korporat (Navy #0F2942, Gold #F59E0B, Emerald/Crimson panels, zebra rows).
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
        $pageW = 595.28;
        $mx    = 24.0;
        $cw    = $pageW - ($mx * 2); // 547.28

        // Latar belakang putih bersih + bingkai luar tipis
        $pdf->setFillColor(255, 255, 255);
        $pdf->rect(0, 0, $pageW, 419.53, 'F');
        $pdf->setDrawColor(226, 232, 240);
        $pdf->setLineWidth(0.6);
        $pdf->roundRect(12, 10, $pageW - 24, 399.53, 8, 'S');

        // ====== HEADER KORPORAT (Navy + Gold Accent Bar) ======
        $pdf->setFillColor(15, 41, 66); // #0F2942
        $pdf->roundRect($mx, 20, $cw, 52, 6, 'F');
        // Aksen geometris kanan lembut
        $pdf->setFillColor(23, 58, 92);
        $pdf->roundRect($mx + $cw - 178, 20, 178, 52, 6, 'F');
        $pdf->rect($mx + $cw - 178, 20, 16, 52, 'F');
        // Garis aksen emas tipis di bagian bawah header
        $pdf->setFillColor(245, 158, 11); // #F59E0B
        $pdf->rect($mx + 6, 69.5, $cw - 12, 2.5, 'F');

        // Monogram badge "MR"
        $pdf->setFillColor(245, 158, 11);
        $pdf->roundRect($mx + 12, 30, 32, 32, 5, 'F');
        $pdf->setTextColor(15, 41, 66);
        $pdf->text($mx + 28, 50.5, 'MR', 13, 'F2', 'C');

        // Identitas Perusahaan
        $pdf->setTextColor(255, 255, 255);
        $pdf->text($mx + 53, 42, 'CV. MILI REJEKI', 14.5, 'F2');
        $pdf->setTextColor(203, 213, 225);
        $pdf->text($mx + 53, 56, 'Distribution Center & Jaringan Retail · Divisi HRD & Payroll', 7.8, 'F1');

        // Judul Dokumen & Pill Periode
        $pdf->setTextColor(255, 255, 255);
        $pdf->text($mx + $cw - 14, 39, 'SLIP GAJI KARYAWAN', 11.5, 'F2', 'R');
        $pdf->setFillColor(245, 158, 11);
        $periodLabel = strtoupper(BULAN_ID[$month] . ' ' . $year);
        $pdf->roundRect($mx + $cw - 126, 46, 112, 16, 4, 'F');
        $pdf->setTextColor(15, 41, 66);
        $pdf->text($mx + $cw - 70, 56.8, $periodLabel, 8.0, 'F2', 'C');

        // ====== KARTU IDENTITAS KARYAWAN ======
        $branchDisp = !empty($detail['penempatan']) ? (string) $detail['penempatan'] : (string) ($row['branch_name'] ?: '-');
        $posDisp    = !empty($detail['jabatan']) ? (string) $detail['jabatan'] : (string) ($row['position'] ?: '-');
        $statDisp   = !empty($detail['status']) ? ucfirst(strtolower((string) $detail['status'])) : ucfirst((string) $row['employment_status']);

        $pdf->setFillColor(248, 250, 252); // #F8FAFC
        $pdf->setDrawColor(226, 232, 240);
        $pdf->setLineWidth(0.6);
        $pdf->roundRect($mx, 80, $cw, 50, 5, 'FD');

        // Pemisah tengah tipis
        $pdf->setDrawColor(226, 232, 240);
        $pdf->line(297.64, 88, 297.64, 122, 0.5);

        $infoRowsL = [
            ['NIK / ID', (string) $row['nik'], false],
            ['Nama Lengkap', (string) $row['full_name'], true],
            ['Jabatan', $posDisp, false],
        ];
        if ($isMR) {
            $hadir = (string) ($detail['kehadiran'] ?? '-');
            $izin  = (string) ($detail['izin'] ?? '0');
            $kat   = trim((string) ($detail['kategori'] ?? ''));
            $infoRowsR = [
                ['Penempatan', $branchDisp, false],
                ['Status', $statDisp . ($kat !== '' && $kat !== '-' ? " · {$kat}" : ''), false],
                ['Kehadiran', $hadir . ' hr   |   Izin: ' . ($izin !== '' ? $izin : '0') . ' hr', false],
            ];
        } else {
            $infoRowsR = [
                ['Penempatan', $branchDisp, false],
                ['Status', $statDisp, false],
                ['Tanggal Cetak', tgl_id(date('Y-m-d')), false],
            ];
        }

        $iy = 94.5;
        foreach ($infoRowsL as [$lbl, $val, $bold]) {
            $pdf->setTextColor(100, 116, 139);
            $pdf->text($mx + 12, $iy, $lbl, 7.6, 'F1');
            $pdf->setTextColor(15, 23, 42);
            $pdf->text($mx + 76, $iy, ': ' . $val, $bold ? 8.3 : 8.0, $bold ? 'F2' : 'F1');
            $iy += 13.5;
        }
        $iy = 94.5;
        foreach ($infoRowsR as [$lbl, $val, $bold]) {
            $pdf->setTextColor(100, 116, 139);
            $pdf->text(310, $iy, $lbl, 7.6, 'F1');
            $pdf->setTextColor(15, 23, 42);
            $pdf->text(372, $iy, ': ' . $val, $bold ? 8.3 : 8.0, $bold ? 'F2' : 'F1');
            $iy += 13.5;
        }

        // ====== KOMPONEN PENERIMAAN & POTONGAN ======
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
            $rowCount = max(count($incomes), count($deductions));
            $rowH     = 14.0;
            $fontSz   = 7.7;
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
            $rowCount = max(count($incomes), count($deductions));
            $rowH     = 19.5;
            $fontSz   = 8.3;
        }

        $panelTop = 140.0;
        $colW     = 267.0;
        $gap      = $cw - ($colW * 2); // 13.28
        $leftX    = $mx;
        $rightX   = $mx + $colW + $gap;
        $headH    = 21.0;
        $bodyH    = ($rowCount * $rowH) + 6.0;
        $totBarH  = 21.0;
        $totalBoxH = $headH + $bodyH + $totBarH;

        // Helper gambar 1 panel (Penerimaan / Potongan)
        $drawPanel = static function (
            float $px,
            string $title,
            array $items,
            string $totalLabel,
            array $accentRgb,
            array $headBgRgb,
            array $totBgRgb
        ) use ($pdf, $panelTop, $colW, $headH, $bodyH, $totBarH, $totalBoxH, $rowCount, $rowH, $fontSz): void {
            // Bingkai panel
            $pdf->setFillColor(255, 255, 255);
            $pdf->setDrawColor(226, 232, 240);
            $pdf->setLineWidth(0.6);
            $pdf->roundRect($px, $panelTop, $colW, $totalBoxH, 5, 'FD');

            // Header panel + strip aksen atas
            $pdf->setFillColor($headBgRgb[0], $headBgRgb[1], $headBgRgb[2]);
            $pdf->rect($px + 0.5, $panelTop + 0.5, $colW - 1, $headH, 'F');
            $pdf->setFillColor($accentRgb[0], $accentRgb[1], $accentRgb[2]);
            $pdf->rect($px + 0.5, $panelTop + 0.5, $colW - 1, 2.5, 'F');
            $pdf->setTextColor($accentRgb[0], $accentRgb[1], $accentRgb[2]);
            $pdf->text($px + 10, $panelTop + 14.5, $title, 8.1, 'F2');
            $pdf->text($px + $colW - 10, $panelTop + 14.5, 'JUMLAH', 7.0, 'F2', 'R');

            // Baris data zebra-striped
            $sum = 0.0;
            $ry  = $panelTop + $headH + 3.0;
            for ($i = 0; $i < $rowCount; $i++) {
                if ($i % 2 === 1) {
                    $pdf->setFillColor(248, 250, 252);
                    $pdf->rect($px + 1, $ry, $colW - 2, $rowH, 'F');
                }
                if (isset($items[$i])) {
                    [$lbl, $val] = $items[$i];
                    $sum += $val;
                    $ty = $ry + ($rowH * 0.68);
                    $pdf->setTextColor(51, 65, 85);
                    $pdf->text($px + 10, $ty, $lbl, $fontSz, 'F1');
                    $pdf->setTextColor($val > 0 ? 15 : 148, $val > 0 ? 23 : 163, $val > 0 ? 42 : 184);
                    $pdf->text($px + $colW - 10, $ty, $val > 0 ? rupiah($val) : 'Rp 0', $fontSz, $val > 0 ? 'F1' : 'F1', 'R');
                }
                $ry += $rowH;
            }

            // Footer Total
            $totTop = $panelTop + $headH + $bodyH;
            $pdf->setFillColor($totBgRgb[0], $totBgRgb[1], $totBgRgb[2]);
            $pdf->rect($px + 0.5, $totTop, $colW - 1, $totBarH - 0.5, 'F');
            $pdf->setDrawColor(203, 213, 225);
            $pdf->line($px + 0.5, $totTop, $px + $colW - 0.5, $totTop, 0.6);
            $pdf->setTextColor($accentRgb[0], $accentRgb[1], $accentRgb[2]);
            $pdf->text($px + 10, $totTop + 13.5, $totalLabel, 8.2, 'F2');
            $pdf->text($px + $colW - 10, $totTop + 13.5, rupiah($sum), 8.6, 'F2', 'R');
        };

        $drawPanel($leftX, 'PENERIMAAN', $incomes, 'Total Penerimaan', [4, 120, 87], [236, 253, 245], [240, 253, 244]);
        $drawPanel($rightX, 'POTONGAN', $deductions, 'Total Potongan', [185, 28, 28], [254, 242, 242], [254, 242, 242]);

        // ====== HERO BANNER: TAKE HOME PAY ======
        $net = (float) $row['net_salary'];
        $netY = $panelTop + $totalBoxH + 11.0;
        $netH = 44.0;

        $pdf->setFillColor(239, 246, 255); // #EFF6FF
        $pdf->setDrawColor(15, 41, 66);    // #0F2942
        $pdf->setLineWidth(1.0);
        $pdf->roundRect($mx, $netY, $cw, $netH, 6, 'FD');

        // Strip vertikal kiri warna emas
        $pdf->setFillColor(245, 158, 11);
        $pdf->rect($mx + 0.6, $netY + 6, 4, $netH - 12, 'F');

        $pdf->setTextColor(15, 41, 66);
        $pdf->text($mx + 14, $netY + 17.5, 'TOTAL DITERIMA (TAKE HOME PAY)', 8.5, 'F2');
        $pdf->setTextColor(71, 85, 105);
        $pdf->text($mx + 14, $netY + 32.5, 'Terbilang: ' . self::terbilang($net), 7.6, 'F3');

        $pdf->setTextColor(15, 41, 66);
        $pdf->text($mx + $cw - 14, $netY + 26.5, rupiah($net), 15.5, 'F2', 'R');

        // ====== FOOTER & OTENTISITAS ======
        $footLineY = 368.0;
        $pdf->setDrawColor(226, 232, 240);
        $pdf->setDash(2.5, 2.5);
        $pdf->line($mx, $footLineY, $mx + $cw, $footLineY, 0.6);
        $pdf->setDash(0, 0);

        $pdf->setTextColor(100, 116, 139);
        $pdf->text($mx, $footLineY + 12, 'Slip gaji ini diterbitkan secara elektronik oleh sistem HRIS CV. Mili Rejeki dan sah tanpa tanda tangan basah.', 7.1, 'F1');
        $pdf->text($mx, $footLineY + 22.5, 'Dokumen bersifat RAHASIA. Harap hubungi Divisi HRD apabila terdapat ketidaksesuaian data.', 7.1, 'F1');

        $refCode = sprintf('REF #%04d%02d-%s', $year, $month, strtoupper((string) $row['nik']));
        $pdf->setTextColor(71, 85, 105);
        $pdf->text($mx + $cw, $footLineY + 12, $refCode, 7.2, 'F2', 'R');
        $pdf->setTextColor(148, 163, 184);
        $pdf->text($mx + $cw, $footLineY + 22.5, 'Dicetak: ' . tgl_id(date('Y-m-d')), 7.0, 'F1', 'R');

        $pdf->save($fullPath);
        $pdo->prepare('UPDATE payrolls SET pdf_path = ? WHERE id = ?')->execute([$relPath, $row['id']]);
        return $relPath;
    }
}
