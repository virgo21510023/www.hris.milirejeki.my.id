<?php
/**
 * SimplePDF — Generator PDF 1.4 ringan (pure PHP, tanpa Composer/ekstensi tambahan).
 * Mendukung A5 Landscape (595.28 x 419.53 pt), teks, garis, kotak isi warna, & tabel.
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

    private static function esc(string $text): string
    {
        // Konversi UTF-8 ke WinAnsi / ASCII aman untuk font Type1 standar
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        $s = $converted !== false ? $converted : $text;
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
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

    public function rect(float $x, float $top, float $w, float $h, string $style = 'S'): void
    {
        $op = match ($style) {
            'F'  => 'f',
            'FD', 'DF' => 'B',
            default => 'S',
        };
        $this->stream .= sprintf("%.2F %.2F %.2F %.2F re %s\n", $x, $this->y($top + $h), $w, $h, $op);
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.6): void
    {
        $this->stream .= sprintf("%.2F w %.2F %.2F m %.2F %.2F l S\n", $width, $x1, $this->y($y1), $x2, $this->y($y2));
    }

    /**
     * Tulis teks. $font: 'F1' (Helvetica), 'F2' (Helvetica-Bold).
     * $align: 'L', 'C', 'R' (jika 'R' atau 'C', $x adalah posisi kanan/tengah).
     */
    public function text(float $x, float $top, string $text, float $size = 9.5, string $font = 'F1', string $align = 'L'): void
    {
        $clean = self::esc($text);
        // Estimasi lebar teks Helvetica rata-rata ~0.52 * size per karakter
        $approxW = strlen($text) * $size * 0.50;
        if ($align === 'R') {
            $x -= $approxW;
        } elseif ($align === 'C') {
            $x -= $approxW / 2;
        }
        $this->stream .= sprintf("BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n", $font, $size, $x, $this->y($top), $clean);
    }

    /** Bangun binary PDF 1.4. */
    public function output(): string
    {
        $objs = [];
        $objs[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objs[2] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
        $objs[3] = sprintf(
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>",
            $this->w, $this->h
        );
        $objs[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
        $objs[5] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";
        $objs[6] = "<< /Length " . strlen($this->stream) . " >>\nstream\n" . $this->stream . "endstream";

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
