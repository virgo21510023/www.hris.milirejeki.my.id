<?php
declare(strict_types=1);

require_once __DIR__ . '/SimpleXLSReader.php';
require_once __DIR__ . '/../libs/SimpleXLSXReader.php';

/**
 * Helper untuk mengimpor hasil mesin absensi (.xls, .xlsx, .csv, atau .zip berisi banyak file cabang).
 */
final class AttendanceImportHelper
{
    /**
     * Parse 1 file atau 1 arsip .zip menjadi daftar record siap preview/simpan.
     * Mengembalikan:
     * [
     *   'files' => [ ['name' => ..., 'records' => int, 'error' => ?string], ... ],
     *   'records' => [ ['raw_name' => ..., 'dept' => ..., 'att_date' => 'YYYY-MM-DD', 'clock_in' => 'HH:MM:SS', 'clock_out' => ?string, 'scan_count' => int, 'source_file' => ...], ... ],
     * ]
     */
    public static function parseUpload(string $tmpPath, string $origName): array
    {
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $filesSummary = [];
        $allRecords = [];

        if ($ext === 'zip') {
            if (!class_exists('ZipArchive')) {
                throw new RuntimeException('Ekstensi ZipArchive tidak tersedia di server.');
            }
            $zip = new ZipArchive();
            if ($zip->open($tmpPath) !== true) {
                throw new RuntimeException('Gagal membuka file ZIP.');
            }
            $tempDir = sys_get_temp_dir() . '/hris_att_' . bin2hex(random_bytes(6));
            @mkdir($tempDir, 0755, true);

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if (!$entryName || str_ends_with($entryName, '/')) {
                    continue;
                }
                $base = basename($entryName);
                if (str_starts_with($base, '.') || str_starts_with($base, '__MACOSX')) {
                    continue;
                }
                $eExt = strtolower(pathinfo($base, PATHINFO_EXTENSION));
                if (!in_array($eExt, ['xls', 'xlsx', 'csv'], true)) {
                    continue;
                }
                $dest = $tempDir . '/' . $i . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $base);
                $stream = $zip->getStream($entryName);
                if ($stream) {
                    file_put_contents($dest, stream_get_contents($stream));
                    fclose($stream);
                    try {
                        $recs = self::parseSingleFile($dest, $base);
                        $filesSummary[] = ['name' => $base, 'records' => count($recs), 'error' => null];
                        array_push($allRecords, ...$recs);
                    } catch (Throwable $e) {
                        $filesSummary[] = ['name' => $base, 'records' => 0, 'error' => $e->getMessage()];
                    }
                    @unlink($dest);
                }
            }
            $zip->close();
            @rmdir($tempDir);
        } else {
            $recs = self::parseSingleFile($tmpPath, $origName);
            $filesSummary[] = ['name' => $origName, 'records' => count($recs), 'error' => null];
            $allRecords = $recs;
        }

        // Deduplikasi (jika 1 ZIP berisi beberapa file untuk cabang & tanggal yang sama, ambil yang paling lengkap)
        $dedup = [];
        foreach ($allRecords as $r) {
            $key = mb_strtolower($r['raw_name']) . '|' . $r['dept'] . '|' . $r['att_date'];
            if (!isset($dedup[$key]) || $r['scan_count'] > $dedup[$key]['scan_count']) {
                $dedup[$key] = $r;
            }
        }

        return [
            'files'   => $filesSummary,
            'records' => array_values($dedup),
        ];
    }

    public static function parseSingleFile(string $path, string $origName): array
    {
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $sheets = [];

        if ($ext === 'xls') {
            $sheets = SimpleXLSReader::read($path);
        } elseif ($ext === 'xlsx') {
            $sheetList = SimpleXLSXReader::listSheets($path);
            if ($sheetList) {
                foreach ($sheetList as $idx => $sInfo) {
                    $sIdx = is_array($sInfo) ? ($sInfo['index'] ?? $idx) : $idx;
                    $sName = is_array($sInfo) ? ($sInfo['name'] ?? ('Sheet' . ($idx + 1))) : (string) $sInfo;
                    $sheets[] = ['name' => $sName, 'rows' => SimpleXLSXReader::parse($path, 'xlsx', $sIdx)];
                }
            } else {
                $sheets[] = ['name' => 'Sheet1', 'rows' => SimpleXLSXReader::parse($path, 'xlsx')];
            }
        } elseif ($ext === 'csv') {
            $rows = [];
            if (($h = fopen($path, 'rb')) !== false) {
                while (($data = fgetcsv($h, 0, ',')) !== false) {
                    $rows[] = array_map(static fn($v) => trim((string) $v), $data);
                }
                fclose($h);
            }
            $sheets[] = ['name' => 'CSV', 'rows' => $rows];
        } else {
            throw new RuntimeException('Format file tidak didukung: ' . $ext);
        }

        $records = [];
        foreach ($sheets as $sheet) {
            $parsed = self::parseLaporanKehadiranSheet($sheet['rows'], $origName);
            if (!$parsed) {
                $parsed = self::parseLaporanClockSheet($sheet['rows'], $origName);
            }
            if ($parsed) {
                array_push($records, ...$parsed);
            }
        }
        return $records;
    }

    /**
     * Parse format "Laporan Kehadiran" / Ringkasan DC (1-3 karyawan berdampingan dengan header "dd/ww").
     */
    private static function parseLaporanKehadiranSheet(array $rows, string $origName): array
    {
        if (count($rows) < 10) {
            return [];
        }

        // Cari baris header "dd/ww" dan posisi kolom masing-masing blok karyawan
        $ddwwRow = -1;
        $blockCols = [];
        for ($r = 0; $r < min(15, count($rows)); $r++) {
            $cols = [];
            foreach ($rows[$r] as $c => $val) {
                if (strtolower(trim((string) $val)) === 'dd/ww') {
                    $cols[] = (int) $c;
                }
            }
            if ($cols) {
                $ddwwRow = $r;
                $blockCols = $cols;
                break;
            }
        }
        if ($ddwwRow < 0 || empty($blockCols)) {
            return [];
        }

        // Deteksi periode global di baris atas: "2026/12/01 ~ 12/25" atau "2026-12-01 ~ 2026-12-25"
        $defaultYear = (int) date('Y');
        $defaultMonth = (int) date('n');
        $defaultStartDay = 1;
        $defaultEndMonth = $defaultMonth;

        for ($r = 0; $r < $ddwwRow; $r++) {
            $line = implode(' ', $rows[$r]);
            if (preg_match('/(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})\s*[~-]\s*(?:\d{4}[\/-])?(\d{1,2})[\/-](\d{1,2})/', $line, $m)) {
                $defaultYear     = (int) $m[1];
                $defaultMonth    = (int) $m[2];
                $defaultStartDay = (int) $m[3];
                $defaultEndMonth = (int) $m[4];
                break;
            }
        }

        $maxCol = 0;
        foreach ($rows as $r) {
            if (count($r) > $maxCol) {
                $maxCol = count($r);
            }
        }

        $records = [];
        $blockCount = count($blockCols);
        for ($b = 0; $b < $blockCount; $b++) {
            $baseCol = $blockCols[$b];
            $blockEnd = ($b + 1 < $blockCount) ? $blockCols[$b + 1] : $maxCol;

            $rawName = '';
            $dept = '';
            $startYear = $defaultYear;
            $startMonth = $defaultMonth;
            $startDay = $defaultStartDay;
            $endMonth = $defaultEndMonth;

            // Baca metadata blok (Nama, Dept., Tanggal) di baris atas sebelum $ddwwRow
            for ($r = 0; $r < $ddwwRow; $r++) {
                $row = $rows[$r];
                for ($c = $baseCol; $c < $blockEnd; $c++) {
                    $label = strtolower(trim((string) ($row[$c] ?? '')));
                    if ($label === 'nama' || $label === 'nama:') {
                        for ($k = $c + 1; $k < $blockEnd; $k++) {
                            $v = trim((string) ($row[$k] ?? ''));
                            if ($v !== '') {
                                $rawName = $v;
                                break;
                            }
                        }
                    } elseif ($label === 'dept.' || $label === 'dept' || $label === 'dept:') {
                        for ($k = $c + 1; $k < $blockEnd; $k++) {
                            $v = trim((string) ($row[$k] ?? ''));
                            if ($v !== '' && !in_array(strtolower($v), ['nama', 'nama:', 'no', 'no:'], true)) {
                                $dept = $v;
                                break;
                            }
                            if (in_array(strtolower($v), ['nama', 'nama:'], true)) {
                                break;
                            }
                        }
                    } elseif ($label === 'tanggal' || $label === 'tanggal:') {
                        for ($k = $c + 1; $k < $blockEnd; $k++) {
                            $v = trim((string) ($row[$k] ?? ''));
                            if ($v !== '' && preg_match('/(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})\s*[~-]\s*(?:\d{4}[\/-])?(\d{1,2})[\/-](\d{1,2})/', $v, $m)) {
                                $startYear  = (int) $m[1];
                                $startMonth = (int) $m[2];
                                $startDay   = (int) $m[3];
                                $endMonth   = (int) $m[4];
                                break;
                            }
                        }
                    }
                }
            }

            if ($rawName === '') {
                continue;
            }
            if ($dept === '') {
                $dept = 'DC';
            }

            // Mulai baca baris tanggal setelah subheader "Masuk / Keluar"
            $curYear = $startYear;
            $curMonth = $startMonth;
            $prevDay = 0;

            for ($r = $ddwwRow + 1; $r < count($rows); $r++) {
                $row = $rows[$r];
                $dayLabel = trim((string) ($row[$baseCol] ?? ''));
                if (!preg_match('/^(\d{1,2})\s+[A-Za-z]{2,4}\b/', $dayLabel, $dm)) {
                    continue;
                }
                $day = (int) $dm[1];
                if ($day < 1 || $day > 31) {
                    continue;
                }
                if ($prevDay > 0 && $day < $prevDay) {
                    $curMonth++;
                    if ($curMonth > 12) {
                        $curMonth = 1;
                        $curYear++;
                    }
                } elseif ($prevDay === 0 && $day < $startDay && $endMonth !== $startMonth) {
                    $curMonth = $endMonth;
                }
                $prevDay = $day;

                $times = [];
                for ($c = $baseCol + 1; $c < $blockEnd; $c++) {
                    $cell = trim((string) ($row[$c] ?? ''));
                    if ($cell === '' || stripos($cell, 'tidak hadir') !== false) {
                        continue;
                    }
                    if (preg_match_all('/([01]\d|2[0-3]):([0-5]\d)/', $cell, $tm)) {
                        foreach ($tm[0] as $t) {
                            $parts = explode(':', $t);
                            $times[] = sprintf('%02d:%02d:00', (int) $parts[0], (int) $parts[1]);
                        }
                    }
                }

                if ($times) {
                    sort($times);
                    $attDate = sprintf('%04d-%02d-%02d', $curYear, $curMonth, $day);
                    $clockIn = $times[0];
                    $clockOut = count($times) >= 2 ? $times[count($times) - 1] : null;
                    $records[] = [
                        'raw_name'    => $rawName,
                        'dept'        => $dept,
                        'att_date'    => $attDate,
                        'clock_in'    => $clockIn,
                        'clock_out'   => $clockOut,
                        'scan_count'  => count($times),
                        'source_file' => $origName,
                    ];
                }
            }
        }

        return $records;
    }

    /**
     * Parse format "Laporan Clock" / Punch (ZKTeco / Fingerspot).
     */
    private static function parseLaporanClockSheet(array $rows, string $origName): array
    {
        if (count($rows) < 3) {
            return [];
        }

        // 1. Cari periode tanggal di 5 baris pertama: "2026:2/26-3/25" atau "2026-03-01 ~ 2026-03-26"
        $startYear = (int) date('Y');
        $startMonth = (int) date('n');
        $startDay = 1;
        $endMonth = $startMonth;

        for ($i = 0; $i < min(6, count($rows)); $i++) {
            $line = implode(' ', $rows[$i]);
            if (preg_match('/(\d{4})\s*:\s*(\d{1,2})\/(\d{1,2})\s*-\s*(\d{1,2})\/(\d{1,2})/', $line, $m)) {
                $startYear  = (int) $m[1];
                $startMonth = (int) $m[2];
                $startDay   = (int) $m[3];
                $endMonth   = (int) $m[4];
                break;
            }
            if (preg_match('/(\d{4})-(\d{1,2})-(\d{1,2})\s*[~-]\s*(\d{4})-(\d{1,2})-(\d{1,2})/', $line, $m)) {
                $startYear  = (int) $m[1];
                $startMonth = (int) $m[2];
                $startDay   = (int) $m[3];
                $endMonth   = (int) $m[5];
                break;
            }
        }

        // Tebak nama cabang dari nama file jika Dept kosong
        $fileDept = '';
        if (preg_match('/MILI\s*0?(\d+)/i', $origName, $fm)) {
            $fileDept = 'MILI ' . (int) $fm[1];
        }

        $isDateRow = static function (array $r): bool {
            $cnt = 0;
            foreach ($r as $cell) {
                $v = trim((string) $cell);
                if ($v !== '' && is_numeric($v) && (float) $v == (int) $v && (int) $v >= 1 && (int) $v <= 31) {
                    $cnt++;
                }
            }
            return $cnt >= 5;
        };

        $headerDateRow = [];
        $records = [];
        $n = count($rows);
        for ($i = 0; $i < $n; $i++) {
            if (empty($headerDateRow) && $isDateRow($rows[$i])) {
                $headerDateRow = $rows[$i];
            }

            $line = trim(preg_replace('/\s+/', ' ', implode(' ', $rows[$i])));
            if ($line === '') {
                continue;
            }

            // Baris identitas karyawan: "ID:00000001 Nama:DiCKY Dept:MILI3" atau "ID: 9 Nama: Pandri Dept.: MILI1"
            if (preg_match('/ID\s*:\s*\S+\s+Nama\s*:\s*(.+?)(?:\s+Dept\.?\s*:\s*(\S*))?(?:\s+Shift\s*:|$)/i', $line, $em)) {
                $rawName = trim($em[1]);
                $dept = isset($em[2]) && trim($em[2]) !== '' ? trim($em[2]) : $fileDept;

                $next1 = $rows[$i + 1] ?? [];
                $next2 = $rows[$i + 2] ?? [];
                if ($isDateRow($next1)) {
                    $dateRow = $next1;
                    $scanRow = $next2;
                    $step = 2;
                } else {
                    $dateRow = $headerDateRow;
                    $scanRow = $next1;
                    $step = 1;
                }

                if (empty($dateRow) || empty($scanRow)) {
                    continue;
                }

                // Map setiap kolom tanggal ke YYYY-MM-DD
                $curYear = $startYear;
                $curMonth = $startMonth;
                $prevDay = 0;

                foreach ($dateRow as $colIdx => $dayStr) {
                    $day = (int) trim((string) $dayStr);
                    if ($day < 1 || $day > 31) {
                        continue;
                    }
                    if ($prevDay > 0 && $day < $prevDay) {
                        $curMonth++;
                        if ($curMonth > 12) {
                            $curMonth = 1;
                            $curYear++;
                        }
                    } elseif ($prevDay === 0 && $day < $startDay && $endMonth !== $startMonth) {
                        // Jika kolom pertama langsung bulan berikutnya
                        $curMonth = $endMonth;
                    }
                    $prevDay = $day;

                    $cell = trim((string) ($scanRow[$colIdx] ?? ''));
                    if ($cell === '') {
                        continue;
                    }

                    if (preg_match_all('/([01]\d|2[0-3]):([0-5]\d)/', $cell, $tm)) {
                        $times = [];
                        foreach ($tm[0] as $t) {
                            $parts = explode(':', $t);
                            $times[] = sprintf('%02d:%02d:00', (int) $parts[0], (int) $parts[1]);
                        }
                        if ($times) {
                            $attDate = sprintf('%04d-%02d-%02d', $curYear, $curMonth, $day);
                            $clockIn = $times[0];
                            $clockOut = count($times) >= 2 ? $times[count($times) - 1] : null;
                            $records[] = [
                                'raw_name'    => $rawName,
                                'dept'        => $dept,
                                'att_date'    => $attDate,
                                'clock_in'    => $clockIn,
                                'clock_out'   => $clockOut,
                                'scan_count'  => count($times),
                                'source_file' => $origName,
                            ];
                        }
                    }
                }
                $i += $step;
            }
        }
        return $records;
    }

    /**
     * Cocokkan nama dari mesin absen ke daftar karyawan di DB.
     * Mengembalikan map [ key => ['employee_id' => ?int, 'emp_name' => ?string, 'branch_name' => ?string, 'match_type' => 'exact'|'fuzzy'|'none'] ]
     */
    public static function matchEmployees(array $records, PDO $pdo): array
    {
        $emps = $pdo->query(
            'SELECT e.id, e.nik, e.full_name AS name, b.name AS branch_name, b.code AS branch_code
             FROM employees e
             LEFT JOIN branches b ON b.id = e.origin_branch_id
             WHERE e.employment_status <> "resign"
             ORDER BY e.full_name ASC'
        )->fetchAll();

        $norm = static function (string $s): string {
            $s = mb_strtolower(trim($s));
            $s = preg_replace('/[^a-z0-9\s]/', ' ', $s);
            return trim(preg_replace('/\s+/', ' ', $s));
        };

        $deptNum = static function (string $d): string {
            if (preg_match('/(\d+)/', $d, $m)) {
                return (string) (int) $m[1];
            }
            return '';
        };

        $map = [];
        foreach ($records as $r) {
            $key = $r['raw_name'] . '|' . $r['dept'];
            if (isset($map[$key])) {
                continue;
            }
            $target = $norm($r['raw_name']);
            $targetDept = $deptNum($r['dept']);

            $best = null;
            $bestScore = 0;
            $matchType = 'none';

            foreach ($emps as $e) {
                $eName = $norm($e['name']);
                $eBranchNum = $deptNum((string) ($e['branch_name'] ?? ''));
                $sameBranch = ($targetDept !== '' && $eBranchNum === $targetDept);

                if ($eName === $target) {
                    $score = $sameBranch ? 100 : 90;
                    if ($score > $bestScore) {
                        $best = $e;
                        $bestScore = $score;
                        $matchType = 'exact';
                    }
                } elseif ($target !== '' && (str_starts_with($eName, $target . ' ') || str_contains($eName, $target))) {
                    $score = $sameBranch ? 80 : 60;
                    if ($score > $bestScore) {
                        $best = $e;
                        $bestScore = $score;
                        $matchType = 'fuzzy';
                    }
                }
            }

            $map[$key] = [
                'raw_name'    => $r['raw_name'],
                'dept'        => $r['dept'],
                'employee_id' => $best ? (int) $best['id'] : null,
                'emp_name'    => $best ? $best['name'] : null,
                'branch_name' => $best ? ($best['branch_name'] ?? '') : null,
                'match_type'  => $matchType,
            ];
        }
        return $map;
    }

    /**
     * Simpan record absensi ke tabel attendances dengan deteksi telat dari jadwal (schedules).
     */
    public static function saveRecords(array $records, array $empMapping, PDO $pdo): int
    {
        // Ambil jadwal shift untuk menentukan telat (toleransi 15 menit)
        $schedStmt = $pdo->prepare(
            'SELECT shift_name FROM schedules WHERE employee_id = ? AND work_date = ? LIMIT 1'
        );
        $upsert = $pdo->prepare(
            'INSERT INTO attendances (employee_id, work_date, clock_in, clock_out, status, late_minutes, source_file, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                clock_in = VALUES(clock_in),
                clock_out = VALUES(clock_out),
                status = VALUES(status),
                late_minutes = VALUES(late_minutes),
                source_file = VALUES(source_file),
                notes = VALUES(notes)'
        );

        $saved = 0;
        foreach ($records as $r) {
            $key = $r['raw_name'] . '|' . $r['dept'];
            $empId = (int) ($empMapping[$key] ?? 0);
            if ($empId <= 0) {
                continue;
            }

            $status = $r['clock_out'] === null ? 'tidak_lengkap' : 'hadir';
            $lateMin = 0;
            $notes = $r['clock_out'] === null ? 'Scan 1x (mesin)' : 'Import mesin';

            $schedStmt->execute([$empId, $r['att_date']]);
            $sch = $schedStmt->fetch();
            if ($r['clock_out'] !== null && $sch && !empty($sch['shift_name']) && $sch['shift_name'] !== 'libur' && defined('SHIFTS')) {
                $shiftStart = SHIFTS[$sch['shift_name']]['start'] ?? null;
                if ($shiftStart) {
                    $schStart = strtotime($r['att_date'] . ' ' . $shiftStart);
                    $actualIn = strtotime($r['att_date'] . ' ' . $r['clock_in']);
                    if ($actualIn > ($schStart + 15 * 60)) {
                        $status = 'terlambat';
                        $lateMin = (int) round(($actualIn - $schStart) / 60);
                        $notes = "Telat {$lateMin} mnt (mesin)";
                    }
                }
            }

            $upsert->execute([
                $empId,
                $r['att_date'],
                $r['clock_in'],
                $r['clock_out'],
                $status,
                $lateMin,
                mb_substr((string) ($r['source_file'] ?? 'import'), 0, 255),
                $notes,
            ]);
            $saved++;
        }
        return $saved;
    }
}
