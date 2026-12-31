<?php
declare(strict_types=1);

/**
 * Reader .xls ringan tanpa Composer untuk shared hosting PHP 8.1+.
 * Mendukung:
 *  1. XML Spreadsheet 2003 (SpreadsheetML)
 *  2. HTML Table berekstensi .xls
 *  3. BIFF8 Binary Excel (.xls / Composite Document File V2)
 */
final class SimpleXLSReader
{
    /**
     * Membaca file .xls dan mengembalikan array sheets:
     * [ ['name' => 'Sheet1', 'rows' => [ [cell, ...], ... ] ], ... ]
     */
    public static function read(string $filePath): array
    {
        $raw = @file_get_contents($filePath);
        if ($raw === false || $raw === '') {
            throw new RuntimeException('File tidak dapat dibaca atau kosong.');
        }

        // Strip UTF-8 BOM jika ada
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        $head = ltrim(substr($raw, 0, 512));

        // 1. XML Spreadsheet 2003
        if (str_starts_with($head, '<?xml') || stripos($head, '<Workbook') !== false) {
            return self::parseXmlSpreadsheet($raw);
        }

        // 2. HTML Table (.xls)
        if (stripos($head, '<html') !== false || stripos($head, '<table') !== false) {
            return self::parseHtmlTable($raw);
        }

        // 3. OLE2 Compound Document (BIFF8 .xls)
        if (str_starts_with($raw, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return self::parseBiff8($raw);
        }

        throw new RuntimeException('Format .xls tidak dikenali.');
    }

    private static function parseXmlSpreadsheet(string $raw): array
    {
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        if (!$dom->loadXML($raw, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('Gagal memparse XML Spreadsheet.');
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('ss', 'urn:schemas-microsoft-com:office:spreadsheet');

        $sheets = [];
        foreach ($xpath->query('//ss:Worksheet') as $ws) {
            /** @var DOMElement $ws */
            $name = $ws->getAttributeNS('urn:schemas-microsoft-com:office:spreadsheet', 'Name')
                ?: $ws->getAttribute('ss:Name')
                ?: 'Sheet1';
            $rows = [];
            foreach ($xpath->query('.//ss:Table/ss:Row', $ws) as $rNode) {
                /** @var DOMElement $rNode */
                $rIdxAttr = $rNode->getAttributeNS('urn:schemas-microsoft-com:office:spreadsheet', 'Index')
                    ?: $rNode->getAttribute('ss:Index');
                if ($rIdxAttr !== '' && (int) $rIdxAttr > count($rows) + 1) {
                    $pad = (int) $rIdxAttr - count($rows) - 1;
                    for ($p = 0; $p < $pad; $p++) {
                        $rows[] = [];
                    }
                }
                $row = [];
                $colIdx = 0;
                foreach ($rNode->childNodes as $cNode) {
                    if (!$cNode instanceof DOMElement || $cNode->localName !== 'Cell') {
                        continue;
                    }
                    $cIdxAttr = $cNode->getAttributeNS('urn:schemas-microsoft-com:office:spreadsheet', 'Index')
                        ?: $cNode->getAttribute('ss:Index');
                    if ($cIdxAttr !== '') {
                        $target = (int) $cIdxAttr - 1;
                        while ($colIdx < $target) {
                            $row[] = '';
                            $colIdx++;
                        }
                    }
                    $dataNode = null;
                    foreach ($cNode->childNodes as $child) {
                        if ($child instanceof DOMElement && $child->localName === 'Data') {
                            $dataNode = $child;
                            break;
                        }
                    }
                    $row[] = $dataNode ? trim((string) $dataNode->textContent) : '';
                    $colIdx++;
                }
                $rows[] = $row;
            }
            $sheets[] = ['name' => $name, 'rows' => $rows];
        }
        return $sheets;
    }

    private static function parseHtmlTable(string $raw): array
    {
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $raw, LIBXML_NONET);
        $sheets = [];
        $tables = $dom->getElementsByTagName('table');
        $idx = 1;
        foreach ($tables as $tbl) {
            $rows = [];
            foreach ($tbl->getElementsByTagName('tr') as $tr) {
                $row = [];
                foreach ($tr->childNodes as $cell) {
                    if ($cell instanceof DOMElement && ($cell->tagName === 'td' || $cell->tagName === 'th')) {
                        $row[] = trim((string) $cell->textContent);
                    }
                }
                if ($row) {
                    $rows[] = $row;
                }
            }
            if ($rows) {
                $sheets[] = ['name' => 'Sheet' . $idx++, 'rows' => $rows];
            }
        }
        return $sheets;
    }

    /* ---------- BIFF8 / OLE2 Binary .xls ---------- */

    private static function parseBiff8(string $data): array
    {
        $stream = self::extractOleWorkbookStream($data);
        if ($stream === '') {
            throw new RuntimeException('Stream Workbook tidak ditemukan dalam file .xls.');
        }

        $len = strlen($stream);
        $pos = 0;
        $sst = [];
        $sheetNames = [];
        $sheetOffsets = [];
        $sheetsData = [];
        $currentSheetIdx = -1;
        $bofDepth = 0;

        while ($pos + 4 <= $len) {
            $recType = unpack('v', substr($stream, $pos, 2))[1];
            $recLen  = unpack('v', substr($stream, $pos + 2, 2))[1];
            $recData = substr($stream, $pos + 4, $recLen);
            $pos += 4 + $recLen;

            // BOF (0x0809)
            if ($recType === 0x0809) {
                $bofDepth++;
                if ($bofDepth === 1 && $recLen >= 4) {
                    $subType = unpack('v', substr($recData, 2, 2))[1];
                    if ($subType === 0x0010) {
                        $currentSheetIdx++;
                        $sheetsData[$currentSheetIdx] = [];
                    }
                }
                continue;
            }
            // EOF (0x000A)
            if ($recType === 0x000A) {
                $bofDepth = max(0, $bofDepth - 1);
                continue;
            }
            // BoundSheet8 (0x0085)
            if ($recType === 0x0085 && $recLen >= 8) {
                $sheetOffsets[] = unpack('V', substr($recData, 0, 4))[1];
                $cch = ord($recData[6]);
                $flags = ord($recData[7]);
                $isUnicode = ($flags & 0x01) !== 0;
                $nameBytes = substr($recData, 8, $isUnicode ? $cch * 2 : $cch);
                $sheetNames[] = $isUnicode
                    ? (function_exists('mb_convert_encoding') ? mb_convert_encoding($nameBytes, 'UTF-8', 'UTF-16LE') : $nameBytes)
                    : $nameBytes;
                continue;
            }
            // SST (0x00FC) + CONTINUE (0x003C)
            if ($recType === 0x00FC) {
                $sstChunks = [$recData];
                while ($pos + 4 <= $len && unpack('v', substr($stream, $pos, 2))[1] === 0x003C) {
                    $cLen = unpack('v', substr($stream, $pos + 2, 2))[1];
                    $sstChunks[] = substr($stream, $pos + 4, $cLen);
                    $pos += 4 + $cLen;
                }
                $sst = self::parseSst($sstChunks);
                continue;
            }

            if ($currentSheetIdx < 0) {
                continue;
            }

            // LABELSST (0x00FD)
            if ($recType === 0x00FD && $recLen >= 10) {
                $r = unpack('v', substr($recData, 0, 2))[1];
                $c = unpack('v', substr($recData, 2, 2))[1];
                $idx = unpack('V', substr($recData, 6, 4))[1];
                $sheetsData[$currentSheetIdx][$r][$c] = $sst[$idx] ?? '';
            }
            // LABEL (0x0204)
            elseif ($recType === 0x0204 && $recLen >= 8) {
                $r = unpack('v', substr($recData, 0, 2))[1];
                $c = unpack('v', substr($recData, 2, 2))[1];
                $slen = unpack('v', substr($recData, 6, 2))[1];
                $sheetsData[$currentSheetIdx][$r][$c] = substr($recData, 8, $slen);
            }
            // NUMBER (0x0203)
            elseif ($recType === 0x0203 && $recLen >= 14) {
                $r = unpack('v', substr($recData, 0, 2))[1];
                $c = unpack('v', substr($recData, 2, 2))[1];
                $val = unpack('d', substr($recData, 6, 8))[1];
                $sheetsData[$currentSheetIdx][$r][$c] = self::formatNum($val);
            }
            // RK (0x027E)
            elseif ($recType === 0x027E && $recLen >= 10) {
                $r = unpack('v', substr($recData, 0, 2))[1];
                $c = unpack('v', substr($recData, 2, 2))[1];
                $rk = unpack('V', substr($recData, 6, 4))[1];
                $sheetsData[$currentSheetIdx][$r][$c] = self::formatNum(self::decodeRk($rk));
            }
            // MULRK (0x00BD)
            elseif ($recType === 0x00BD && $recLen >= 6) {
                $r = unpack('v', substr($recData, 0, 2))[1];
                $cFirst = unpack('v', substr($recData, 2, 2))[1];
                $count = intdiv($recLen - 6, 6);
                for ($i = 0; $i < $count; $i++) {
                    $rk = unpack('V', substr($recData, 4 + $i * 6 + 2, 4))[1];
                    $sheetsData[$currentSheetIdx][$r][$cFirst + $i] = self::formatNum(self::decodeRk($rk));
                }
            }
        }

        $result = [];
        foreach ($sheetsData as $sIdx => $grid) {
            if (empty($grid)) {
                continue;
            }
            $maxR = max(array_keys($grid));
            $rows = [];
            for ($r = 0; $r <= $maxR; $r++) {
                if (empty($grid[$r])) {
                    $rows[] = [];
                    continue;
                }
                $maxC = max(array_keys($grid[$r]));
                $row = [];
                for ($c = 0; $c <= $maxC; $c++) {
                    $row[] = isset($grid[$r][$c]) ? trim((string) $grid[$r][$c]) : '';
                }
                $rows[] = $row;
            }
            $result[] = [
                'name' => $sheetNames[$sIdx] ?? ('Sheet' . ($sIdx + 1)),
                'rows' => $rows,
            ];
        }
        return $result;
    }

    private static function formatNum(float $val): string
    {
        if (abs($val - round($val)) < 1e-9) {
            return (string) (int) round($val);
        }
        return (string) $val;
    }

    private static function decodeRk(int $rk): float
    {
        $isInt = ($rk & 0x02) !== 0;
        $div100 = ($rk & 0x01) !== 0;
        if ($isInt) {
            $v = ($rk >> 2);
            if ($rk & 0x80000000) {
                $v |= ~0x3FFFFFFF;
            }
            $val = (float) $v;
        } else {
            $hi = $rk & 0xFFFFFFFC;
            $bin = pack('VV', 0, $hi);
            $val = unpack('d', $bin)[1];
        }
        return $div100 ? $val / 100.0 : $val;
    }

    private static function parseSst(array $chunks): array
    {
        $first = $chunks[0];
        if (strlen($first) < 8) {
            return [];
        }
        $totalUnique = unpack('V', substr($first, 4, 4))[1];
        $chunkIdx = 0;
        $pos = 8;
        $sst = [];

        $readBytes = function (int $n) use (&$chunks, &$chunkIdx, &$pos): string {
            $out = '';
            while ($n > 0 && $chunkIdx < count($chunks)) {
                $avail = strlen($chunks[$chunkIdx]) - $pos;
                if ($avail <= 0) {
                    $chunkIdx++;
                    $pos = 0;
                    continue;
                }
                $take = min($n, $avail);
                $out .= substr($chunks[$chunkIdx], $pos, $take);
                $pos += $take;
                $n -= $take;
            }
            return $out;
        };

        for ($i = 0; $i < $totalUnique; $i++) {
            $hdr = $readBytes(3);
            if (strlen($hdr) < 3) {
                break;
            }
            $cch = unpack('v', substr($hdr, 0, 2))[1];
            $flags = ord($hdr[2]);
            $isUnicode = ($flags & 0x01) !== 0;
            $hasExt = ($flags & 0x04) !== 0;
            $hasRich = ($flags & 0x08) !== 0;

            $rtRuns = $hasRich ? unpack('v', $readBytes(2))[1] : 0;
            $extLen = $hasExt ? unpack('V', $readBytes(4))[1] : 0;

            $str = '';
            $rem = $cch;
            while ($rem > 0 && $chunkIdx < count($chunks)) {
                $avail = strlen($chunks[$chunkIdx]) - $pos;
                if ($avail <= 0) {
                    $chunkIdx++;
                    $pos = 0;
                    if ($chunkIdx < count($chunks)) {
                        $contFlag = ord($chunks[$chunkIdx][0]);
                        $isUnicode = ($contFlag & 0x01) !== 0;
                        $pos = 1;
                    }
                    continue;
                }
                $charSize = $isUnicode ? 2 : 1;
                $takeChars = min($rem, intdiv($avail, $charSize));
                if ($takeChars <= 0) {
                    break;
                }
                $bytes = substr($chunks[$chunkIdx], $pos, $takeChars * $charSize);
                $pos += $takeChars * $charSize;
                $rem -= $takeChars;
                $str .= $isUnicode
                    ? (function_exists('mb_convert_encoding') ? mb_convert_encoding($bytes, 'UTF-8', 'UTF-16LE') : $bytes)
                    : $bytes;
            }
            if ($rtRuns > 0) {
                $readBytes($rtRuns * 4);
            }
            if ($extLen > 0) {
                $readBytes($extLen);
            }
            $sst[] = $str;
        }
        return $sst;
    }

    private static function extractOleWorkbookStream(string $data): string
    {
        $secSize = 1 << unpack('v', substr($data, 30, 2))[1];
        $fatSectors = unpack('V', substr($data, 44, 4))[1];
        $dirStartSec = unpack('V', substr($data, 48, 4))[1];

        // Read DIFAT (first 109 entries at offset 76)
        $fat = [];
        for ($i = 0; $i < min(109, $fatSectors); $i++) {
            $secId = unpack('V', substr($data, 76 + $i * 4, 4))[1];
            if ($secId === 0xFFFFFFFF) {
                break;
            }
            $secData = substr($data, ($secId + 1) * $secSize, $secSize);
            $entries = unpack('V*', $secData);
            foreach ($entries as $e) {
                $fat[] = $e;
            }
        }

        $readChain = function (int $startSec) use ($data, $secSize, $fat): string {
            $out = '';
            $sec = $startSec;
            $guard = 0;
            while ($sec >= 0 && $sec < 0xFFFFFFFC && $guard++ < 10000) {
                $offset = ($sec + 1) * $secSize;
                if ($offset + $secSize > strlen($data)) {
                    break;
                }
                $out .= substr($data, $offset, $secSize);
                $sec = $fat[$sec] ?? 0xFFFFFFFE;
            }
            return $out;
        };

        $dirStream = $readChain($dirStartSec);
        $dirCount = intdiv(strlen($dirStream), 128);
        for ($i = 0; $i < $dirCount; $i++) {
            $entry = substr($dirStream, $i * 128, 128);
            $nameLen = unpack('v', substr($entry, 64, 2))[1];
            if ($nameLen < 2 || $nameLen > 64) {
                continue;
            }
            $nameRaw = substr($entry, 0, $nameLen - 2);
            $name = function_exists('mb_convert_encoding') ? mb_convert_encoding($nameRaw, 'UTF-8', 'UTF-16LE') : $nameRaw;
            if (strcasecmp($name, 'Workbook') === 0 || strcasecmp($name, 'Book') === 0) {
                $startSec = unpack('V', substr($entry, 116, 4))[1];
                return $readChain($startSec);
            }
        }
        return '';
    }
}
