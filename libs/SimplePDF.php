<?php
/**
 * SimplePDF — Generator PDF 1.4 ringan (pure PHP, tanpa Composer/ekstensi tambahan).
 * Mendukung A5 Landscape (595.28 x 419.53 pt), Helvetica Regular/Bold/Oblique,
 * pengukuran lebar teks presisi, rounded rect, garis putus-putus, & warna RGB.
 */

declare(strict_types=1);

if (!defined('HRIS_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class SimplePDF
{
    private float $w;
    private float $h;
    private string $stream = '';

    /** Tabel lebar karakter standar Helvetica (dalam satuan 1/1000 em) untuk perataan kanan/tengah presisi. */
    private const WIDTH_MAP = [
        ' ' => 278, '!' => 278, '"' => 355, '#' => 556, '$' => 556, '%' => 889, '&' => 667, '\'' => 191,
        '(' => 333, ')' => 333, '*' => 389, '+' => 584, ',' => 278, '-' => 333, '.' => 278, '/' => 278,
        '0' => 556, '1' => 556, '2' => 556, '3' => 556, '4' => 556, '5' => 556, '6' => 556, '7' => 556,
        '8' => 556, '9' => 556, ':' => 278, ';' => 278, '<' => 584, '=' => 584, '>' => 584, '?' => 556,
        '@' => 1015, 'A' => 667, 'B' => 667, 'C' => 722, 'D' => 722, 'E' => 667, 'F' => 611, 'G' => 778,
        'H' => 722, 'I' => 278, 'J' => 500, 'K' => 667, 'L' => 556, 'M' => 833, 'N' => 722, 'O' => 778,
        'P' => 667, 'Q' => 778, 'R' => 722, 'S' => 667, 'T' => 611, 'U' => 722, 'V' => 667, 'W' => 944,
        'X' => 667, 'Y' => 667, 'Z' => 611, '[' => 278, '\\' => 278, ']' => 278, '^' => 469, '_' => 556,
        '`' => 333, 'a' => 556, 'b' => 556, 'c' => 500, 'd' => 556, 'e' => 556, 'f' => 278, 'g' => 556,
        'h' => 556, 'i' => 222, 'j' => 222, 'k' => 500, 'l' => 222, 'm' => 833, 'n' => 556, 'o' => 556,
        'p' => 556, 'q' => 556, 'r' => 333, 's' => 500, 't' => 278, 'u' => 556, 'v' => 500, 'w' => 722,
        'x' => 500, 'y' => 500, 'z' => 500, '{' => 334, '|' => 260, '}' => 334, '~' => 584,
    ];

    /** Default: A5 Landscape (210mm x 148mm = 595.28 x 419.53 pt). */
    public function __construct(float $widthPt = 595.28, float $heightPt = 419.53)
    {
        $this->w = $widthPt;
        $this->h = $heightPt;
    }

    private function y(float $top): float
    {
        return $this->h - $top;
    }

    private static function toWinAnsi(string $text): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        return $converted !== false ? $converted : $text;
    }

    private static function esc(string $winAnsi): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $winAnsi);
    }

    private static function stringWidth(string $winAnsi, float $size, string $font): float
    {
        $total = 0;
        $len   = strlen($winAnsi);
        for ($i = 0; $i < $len; $i++) {
            $ch = $winAnsi[$i];
            $total += self::WIDTH_MAP[$ch] ?? 556;
        }
        // Helvetica-Bold sedikit lebih lebar (~4%) dibanding Regular
        $factor = $font === 'F2' ? 1.04 : 1.0;
        return ($total / 1000.0) * $size * $factor;
    }

    public function setFillColor(int $r, int $g, int $b): void
    {
        $this->stream .= sprintf("%.3F %.3F %.3F rg\n", $r / 255, $g / 255, $b / 255);
    }

    public function setDrawColor(int $r, int $g, int $b): void
    {
        $this->stream .= sprintf("%.3F %.3F %.3F RG\n", $r / 255, $g / 255, $b / 255);
    }

    public function setTextColor(int $r, int $g, int $b): void
    {
        $this->setFillColor($r, $g, $b);
    }

    public function setLineWidth(float $w): void
    {
        $this->stream .= sprintf("%.2F w\n", $w);
    }

    public function setDash(float $dash = 0, float $gap = 0): void
    {
        if ($dash <= 0) {
            $this->stream .= "[] 0 d\n";
        } else {
            $this->stream .= sprintf("[%.2F %.2F] 0 d\n", $dash, $gap > 0 ? $gap : $dash);
        }
    }

    public function rect(float $x, float $top, float $w, float $h, string $style = 'S'): void
    {
        $op = match ($style) {
            'F'        => 'f',
            'FD', 'DF' => 'B',
            default    => 'S',
        };
        $this->stream .= sprintf("%.2F %.2F %.2F %.2F re %s\n", $x, $this->y($top + $h), $w, $h, $op);
    }

    /** Persegi sudut membulat (Bezier curve 4 sudut). */
    public function roundRect(float $x, float $top, float $w, float $h, float $r = 4.0, string $style = 'S'): void
    {
        $r = min($r, $w / 2, $h / 2);
        $k = 0.5522847498 * $r;
        $x0 = $x;
        $x1 = $x + $w;
        $yTop = $this->y($top);
        $yBot = $this->y($top + $h);

        $p = sprintf("%.2F %.2F m\n", $x0 + $r, $yTop);
        $p .= sprintf("%.2F %.2F l\n", $x1 - $r, $yTop);
        $p .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $x1 - $r + $k, $yTop, $x1, $yTop - $r + $k, $x1, $yTop - $r);
        $p .= sprintf("%.2F %.2F l\n", $x1, $yBot + $r);
        $p .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $x1, $yBot + $r - $k, $x1 - $r + $k, $yBot, $x1 - $r, $yBot);
        $p .= sprintf("%.2F %.2F l\n", $x0 + $r, $yBot);
        $p .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $x0 + $r - $k, $yBot, $x0, $yBot + $r - $k, $x0, $yBot + $r);
        $p .= sprintf("%.2F %.2F l\n", $x0, $yTop - $r);
        $p .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $x0, $yTop - $r + $k, $x0 + $r - $k, $yTop, $x0 + $r, $yTop);
        $op = match ($style) {
            'F'        => 'f',
            'FD', 'DF' => 'B',
            default    => 'S',
        };
        $this->stream .= $p . $op . "\n";
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.6): void
    {
        $this->stream .= sprintf("%.2F w %.2F %.2F m %.2F %.2F l S\n", $width, $x1, $this->y($y1), $x2, $this->y($y2));
    }

    /**
     * Tulis teks. $font: 'F1' (Helvetica), 'F2' (Helvetica-Bold), 'F3' (Helvetica-Oblique).
     * $align: 'L', 'C', 'R' (jika 'R' atau 'C', $x adalah posisi kanan/tengah).
     */
    public function text(float $x, float $top, string $text, float $size = 9.5, string $font = 'F1', string $align = 'L'): void
    {
        $winAnsi = self::toWinAnsi($text);
        if ($align === 'R') {
            $x -= self::stringWidth($winAnsi, $size, $font);
        } elseif ($align === 'C') {
            $x -= self::stringWidth($winAnsi, $size, $font) / 2;
        }
        $clean = self::esc($winAnsi);
        $this->stream .= sprintf("BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n", $font, $size, $x, $this->y($top), $clean);
    }

    /** Bangun binary PDF 1.4. */
    public function output(): string
    {
        $objs = [];
        $objs[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objs[2] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
        $objs[3] = sprintf(
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 4 0 R /F2 5 0 R /F3 6 0 R >> >> /Contents 7 0 R >>",
            $this->w, $this->h
        );
        $objs[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
        $objs[5] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";
        $objs[6] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>";
        $objs[7] = "<< /Length " . strlen($this->stream) . " >>\nstream\n" . $this->stream . "endstream";

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objs as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
        }
        $xrefPos = strlen($pdf);
        $count   = count($objs) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";
        return $pdf;
    }

    public function save(string $path): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        file_put_contents($path, $this->output(), LOCK_EX);
    }
}
