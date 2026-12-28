<?php
/**
 * AttendanceHelper — Utilitas parsing tanggal/jam absen, pencocokan shift,
 * perhitungan keterlambatan/pulang cepat, serta sinkronisasi skema ringan.
 */

declare(strict_types=1);

if (!defined('HRIS_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class AttendanceHelper
{
    /** Jam standar per nama shift (bisa di-override saat import). */
    public const SHIFT_HOURS = [
        'pagi'   => ['07:00', '15:00'],
        'siang'  => ['14:00', '22:00'],
        'middle' => ['10:00', '18:00'],
        'full'   => ['08:00', '20:00'],
    ];

    /** Pastikan tabel attendances sudah mendukung status 'tidak_lengkap' & kolom 'notes'. */
    public static function ensureSchema(PDO $pdo): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        try {
            $col = $pdo->query("SHOW COLUMNS FROM attendances LIKE 'status'")->fetch();
            if ($col && !str_contains((string) $col['Type'], 'tidak_lengkap')) {
                $pdo->exec("ALTER TABLE attendances MODIFY `status` ENUM('hadir','terlambat','tidak_lengkap','izin','sakit','cuti','alpa','libur') NOT NULL DEFAULT 'hadir'");
            }
            $notes = $pdo->query("SHOW COLUMNS FROM attendances LIKE 'notes'")->fetch();
            if (!$notes) {
                $pdo->exec("ALTER TABLE attendances ADD COLUMN `notes` VARCHAR(255) NULL AFTER `source_file`");
            }
        } catch (Throwable) {
            // Abaikan jika user DB tidak punya izin ALTER
        }
    }

    /**
     * Parse string tanggal/timestamp menjadi ['date' => 'Y-m-d', 'time' => 'H:i:s'|null].
     */
    public static function parseDateTime(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return ['date' => null, 'time' => null];
        }

        // Format: YYYY-MM-DD [HH:MM[:SS]]
        if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})(?:[ T](\d{1,2}:\d{2}(?::\d{2})?))?/', $raw, $m)) {
            $d = sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
            return ['date' => valid_date($d) ? $d : null, 'time' => isset($m[4]) ? self::normalizeTime($m[4]) : null];
        }
        // Format: DD/MM/YYYY [HH:MM[:SS]] atau DD-MM-YYYY
        if (preg_match('/^(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})(?:[ T](\d{1,2}:\d{2}(?::\d{2})?))?/', $raw, $m)) {
            $d = sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
            return ['date' => valid_date($d) ? $d : null, 'time' => isset($m[4]) ? self::normalizeTime($m[4]) : null];
        }
        // Fallback strtotime
        $ts = strtotime($raw);
        if ($ts !== false) {
            $hasTime = (bool) preg_match('/\d{1,2}:\d{2}/', $raw);
            return ['date' => date('Y-m-d', $ts), 'time' => $hasTime ? date('H:i:s', $ts) : null];
        }
        return ['date' => null, 'time' => null];
    }

    /** Parse jam ('08:05', '8:5', '08:05:12', atau timestamp '2026-12-01 08:05:00') -> 'HH:MM:SS'|null. */
    public static function normalizeTime(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === '-' || $raw === '00:00:00') {
            return null;
        }
        if (preg_match('/(\d{1,2}):(\d{2})(?::(\d{2}))?/', $raw, $m)) {
            $h = (int) $m[1];
            $i = (int) $m[2];
            $s = isset($m[3]) ? (int) $m[3] : 0;
            if ($h >= 0 && $h <= 23 && $i >= 0 && $i <= 59 && $s >= 0 && $s <= 59) {
                return sprintf('%02d:%02d:%02d', $h, $i, $s);
            }
        }
        return null;
    }

    /** Tentukan jam shift (masuk, pulang) dari nama shift di tabel schedules atau jam default. */
    public static function resolveShiftHours(?string $shiftName, string $defaultIn, string $defaultOut): array
    {
        if ($shiftName) {
            // Jika nama shift mengandung rentang jam langsung, mis. "Pagi (07:00-15:00)"
            if (preg_match('/(\d{1,2}:\d{2})\s*[-–]\s*(\d{1,2}:\d{2})/', $shiftName, $m)) {
                return [self::normalizeTime($m[1]) ?? $defaultIn, self::normalizeTime($m[2]) ?? $defaultOut];
            }
            $low = strtolower($shiftName);
            foreach (self::SHIFT_HOURS as $key => [$in, $out]) {
                if (str_contains($low, $key)) {
                    return [$in . ':00', $out . ':00'];
                }
            }
        }
        return [self::normalizeTime($defaultIn) ?? '08:00:00', self::normalizeTime($defaultOut) ?? '16:00:00'];
    }

    /** Hitung late_minutes, early_leave_minutes, dan status ('hadir' | 'terlambat' | 'tidak_lengkap'). */
    public static function evaluate(?string $clockIn, ?string $clockOut, string $shiftIn, string $shiftOut, int $tolerance): array
    {
        $late  = 0;
        $early = 0;

        if ($clockIn !== null) {
            $diffIn = (int) floor((strtotime('2000-01-01 ' . $clockIn) - strtotime('2000-01-01 ' . $shiftIn)) / 60);
            if ($diffIn > 0) {
                $late = $diffIn;
            }
        }
        if ($clockOut !== null) {
            $diffOut = (int) floor((strtotime('2000-01-01 ' . $shiftOut) - strtotime('2000-01-01 ' . $clockOut)) / 60);
            if ($diffOut > 0) {
                $early = $diffOut;
            }
        }

        if ($clockIn === null || $clockOut === null) {
            $status = 'tidak_lengkap';
        } elseif ($late > $tolerance) {
            $status = 'terlambat';
        } else {
            $status = 'hadir';
        }

        return ['late_minutes' => $late, 'early_leave_minutes' => $early, 'status' => $status];
    }

    public static function statusBadge(string $status): string
    {
        $map = [
            'hadir'         => ['success',   'Hadir'],
            'terlambat'     => ['warning',   'Terlambat'],
            'tidak_lengkap' => ['danger',    'Tidak Lengkap'],
            'izin'          => ['info',      'Izin'],
            'sakit'         => ['info',      'Sakit'],
            'cuti'          => ['info',      'Cuti'],
            'alpa'          => ['danger',    'Alpa'],
            'libur'         => ['secondary', 'Libur'],
        ];
        [$cls, $label] = $map[$status] ?? ['secondary', ucfirst($status)];
        return '<span class="badge-soft badge-soft-' . $cls . '">' . e($label) . '</span>';
    }
}
