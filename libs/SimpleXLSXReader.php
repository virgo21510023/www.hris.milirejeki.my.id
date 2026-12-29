<?php
/**
 * SimpleXLSXReader — Parser ringan .xlsx & .csv (tanpa Composer / library berat).
 * Mendukung multi-sheet (.xlsx): listSheets() dan pemilihan sheet berdasarkan nama/index/target.
 */

declare(strict_types=1);

if (!defined('HRIS_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class SimpleXLSXReader
{
    /**
     * Ambil daftar sheet di dalam file .xlsx.
     * @return array<int, array{index:int, name:string, target:string}>
     */
    public static function listSheets(string $path): array
    {
        if (!is_file($path) || !class_exists('ZipArchive')) {
            return [];
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return [];
        }
        $sheets = self::readSheetList($zip);
        $zip->close();
        return $sheets;
    }

    /**
     * Baca file .xlsx atau .csv menjadi array 2 dimensi [row][col].
     * Untuk .xlsx, $sheet dapat berupa index (0-based), nama sheet, atau target XML ('xl/worksheets/sheet2.xml').
     * @return array<int, array<int, string>>
     */
    public static function parse(string $path, string $ext = '', string|int|null $sheet = null): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('File tidak ditemukan.');
        }
        $ext = strtolower($ext ?: pathinfo($path, PATHINFO_EXTENSION));
        return match ($ext) {
            'csv', 'txt' => self::parseCsv($path),
            'xlsx'       => self::parseXlsx($path, $sheet),
            default      => throw new RuntimeException('Format file harus .xlsx atau .csv.'),
        };
    }

    private static function readSheetList(ZipArchive $zip): array
    {
        $wbXml   = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wbXml === false || $relsXml === false) {
            return [];
        }

        $relMap = [];
        $rels = @simplexml_load_string($relsXml);
        if ($rels && isset($rels->Relationship)) {
            foreach ($rels->Relationship as $rel) {
                $id     = (string) $rel['Id'];
                $target = ltrim((string) $rel['Target'], '/');
                if (!str_starts_with($target, 'xl/')) {
                    $target = 'xl/' . $target;
                }
                $relMap[$id] = str_replace('xl/xl/', 'xl/', $target);
            }
        }

        $sheets = [];
        $wb = @simplexml_load_string($wbXml);
        if ($wb && isset($wb->sheets->sheet)) {
            $idx = 0;
            foreach ($wb->sheets->sheet as $s) {
                $attrs = $s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $rid   = (string) ($attrs['id'] ?? '');
                $target = $relMap[$rid] ?? '';
                if ($target !== '' && $zip->locateName($target) !== false) {
                    $sheets[] = [
                        'index'  => $idx,
                        'name'   => (string) $s['name'],
                        'target' => $target,
                    ];
                }
                $idx++;
            }
        }
        return $sheets;
    }

    private static function parseCsv(string $path): array
    {
        $fh = fopen($path, 'rb');
        if (!$fh) {
            throw new RuntimeException('Gagal membaca file CSV.');
        }

        // Deteksi delimiter (, atau ; atau tab) dari baris pertama
        $firstLine = (string) fgets($fh);
        $firstLine = preg_replace('/^\xEF\xBB\xBF/', '', $firstLine); // hapus UTF-8 BOM
        $delimiter = ',';
        $counts = [
            ','  => substr_count($firstLine, ','),
            ';'  => substr_count($firstLine, ';'),
            "\t" => substr_count($firstLine, "\t"),
        ];
        arsort($counts);
        if (reset($counts) > 0) {
            $delimiter = (string) key($counts);
        }

        rewind($fh);
        $rows = [];
        $isFirst = true;
        while (($row = fgetcsv($fh, 0, $delimiter)) !== false) {
            if ($isFirst && isset($row[0])) {
                $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]);
                $isFirst = false;
            }
            $cleaned = array_map(static fn($v) => trim((string) $v), $row);
            if (implode('', $cleaned) !== '') {
                $rows[] = $cleaned;
            }
        }
        fclose($fh);
        return $rows;
    }

    private static function parseXlsx(string $path, string|int|null $sheet = null): array
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Ekstensi PHP ZipArchive tidak aktif. Gunakan format CSV atau aktifkan ekstensi zip di cPanel.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('File XLSX tidak valid atau rusak.');
        }

        // 1. Shared Strings
        $sharedStrings = [];
        if (($ssXml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            $xml = @simplexml_load_string($ssXml);
            if ($xml && isset($xml->si)) {
                foreach ($xml->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string) $si->t;
                    } else {
                        $text = '';
                        foreach ($si->r as $r) {
                            $text .= (string) $r->t;
                        }
                        $sharedStrings[] = $text;
                    }
                }
            }
        }

        // 2. Date style indices dari styles.xml (untuk konversi serial tanggal/waktu Excel)
        $dateStyles = [];
        if (($stXml = $zip->getFromName('xl/styles.xml')) !== false) {
            $xml = @simplexml_load_string($stXml);
            $customFormats = [];
            if ($xml && isset($xml->numFmts->numFmt)) {
                foreach ($xml->numFmts->numFmt as $nf) {
                    $customFormats[(int) $nf['numFmtId']] = (string) $nf['formatCode'];
                }
            }
            if ($xml && isset($xml->cellXfs->xf)) {
                $idx = 0;
                foreach ($xml->cellXfs->xf as $xf) {
                    $fmtId = (int) $xf['numFmtId'];
                    $fmt   = $customFormats[$fmtId] ?? '';
                    $isDate = ($fmtId >= 14 && $fmtId <= 22) || ($fmtId >= 45 && $fmtId <= 47)
                        || ($fmt !== '' && preg_match('/[ymdhs]/i', preg_replace('/"[^"]*"/', '', $fmt)));
                    if ($isDate) {
                        $dateStyles[$idx] = $fmtId;
                    }
                    $idx++;
                }
            }
        }

        // 3. Tentukan worksheet target
        $sheetTarget = null;
        $sheetList   = self::readSheetList($zip);
        if ($sheet !== null && $sheetList) {
            foreach ($sheetList as $s) {
                if (is_int($sheet) && $s['index'] === $sheet) {
                    $sheetTarget = $s['target'];
                    break;
                }
                if (is_string($sheet) && ($s['name'] === $sheet || $s['target'] === $sheet)) {
                    $sheetTarget = $s['target'];
                    break;
                }
            }
        }
        if ($sheetTarget === null && $sheetList) {
            $sheetTarget = $sheetList[0]['target'];
        }

        $sheetXml = $sheetTarget !== null ? $zip->getFromName($sheetTarget) : false;
        if ($sheetXml === false) {
            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        }
        if ($sheetXml === false) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name)) {
                    $sheetXml = $zip->getFromName($name);
                    break;
                }
            }
        }
        $zip->close();

        if ($sheetXml === false) {
            throw new RuntimeException('Worksheet tidak ditemukan di dalam file XLSX.');
        }

        $xml = @simplexml_load_string($sheetXml);
        if (!$xml || !isset($xml->sheetData->row)) {
            return [];
        }

        $rows = [];
        foreach ($xml->sheetData->row as $row) {
            $line = [];
            $maxCol = -1;
            foreach ($row->c as $c) {
                $ref = (string) $c['r'];
                $colIdx = self::colToIndex($ref);
                if ($colIdx > $maxCol) {
                    $maxCol = $colIdx;
                }
                $type  = (string) $c['t'];
                $style = (int) $c['s'];
                $val   = '';

                if ($type === 's') {
                    $val = $sharedStrings[(int) $c->v] ?? '';
                } elseif ($type === 'inlineStr') {
                    $val = (string) ($c->is->t ?? '');
                } elseif ($type === 'e') {
                    $val = ''; // lewati nilai error Excel seperti #N/A, #REF!
                } elseif (isset($c->v)) {
                    $raw = (string) $c->v;
                    if (is_numeric($raw) && isset($dateStyles[$style])) {
                        $val = self::excelSerialToString((float) $raw);
                    } else {
                        $val = $raw;
                    }
                }
                $line[$colIdx] = trim($val);
            }
            if ($maxCol >= 0) {
                $full = [];
                for ($i = 0; $i <= $maxCol; $i++) {
                    $full[] = $line[$i] ?? '';
                }
                if (implode('', $full) !== '') {
                    $rows[] = $full;
                }
            }
        }
        return $rows;
    }

    private static function colToIndex(string $cellRef): int
    {
        $letters = preg_replace('/[^A-Z]/i', '', $cellRef);
        $letters = strtoupper($letters);
        $index = 0;
        for ($i = 0, $len = strlen($letters); $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - 64);
        }
        return max(0, $index - 1);
    }

    private static function excelSerialToString(float $serial): string
    {
        // Hanya waktu (pecahan < 1)
        if ($serial > 0 && $serial < 1) {
            $secs = (int) round($serial * 86400);
            return sprintf('%02d:%02d:%02d', intdiv($secs, 3600) % 24, intdiv($secs % 3600, 60), $secs % 60);
        }
        // Tanggal (atau tanggal + waktu), epoch Excel = 1899-12-30
        $days = (int) floor($serial);
        $frac = $serial - $days;
        $ts   = gmmktime(0, 0, 0, 12, 30 + $days, 1899);
        $date = gmdate('Y-m-d', $ts);
        if ($frac > 0.00001) {
            $secs = (int) round($frac * 86400);
            return sprintf('%s %02d:%02d:%02d', $date, intdiv($secs, 3600) % 24, intdiv($secs % 3600, 60), $secs % 60);
        }
        return $date;
    }
}
