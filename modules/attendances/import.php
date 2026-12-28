<?php
/**
 * Import File Excel (.xlsx) / CSV Mesin Absen (Khusus Admin DC).
 * Alur 2 Tahap:
 *   1. Upload file ke temp/ (maks 5 MB)
 *   2. Smart Column Mapping, Preview (50 baris) & Simpan (Upsert) ke tabel attendances
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc');
require_once __DIR__ . '/../../libs/SimpleXLSXReader.php';
require_once __DIR__ . '/AttendanceHelper.php';

$pdo = db();
AttendanceHelper::ensureSchema($pdo);

$sessionKey = '_att_import';

function cleanup_temp_import(?array $meta): void
{
    if (!empty($meta['path']) && is_file($meta['path'])) {
        @unlink($meta['path']);
    }
    unset($_SESSION['_att_import']);
}

/* ---------- Batal / Reset upload ---------- */
if (input('reset') === '1') {
    cleanup_temp_import($_SESSION[$sessionKey] ?? null);
    redirect('modules/attendances/import.php');
}

/* ---------- Tahap 1: Upload File ---------- */
if (is_post() && input('step') === 'upload') {
    verify_csrf();
    cleanup_temp_import($_SESSION[$sessionKey] ?? null);

    if (empty($_FILES['file']['name']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        flash('danger', 'Pilih file .xlsx atau .csv yang valid untuk diunggah.');
        redirect('modules/attendances/import.php');
    }
    $file = $_FILES['file'];
    $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'csv', 'txt'], true)) {
        flash('danger', 'Format file harus .xlsx atau .csv.');
        redirect('modules/attendances/import.php');
    }
    if ($file['size'] > 5 * 1024 * 1024) {
        flash('danger', 'Ukuran file maksimal 5 MB.');
        redirect('modules/attendances/import.php');
    }

    if (!is_dir(TEMP_PATH)) {
        @mkdir(TEMP_PATH, 0755, true);
    }
    $tmpName = uniqid('att_', true) . '.' . $ext;
    $dest    = TEMP_PATH . '/' . $tmpName;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        flash('danger', 'Gagal menyimpan file sementara di folder temp/.');
        redirect('modules/attendances/import.php');
    }

    try {
        $rows = SimpleXLSXReader::parse($dest, $ext);
        if (count($rows) < 2) {
            @unlink($dest);
            flash('warning', 'File kosong atau hanya berisi header.');
            redirect('modules/attendances/import.php');
        }
    } catch (Throwable $e) {
        @unlink($dest);
        flash('danger', 'Gagal membaca file: ' . $e->getMessage());
        redirect('modules/attendances/import.php');
    }

    $_SESSION[$sessionKey] = [
        'path'      => $dest,
        'orig_name' => basename($file['name']),
        'ext'       => $ext,
        'rows'      => count($rows),
    ];
    redirect('modules/attendances/import.php');
}

/* ---------- Helper parsing baris sesuai mapping ---------- */
function build_import_records(array $rows, array $cfg, array $empByPin): array
{
    $dataRows = $cfg['has_header'] ? array_slice($rows, 1) : $rows;
    $rawMode  = $cfg['auto_merge'];
    $colPin   = $cfg['col_pin'];
    $colDate  = $cfg['col_date'];
    $colIn    = $cfg['col_in'];
    $colOut   = $cfg['col_out'];

    $grouped  = []; // key: pin|date
    $unmatchedPins = [];
    $invalidCount  = 0;

    foreach ($dataRows as $r) {
        $pin = trim((string) ($r[$colPin] ?? ''));
        if ($pin === '') {
            $invalidCount++;
            continue;
        }
        // Normalisasi angka float dari Excel (mis. "1001.0" -> "1001")
        if (preg_match('/^(\d+)\.0+$/', $pin, $pm)) {
            $pin = $pm[1];
        }

        $dtRaw = trim((string) ($r[$colDate] ?? ''));
        $dt    = AttendanceHelper::parseDateTime($dtRaw);
        $date  = $dt['date'];
        if (!$date) {
            $invalidCount++;
            continue;
        }

        $emp = $empByPin[$pin] ?? null;
        if (!$emp) {
            $unmatchedPins[$pin] = ($unmatchedPins[$pin] ?? 0) + 1;
        }

        $key = $pin . '|' . $date;
        if ($rawMode) {
            // 1 baris = 1 scan; ambil jam dari col_in jika dipilih, atau dari timestamp tanggal
            $scanTime = ($colIn >= 0 ? AttendanceHelper::normalizeTime((string) ($r[$colIn] ?? '')) : null)
                ?? $dt['time'];
            if (!$scanTime) {
                $invalidCount++;
                continue;
            }
            if (!isset($grouped[$key])) {
                $grouped[$key] = ['pin' => $pin, 'emp' => $emp, 'date' => $date, 'scans' => []];
            }
            $grouped[$key]['scans'][] = $scanTime;
        } else {
            $in  = $colIn >= 0 ? AttendanceHelper::normalizeTime((string) ($r[$colIn] ?? '')) : $dt['time'];
            $out = $colOut >= 0 ? AttendanceHelper::normalizeTime((string) ($r[$colOut] ?? '')) : null;
            if (!isset($grouped[$key])) {
                $grouped[$key] = ['pin' => $pin, 'emp' => $emp, 'date' => $date, 'clock_in' => $in, 'clock_out' => $out];
            } else {
                if ($in && (!$grouped[$key]['clock_in'] || $in < $grouped[$key]['clock_in'])) {
                    $grouped[$key]['clock_in'] = $in;
                }
                if ($out && (!$grouped[$key]['clock_out'] || $out > $grouped[$key]['clock_out'])) {
                    $grouped[$key]['clock_out'] = $out;
                }
            }
        }
    }

    $records = [];
    foreach ($grouped as $g) {
        if ($rawMode) {
            sort($g['scans']);
            $clockIn  = $g['scans'][0] ?? null;
            $clockOut = count($g['scans']) > 1 ? $g['scans'][count($g['scans']) - 1] : null;
        } else {
            $clockIn  = $g['clock_in'];
            $clockOut = $g['clock_out'];
        }
        $records[] = [
            'pin'       => $g['pin'],
            'emp'       => $g['emp'],
            'date'      => $g['date'],
            'clock_in'  => $clockIn,
            'clock_out' => $clockOut,
        ];
    }

    usort($records, static fn($a, $b) => strcmp($a['date'], $b['date']) ?: strcmp($a['pin'], $b['pin']));
    return ['records' => $records, 'unmatched' => $unmatchedPins, 'invalid' => $invalidCount];
}

/* ---------- Load file sementara jika sudah diunggah ---------- */
$meta = $_SESSION[$sessionKey] ?? null;
$rows = [];
$headers = [];
if ($meta && is_file($meta['path'])) {
    try {
        $rows    = SimpleXLSXReader::parse($meta['path'], $meta['ext']);
        $headers = $rows[0] ?? [];
    } catch (Throwable $e) {
        cleanup_temp_import($meta);
        $meta = null;
        flash('danger', 'File sementara tidak dapat dibaca: ' . $e->getMessage());
    }
}

// Auto-deteksi kolom dari header
function guess_col(array $headers, array $keywords, int $fallback = -1): int
{
    foreach ($headers as $idx => $h) {
        $low = strtolower($h);
        foreach ($keywords as $kw) {
            if (str_contains($low, $kw)) {
                return (int) $idx;
            }
        }
    }
    return $fallback;
}

$cfg = [
    'has_header'  => is_post() ? isset($_POST['has_header']) : true,
    'col_pin'     => is_post() ? (int) input('col_pin', 0) : guess_col($headers, ['pin', 'id', 'finger', 'ac-no', 'nik'], 0),
    'col_date'    => is_post() ? (int) input('col_date', 1) : guess_col($headers, ['tgl', 'tanggal', 'date', 'waktu', 'time'], 1),
    'col_in'      => is_post() ? (int) input('col_in', -1) : guess_col($headers, ['masuk', 'in', 'scan', 'check in', 'jam'], count($headers) > 2 ? 2 : -1),
    'col_out'     => is_post() ? (int) input('col_out', -1) : guess_col($headers, ['pulang', 'keluar', 'out', 'check out'], count($headers) > 3 ? 3 : -1),
    'auto_merge'  => is_post() ? isset($_POST['auto_merge']) : false,
    'skip_unreg'  => is_post() ? isset($_POST['skip_unreg']) : true,
    'default_in'  => (string) input('default_in', '08:00'),
    'default_out' => (string) input('default_out', '16:00'),
    'tolerance'   => max(0, min(120, (int) input('tolerance', 5))),
];

// Map PIN mesin -> karyawan
$empByPin = [];
foreach ($pdo->query("SELECT id, nik, pin_mesin, full_name FROM employees WHERE pin_mesin IS NOT NULL AND pin_mesin <> ''")->fetchAll() as $e) {
    $empByPin[trim((string) $e['pin_mesin'])] = $e;
}

$preview = null;
if ($meta && $rows) {
    $preview = build_import_records($rows, $cfg, $empByPin);
}

/* ---------- Tahap 2: Proses & Simpan ke Database ---------- */
if (is_post() && input('step') === 'commit' && $meta && $preview) {
    verify_csrf();
    $records = $preview['records'];

    if (!$cfg['skip_unreg'] && !empty($preview['unmatched'])) {
        flash('warning', 'Masih ada ' . count($preview['unmatched']) . ' PIN belum terdaftar. Centang "Skip PIN belum terdaftar" atau daftarkan PIN terlebih dahulu.');
    } else {
        // Ambil jadwal relevan untuk pencocokan shift
        $empIds = [];
        $dates  = [];
        foreach ($records as $rec) {
            if ($rec['emp']) {
                $empIds[(int) $rec['emp']['id']] = true;
                $dates[$rec['date']] = true;
            }
        }
        $scheduleMap = [];
        if ($empIds && $dates) {
            $minD = min(array_keys($dates));
            $maxD = max(array_keys($dates));
            $in   = implode(',', array_fill(0, count($empIds), '?'));
            $stS  = $pdo->prepare("SELECT employee_id, work_date, shift_name FROM schedules WHERE employee_id IN ($in) AND work_date BETWEEN ? AND ?");
            $stS->execute([...array_keys($empIds), $minD, $maxD]);
            foreach ($stS->fetchAll() as $s) {
                $scheduleMap[(int) $s['employee_id']][$s['work_date']] = $s['shift_name'];
            }
        }

        $upsert = $pdo->prepare(
            'INSERT INTO attendances (employee_id, work_date, clock_in, clock_out, late_minutes, early_leave_minutes, status, source_file)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               clock_in = VALUES(clock_in),
               clock_out = VALUES(clock_out),
               late_minutes = VALUES(late_minutes),
               early_leave_minutes = VALUES(early_leave_minutes),
               status = VALUES(status),
               source_file = VALUES(source_file)'
        );

        $saved   = 0;
        $skipped = 0;
        $pdo->beginTransaction();
        try {
            foreach ($records as $rec) {
                if (!$rec['emp']) {
                    $skipped++;
                    continue;
                }
                $empId = (int) $rec['emp']['id'];
                $shiftName = $scheduleMap[$empId][$rec['date']] ?? null;
                [$shiftIn, $shiftOut] = AttendanceHelper::resolveShiftHours($shiftName, $cfg['default_in'], $cfg['default_out']);
                $eval = AttendanceHelper::evaluate($rec['clock_in'], $rec['clock_out'], $shiftIn, $shiftOut, $cfg['tolerance']);

                $upsert->execute([
                    $empId, $rec['date'], $rec['clock_in'], $rec['clock_out'],
                    $eval['late_minutes'], $eval['early_leave_minutes'], $eval['status'], $meta['orig_name'],
                ]);
                $saved++;
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            error_log('[attendances.import] ' . $ex->getMessage());
            flash('danger', 'Gagal menyimpan data absensi: ' . (DEV_MODE ? $ex->getMessage() : 'terjadi kesalahan.'));
            redirect('modules/attendances/import.php');
        }

        write_log('attendance', "IMPORT file={$meta['orig_name']} saved={$saved} skipped={$skipped} by=" . current_user()['username']);
        cleanup_temp_import($meta); // Hapus file sementara di temp/
        flash('success', "Import selesai: {$saved} data absensi disimpan" . ($skipped ? ", {$skipped} baris PIN belum terdaftar dilewati." : '.'));
        redirect('modules/attendances/index.php');
    }
}

$pageTitle  = 'Import Mesin Absen';
$activeMenu = 'attendance';
require __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0">Import Data Mesin Absen</h2>
        <p class="text-muted small mb-0">Mendukung file <code>.xlsx</code> dan <code>.csv</code> (maks. 5 MB)</p>
    </div>
    <a href="<?= e(url('modules/attendances/index.php')) ?>" class="btn btn-light btn-sm rounded-pill px-3"><i class="bi bi-arrow-left me-1"></i>Kembali ke Rekap</a>
</div>

<?php if (!$meta): ?>
    <!-- ===================== TAHAP 1: UPLOAD ===================== -->
    <div class="card-soft mx-auto" style="max-width:640px">
        <div class="card-header"><i class="bi bi-cloud-arrow-up me-1 text-primary"></i> Tahap 1 — Unggah File Export Mesin Absen</div>
        <div class="card-body">
            <form method="post" enctype="multipart/form-data" class="needs-validation" novalidate data-once>
                <?= csrf_field() ?>
                <input type="hidden" name="step" value="upload">
                <div class="mb-3">
                    <label class="form-label required" for="attFile">Pilih File (.xlsx / .csv)</label>
                    <input type="file" class="form-control" id="attFile" name="file" accept=".xlsx,.csv,.txt" required>
                    <div class="form-text">Contoh kolom: <code>PIN, Tanggal, Jam Masuk, Jam Pulang</code> atau log mentah <code>PIN, Timestamp</code>.</div>
                </div>
                <button type="submit" class="btn btn-primary rounded-pill px-4"><i class="bi bi-upload me-1"></i>Unggah &amp; Lanjut Mapping</button>
            </form>
        </div>
    </div>
<?php else: ?>
    <!-- ===================== TAHAP 2: MAPPING & PREVIEW ===================== -->
    <form method="post" id="mappingForm">
        <?= csrf_field() ?>
        <div class="card-soft mb-3">
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                <span><i class="bi bi-sliders me-1 text-primary"></i> Tahap 2 — Smart Column Mapping (<code><?= e($meta['orig_name']) ?></code> &middot; <?= number_format($meta['rows']) ?> baris)</span>
                <a href="<?= e(url('modules/attendances/import.php?reset=1')) ?>" class="btn btn-light btn-sm rounded-pill px-3">Ganti File</a>
            </div>
            <div class="card-body">
                <div class="row g-3 mb-3">
                    <?php
                    $colSelect = static function (string $name, string $label, int $selected, bool $required = false) use ($headers): void {
                        echo '<div class="col-md-3 col-6"><label class="form-label' . ($required ? ' required' : '') . '">' . e($label) . '</label>';
                        echo '<select name="' . e($name) . '" class="form-select form-select-sm">';
                        if (!$required) echo '<option value="-1">— Tidak ada / Gabung di Tanggal —</option>';
                        foreach ($headers as $idx => $h) {
                            $sel = $idx === $selected ? ' selected' : '';
                            echo '<option value="' . $idx . '"' . $sel . '>Kolom ' . ($idx + 1) . ': ' . e($h ?: '(kosong)') . '</option>';
                        }
                        echo '</select></div>';
                    };
                    $colSelect('col_pin', 'PIN Mesin', $cfg['col_pin'], true);
                    $colSelect('col_date', 'Tanggal / Timestamp', $cfg['col_date'], true);
                    $colSelect('col_in', 'Jam Masuk / Scan', $cfg['col_in'], false);
                    $colSelect('col_out', 'Jam Pulang', $cfg['col_out'], false);
                    ?>
                </div>

                <div class="row g-3 align-items-end mb-3">
                    <div class="col-md-3 col-6">
                        <label class="form-label">Jam Masuk Default</label>
                        <input type="time" name="default_in" class="form-control form-control-sm" value="<?= e($cfg['default_in']) ?>">
                    </div>
                    <div class="col-md-3 col-6">
                        <label class="form-label">Jam Pulang Default</label>
                        <input type="time" name="default_out" class="form-control form-control-sm" value="<?= e($cfg['default_out']) ?>">
                    </div>
                    <div class="col-md-2 col-6">
                        <label class="form-label">Toleransi (menit)</label>
                        <input type="number" name="tolerance" class="form-control form-control-sm" min="0" max="120" value="<?= (int) $cfg['tolerance'] ?>">
                    </div>
                    <div class="col-md-4 col-6 text-md-end">
                        <button type="submit" name="step" value="preview" class="btn btn-soft btn-sm rounded-pill px-3"><i class="bi bi-arrow-clockwise me-1"></i>Perbarui Preview</button>
                    </div>
                </div>

                <div class="d-flex flex-wrap gap-4 small">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="has_header" id="hasHeader" value="1" <?= $cfg['has_header'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="hasHeader">Baris pertama adalah header</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="auto_merge" id="autoMerge" value="1" <?= $cfg['auto_merge'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="autoMerge">Auto-gabung jam scan pertama sebagai Masuk &amp; scan terakhir sebagai Pulang per PIN per tanggal</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="skip_unreg" id="skipUnreg" value="1" <?= $cfg['skip_unreg'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="skipUnreg">Skip PIN belum terdaftar</label>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($preview): ?>
            <?php if (!empty($preview['unmatched'])): ?>
                <div class="alert alert-warning alert-soft d-flex flex-wrap align-items-center justify-content-between gap-2 small">
                    <div>
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        <strong><?= count($preview['unmatched']) ?> PIN belum terdaftar</strong> di Master Karyawan:
                        <code><?= e(implode(', ', array_slice(array_keys($preview['unmatched']), 0, 15))) ?><?= count($preview['unmatched']) > 15 ? ', ...' : '' ?></code>
                    </div>
                    <button type="button" class="btn btn-sm btn-warning rounded-pill px-3" onclick="document.getElementById('skipUnreg').checked=true; window.appToast('Opsi Skip PIN belum terdaftar diaktifkan.');">
                        Skip PIN belum terdaftar
                    </button>
                </div>
            <?php endif; ?>

            <div class="card-soft">
                <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <span>Preview Data (menampilkan maks. 50 dari <?= count($preview['records']) ?> record<?= $preview['invalid'] ? ", {$preview['invalid']} baris dilewati" : '' ?>)</span>
                    <button type="submit" name="step" value="commit" class="btn btn-primary rounded-pill px-4">
                        <i class="bi bi-check2-circle me-1"></i>Proses &amp; Simpan ke Database
                    </button>
                </div>
                <div class="table-responsive">
                    <table class="table table-modern">
                        <thead>
                        <tr>
                            <th>PIN</th>
                            <th>Karyawan</th>
                            <th>Tanggal</th>
                            <th>Jam Masuk</th>
                            <th>Jam Pulang</th>
                            <th>Status Pencocokan</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach (array_slice($preview['records'], 0, 50) as $rec): ?>
                            <tr>
                                <td class="font-monospace"><?= e($rec['pin']) ?></td>
                                <td><?= $rec['emp'] ? e($rec['emp']['full_name']) : '<span class="text-danger">Belum terdaftar</span>' ?></td>
                                <td><?= e(tgl_id($rec['date'], true)) ?></td>
                                <td class="font-monospace"><?= e($rec['clock_in'] ? substr($rec['clock_in'], 0, 5) : '-') ?></td>
                                <td class="font-monospace"><?= e($rec['clock_out'] ? substr($rec['clock_out'], 0, 5) : '-') ?></td>
                                <td>
                                    <?php if (!$rec['emp']): ?>
                                        <span class="badge-soft badge-soft-danger">PIN Baru</span>
                                    <?php elseif (!$rec['clock_in'] || !$rec['clock_out']): ?>
                                        <span class="badge-soft badge-soft-warning">Tidak Lengkap</span>
                                    <?php else: ?>
                                        <span class="badge-soft badge-soft-success">Siap Simpan</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </form>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
