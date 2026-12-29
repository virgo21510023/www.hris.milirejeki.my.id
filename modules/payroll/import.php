<?php
/**
 * Import File Excel (.xlsx) / CSV Keuangan & Kalkulasi Payroll Otomatis (Khusus Admin DC).
 * Mendukung:
 *  - Multi-sheet workbook Google Workspace (`slip_gaji_email.xlsx`) dengan pemilihan sheet otomatis.
 *  - Preset otomatis **Format Slip Gaji Mili Rejeki** (tanpa perlu remap kolom ulang setiap bulan).
 *  - Mode Mapping Manual sebagai cadangan untuk format Excel/CSV lainnya.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc');
require_once __DIR__ . '/../../libs/SimpleXLSXReader.php';
require_once __DIR__ . '/PayrollHelper.php';

$pdo = db();
PayrollHelper::ensureSchema($pdo);
$sessionKey = '_pay_import';

function cleanup_pay_temp(?array $meta): void
{
    if (!empty($meta['path']) && is_file($meta['path'])) {
        @unlink($meta['path']);
    }
    unset($_SESSION['_pay_import']);
}

function parse_money(string $raw): float
{
    $s = trim($raw);
    if ($s === '' || $s === '-' || str_starts_with($s, '#')) {
        return 0.0;
    }
    // Tangani notasi ilmiah Excel seperti "1.055E7" atau "1.05396939E7"
    if (is_numeric($s)) {
        return max(0.0, (float) $s);
    }
    // Hapus Rp, spasi, dan karakter non-angka
    $s = preg_replace('/[^0-9,.\-]/', '', $s);
    if ($s === '' || $s === '-') {
        return 0.0;
    }
    // Format Indonesia "3.500.000,00" -> "3500000.00"
    if (preg_match('/^\-?\d{1,3}(\.\d{3})+(,\d+)?$/', $s)) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } elseif (preg_match('/^\-?\d{1,3}(,\d{3})+(\.\d+)?$/', $s)) {
        $s = str_replace(',', '', $s);
    } else {
        $s = str_replace(',', '.', $s);
    }
    return max(0.0, (float) $s);
}

function clean_email(string $raw): string
{
    $e = trim($raw);
    if ($e === '' || str_starts_with($e, '#')) {
        return '';
    }
    return filter_var($e, FILTER_VALIDATE_EMAIL) ? strtolower($e) : '';
}

function norm_header(string $h): string
{
    return preg_replace('/\s+/', ' ', strtoupper(trim($h)));
}

/**
 * Deteksi apakah baris header mengikuti Format Slip Gaji Mili Rejeki (Google Workspace).
 * Mengembalikan map kolom (0-based index) atau null jika tidak cocok.
 */
function detect_mr_template(array $headers): ?array
{
    if (!$headers) return null;
    $norm = array_map('norm_header', $headers);
    $find = static function (array $candidates) use ($norm): int {
        foreach ($candidates as $cand) {
            foreach ($norm as $i => $h) {
                if ($h === $cand) return (int) $i;
            }
        }
        return -1;
    };

    $idxId   = $find(['ID PEGAWAI', 'NIK']);
    $idxName = $find(['NAMA PEGAWAI', 'NAMA LENGKAP']);
    $idxThp  = $find(['TOTAL THP', 'TOTAL (THP)']);
    $idxGp   = $find(['GP', 'GAJI POKOK']);

    if (($idxId < 0 && $idxName < 0) || $idxThp < 0 || $idxGp < 0) {
        return null;
    }

    $idxLembur = $find(['LEMBUR']);
    $idxLemburNom = $find(['NOMINAL LEMBUR']);
    if ($idxLemburNom < 0 && $idxLembur >= 0 && isset($norm[$idxLembur + 1]) && $norm[$idxLembur + 1] === '') {
        // Pada template Google Workspace, kolom tepat setelah LEMBUR (header kosong) adalah Nominal Lembur (Rp)
        $idxLemburNom = $idxLembur + 1;
    }

    return [
        'penempatan'   => $find(['PENEMPATAN', 'TOKO/CABANG']),
        'id_pegawai'   => $idxId,
        'nama'         => $idxName,
        'email'        => $find(['EMAIL', 'ALAMAT EMAIL']),
        'jabatan'      => $find(['JABATAN']),
        'status'       => $find(['STATUS']),
        'kategori'     => $find(['KATEGORI']),
        'izin'         => $find(['IZIN']),
        'kehadiran'    => $find(['KEHADIRAN']),
        'gp_awal'      => $find(['GP SEBELUM PERIZINAN']),
        'gp'           => $idxGp,
        'bonus'        => $find(['BONUS']),
        'insentif_pa'  => $find(['INSENTIF PESAN ANTAR']),
        'lembur_hari'  => $idxLembur,
        'lembur_nom'   => $idxLemburNom,
        'transport'    => $find(['TRANSPORT']),
        'tj_keluarga'  => $find(['TUNJANGAN KELUARGA']),
        'tj_admin'     => $find(['TUNJANGAN ADMIN']),
        'bpjs'         => $find(['BPJS', 'POTONGAN BPJS']),
        'tabungan'     => $find(['TABUNGAN']),
        'gaji_sebelum' => $find(['GAJI SEBELUM POTONGAN']),
        'kasbon'       => $find(['KASBON']),
        'total_thp'    => $idxThp,
    ];
}

/**
 * Cari sheet terbaik dari workbook berdasarkan bulan/tahun yang dipilih atau struktur header.
 */
function pick_best_sheet(string $path, array $sheets, int $month, int $year): ?string
{
    if (!$sheets) return null;
    $monthTokens = [
        1  => ['JAN', 'JANUARI'],
        2  => ['FEB', 'FEBRUARI'],
        3  => ['MAR', 'MARET'],
        4  => ['APR', 'APRIL'],
        5  => ['MEI', 'MAY'],
        6  => ['JUN', 'JUNI'],
        7  => ['JUL', 'JULI'],
        8  => ['AGUSTUS', 'AGT', 'AUG', 'AG'],
        9  => ['SEPT', 'SEP', 'SEPTEMBER'],
        10 => ['OKT', 'OCT', 'OKTOBER'],
        11 => ['NOV', 'NOVEMBER'],
        12 => ['DES', 'DEC', 'DESEMBER'],
    ];
    $yy = substr((string) $year, -2);
    $toks = $monthTokens[$month] ?? [];

    // 1. Prioritas: nama sheet mengandung bulan + 2 digit tahun (mis. SLIP_NOV26, SLIP_GAJI_OKT26)
    foreach ($sheets as $s) {
        $up = strtoupper($s['name']);
        if (str_contains($up, 'SALINAN') || str_contains($up, 'TES')) continue;
        foreach ($toks as $t) {
            if (preg_match('/(^|[^A-Z])' . preg_quote($t, '/') . $yy . '([^0-9]|$)/', $up)) {
                return $s['name'];
            }
        }
    }

    // 2. Fallback: sheet pertama yang headernya cocok Format Mili Rejeki
    foreach ($sheets as $s) {
        try {
            $sample = SimpleXLSXReader::parse($path, 'xlsx', $s['name']);
            if ($sample && detect_mr_template($sample[0] ?? []) !== null) {
                return $s['name'];
            }
        } catch (Throwable) {
        }
    }

    return $sheets[0]['name'];
}

if (input('reset') === '1') {
    cleanup_pay_temp($_SESSION[$sessionKey] ?? null);
    redirect('modules/payroll/import.php');
}

/* ---------- Tahap 1: Upload File & Pilih Periode ---------- */
if (is_post() && input('step') === 'upload') {
    verify_csrf();
    cleanup_pay_temp($_SESSION[$sessionKey] ?? null);

    $month = max(1, min(12, (int) input('period_month', date('n'))));
    $year  = max(2020, min(2035, (int) input('period_year', date('Y'))));

    if (empty($_FILES['file']['name']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        flash('danger', 'Pilih file .xlsx atau .csv yang valid.');
        redirect('modules/payroll/import.php');
    }
    $file = $_FILES['file'];
    $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'csv', 'txt'], true)) {
        flash('danger', 'Format file harus .xlsx atau .csv.');
        redirect('modules/payroll/import.php');
    }
    if ($file['size'] > 10 * 1024 * 1024) {
        flash('danger', 'Ukuran file maksimal 10 MB.');
        redirect('modules/payroll/import.php');
    }

    if (!is_dir(TEMP_PATH)) @mkdir(TEMP_PATH, 0755, true);
    $dest = TEMP_PATH . '/' . uniqid('pay_', true) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        flash('danger', 'Gagal menyimpan file sementara.');
        redirect('modules/payroll/import.php');
    }

    try {
        $sheets = $ext === 'xlsx' ? SimpleXLSXReader::listSheets($dest) : [];
        $activeSheet = $ext === 'xlsx' ? pick_best_sheet($dest, $sheets, $month, $year) : null;
        $rows = SimpleXLSXReader::parse($dest, $ext, $activeSheet);
        if (count($rows) < 2) {
            @unlink($dest);
            flash('warning', 'Sheet terpilih kosong atau hanya berisi header.');
            redirect('modules/payroll/import.php');
        }
    } catch (Throwable $e) {
        @unlink($dest);
        flash('danger', 'Gagal membaca file: ' . $e->getMessage());
        redirect('modules/payroll/import.php');
    }

    $_SESSION[$sessionKey] = [
        'path'         => $dest,
        'orig_name'    => basename($file['name']),
        'ext'          => $ext,
        'sheets'       => array_column($sheets, 'name'),
        'active_sheet' => $activeSheet,
        'month'        => $month,
        'year'         => $year,
        'mode'         => 'auto',
    ];
    redirect('modules/payroll/import.php');
}

$meta = $_SESSION[$sessionKey] ?? null;

// Ganti sheet / periode / mode tanpa upload ulang
if ($meta && is_post() && in_array(input('step'), ['switch_sheet', 'toggle_mode'], true)) {
    verify_csrf();
    if (input('step') === 'switch_sheet') {
        $newSheet = (string) input('active_sheet', '');
        if ($newSheet !== '' && in_array($newSheet, $meta['sheets'] ?? [], true)) {
            $meta['active_sheet'] = $newSheet;
        }
        $meta['month'] = max(1, min(12, (int) input('period_month', $meta['month'])));
        $meta['year']  = max(2020, min(2035, (int) input('period_year', $meta['year'])));
    } elseif (input('step') === 'toggle_mode') {
        $meta['mode'] = (string) input('mode') === 'manual' ? 'manual' : 'auto';
    }
    $_SESSION[$sessionKey] = $meta;
    redirect('modules/payroll/import.php');
}

$rows    = [];
$headers = [];
if ($meta && is_file($meta['path'])) {
    try {
        $rows    = SimpleXLSXReader::parse($meta['path'], $meta['ext'], $meta['active_sheet'] ?? null);
        $headers = $rows[0] ?? [];
    } catch (Throwable $e) {
        flash('danger', 'Gagal membaca sheet: ' . $e->getMessage());
        $rows = [];
    }
}

$mrMap = $headers ? detect_mr_template($headers) : null;
$usePresetMR = $meta && $mrMap !== null && ($meta['mode'] ?? 'auto') !== 'manual';

function pay_guess(array $headers, array $kws, int $fallback = -1): int
{
    foreach ($headers as $i => $h) {
        $l = strtolower($h);
        foreach ($kws as $k) {
            if (str_contains($l, $k)) return (int) $i;
        }
    }
    return $fallback;
}

$cfg = [
    'has_header' => is_post() && input('step') === 'preview' ? isset($_POST['has_header']) : true,
    'col_key'    => is_post() && input('step') === 'preview' ? (int) input('col_key', 0) : pay_guess($headers, ['id pegawai', 'nik', 'nama', 'name'], 0),
    'col_base'   => is_post() && input('step') === 'preview' ? (int) input('col_base', -1) : pay_guess($headers, ['gp', 'pokok', 'base', 'gaji pokok'], 1),
    'col_allow'  => is_post() && input('step') === 'preview' ? (int) input('col_allow', -1) : pay_guess($headers, ['tunjangan', 'transport', 'allowance'], -1),
    'col_ot'     => is_post() && input('step') === 'preview' ? (int) input('col_ot', -1) : pay_guess($headers, ['lembur', 'bonus', 'overtime'], -1),
    'col_bko'    => is_post() && input('step') === 'preview' ? (int) input('col_bko', -1) : pay_guess($headers, ['bko', 'perbantuan', 'insentif'], -1),
    'col_late'   => is_post() && input('step') === 'preview' ? (int) input('col_late', -1) : pay_guess($headers, ['terlambat', 'telat', 'late'], -1),
    'col_loan'   => is_post() && input('step') === 'preview' ? (int) input('col_loan', -1) : pay_guess($headers, ['kasbon', 'pinjaman', 'loan'], -1),
    'col_bpjs'   => is_post() && input('step') === 'preview' ? (int) input('col_bpjs', -1) : pay_guess($headers, ['bpjs', 'lain', 'potongan'], -1),
];

// Indeks karyawan berdasarkan NIK & Nama (case-insensitive)
$empByNik  = [];
$empByName = [];
foreach ($pdo->query('SELECT id, nik, full_name, email FROM employees')->fetchAll() as $e) {
    $empByNik[strtoupper(trim($e['nik']))] = $e;
    $empByName[strtolower(trim($e['full_name']))] = $e;
}

$records        = [];
$unmatchedCount = 0;
$noEmailCount   = 0;
$fillEmailCount = 0;
$resignCount    = 0;
$totalThpSum    = 0.0;

if ($meta && $rows) {
    $dataRows = $cfg['has_header'] ? array_slice($rows, 1) : $rows;

    if ($usePresetMR && $mrMap !== null) {
        $val = static fn(array $r, int $idx): string => $idx >= 0 ? trim((string) ($r[$idx] ?? '')) : '';

        foreach ($dataRows as $r) {
            $nikVal  = strtoupper($val($r, $mrMap['id_pegawai']));
            $nameVal = $val($r, $mrMap['nama']);
            if ($nikVal === '' && $nameVal === '') continue;

            $emp = ($nikVal !== '' ? ($empByNik[$nikVal] ?? null) : null)
                ?? ($nameVal !== '' ? ($empByName[strtolower($nameVal)] ?? null) : null);

            $sheetEmail = clean_email($val($r, $mrMap['email']));
            $finalEmail = $emp ? (trim((string) ($emp['email'] ?? '')) ?: $sheetEmail) : $sheetEmail;
            if (!$emp) {
                $unmatchedCount++;
            } else {
                if ($finalEmail === '') $noEmailCount++;
                if (empty($emp['email']) && $sheetEmail !== '') $fillEmailCount++;
            }

            $statusStr = strtoupper($val($r, $mrMap['status']));
            $isResign  = $statusStr === 'RESIGN';
            if ($isResign) $resignCount++;

            $gp        = parse_money($val($r, $mrMap['gp']));
            $bonus     = parse_money($val($r, $mrMap['bonus']));
            $insPa     = parse_money($val($r, $mrMap['insentif_pa']));
            $lemburHr  = $val($r, $mrMap['lembur_hari']);
            $lemburNom = parse_money($val($r, $mrMap['lembur_nom']));
            // Fallback jika file meletakkan nominal langsung di kolom LEMBUR (>= 1000)
            if ($lemburNom <= 0 && parse_money($lemburHr) >= 1000) {
                $lemburNom = parse_money($lemburHr);
                $lemburHr  = '';
            }
            $transport = parse_money($val($r, $mrMap['transport']));
            $tjKel     = parse_money($val($r, $mrMap['tj_keluarga']));
            $tjAdm     = parse_money($val($r, $mrMap['tj_admin']));
            $bpjs      = parse_money($val($r, $mrMap['bpjs']));
            $tabungan  = parse_money($val($r, $mrMap['tabungan']));
            $kasbon    = parse_money($val($r, $mrMap['kasbon']));
            $sheetThp  = $val($r, $mrMap['total_thp']);

            $allow = $transport + $tjKel + $tjAdm;
            $ot    = $bonus + $lemburNom;
            $bko   = $insPa + ($isResign ? $tabungan : 0.0);
            $loan  = $kasbon + (!$isResign ? $tabungan : 0.0);

            $totIn  = $gp + $allow + $ot + $bko;
            $totDed = $bpjs + $loan;
            // Utamakan TOTAL THP langsung dari sheet jika tersedia (menjaga konsistensi rupiah 100% dengan Google Sheet)
            $net = $sheetThp !== '' && !str_starts_with($sheetThp, '#')
                ? parse_money($sheetThp)
                : max(0.0, $totIn - $totDed);

            $totalThpSum += $net;

            $detail = [
                'format'               => 'mili_rejeki',
                'penempatan'           => $val($r, $mrMap['penempatan']),
                'jabatan'              => $val($r, $mrMap['jabatan']),
                'status'               => $statusStr ?: 'AKTIF',
                'is_resign'            => $isResign,
                'kategori'             => $val($r, $mrMap['kategori']),
                'izin'                 => $val($r, $mrMap['izin']),
                'kehadiran'            => $val($r, $mrMap['kehadiran']),
                'gp'                   => $gp,
                'bonus'                => $bonus,
                'insentif_pesan_antar' => $insPa,
                'lembur_hari'          => $lemburHr,
                'lembur_nominal'       => $lemburNom,
                'transport'            => $transport,
                'tunjangan_keluarga'   => $tjKel,
                'tunjangan_admin'      => $tjAdm,
                'bpjs'                 => $bpjs,
                'tabungan'             => $tabungan,
                'kasbon'               => $kasbon,
            ];

            $records[] = [
                'key'         => $nikVal !== '' ? "{$nikVal} — {$nameVal}" : $nameVal,
                'emp'         => $emp,
                'sheet_email' => $sheetEmail,
                'final_email' => $finalEmail,
                'is_resign'   => $isResign,
                'base'        => $gp,
                'allow'       => $allow,
                'ot'          => $ot,
                'bko'         => $bko,
                'late'        => 0.0,
                'loan'        => $loan,
                'bpjs'        => $bpjs,
                'tot_in'      => $totIn,
                'tot_ded'     => $totDed,
                'net'         => $net,
                'detail_json' => json_encode($detail, JSON_UNESCAPED_UNICODE),
            ];
        }
    } else {
        foreach ($dataRows as $r) {
            $keyVal = trim((string) ($r[$cfg['col_key']] ?? ''));
            if ($keyVal === '') continue;
            $emp = $empByNik[strtoupper($keyVal)] ?? $empByName[strtolower($keyVal)] ?? null;
            if (!$emp) $unmatchedCount++;
            elseif (empty($emp['email'])) $noEmailCount++;

            $base  = $cfg['col_base'] >= 0 ? parse_money((string) ($r[$cfg['col_base']] ?? '')) : 0.0;
            $allow = $cfg['col_allow'] >= 0 ? parse_money((string) ($r[$cfg['col_allow']] ?? '')) : 0.0;
            $ot    = $cfg['col_ot'] >= 0 ? parse_money((string) ($r[$cfg['col_ot']] ?? '')) : 0.0;
            $bko   = $cfg['col_bko'] >= 0 ? parse_money((string) ($r[$cfg['col_bko']] ?? '')) : 0.0;
            $late  = $cfg['col_late'] >= 0 ? parse_money((string) ($r[$cfg['col_late']] ?? '')) : 0.0;
            $loan  = $cfg['col_loan'] >= 0 ? parse_money((string) ($r[$cfg['col_loan']] ?? '')) : 0.0;
            $bpjs  = $cfg['col_bpjs'] >= 0 ? parse_money((string) ($r[$cfg['col_bpjs']] ?? '')) : 0.0;

            $totIn  = $base + $allow + $ot + $bko;
            $totDed = $late + $loan + $bpjs;
            $net    = $totIn - $totDed;
            $totalThpSum += $net;

            $records[] = [
                'key'         => $keyVal,
                'emp'         => $emp,
                'sheet_email' => '',
                'final_email' => $emp ? (string) ($emp['email'] ?? '') : '',
                'is_resign'   => false,
                'base'        => $base,
                'allow'       => $allow,
                'ot'          => $ot,
                'bko'         => $bko,
                'late'        => $late,
                'loan'        => $loan,
                'bpjs'        => $bpjs,
                'tot_in'      => $totIn,
                'tot_ded'     => $totDed,
                'net'         => $net,
                'detail_json' => null,
            ];
        }
    }
}

/* ---------- Tahap 2: Simpan sebagai Draft Periode ---------- */
if (is_post() && input('step') === 'commit' && $meta && $records) {
    verify_csrf();
    $fillEmails = isset($_POST['fill_missing_emails']);

    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            "INSERT INTO payroll_periods (period_month, period_year, status) VALUES (?, ?, 'draft')
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), status = 'draft'"
        )->execute([$meta['month'], $meta['year']]);
        $periodId = (int) $pdo->lastInsertId();

        $upsert = $pdo->prepare(
            "INSERT INTO payrolls (period_id, employee_id, base_salary, allowance, overtime, bko_incentive,
                                   deduction_late, deduction_loan, deduction_bpjs, net_salary, detail_json, email_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
             ON DUPLICATE KEY UPDATE
               base_salary = VALUES(base_salary), allowance = VALUES(allowance), overtime = VALUES(overtime),
               bko_incentive = VALUES(bko_incentive), deduction_late = VALUES(deduction_late),
               deduction_loan = VALUES(deduction_loan), deduction_bpjs = VALUES(deduction_bpjs),
               net_salary = VALUES(net_salary), detail_json = VALUES(detail_json), pdf_path = NULL"
        );
        $updEmail = $pdo->prepare("UPDATE employees SET email = ? WHERE id = ? AND (email IS NULL OR email = '')");

        $saved = 0;
        $emailsFilled = 0;
        foreach ($records as $rec) {
            if (!$rec['emp']) continue;
            $upsert->execute([
                $periodId, $rec['emp']['id'], $rec['base'], $rec['allow'], $rec['ot'], $rec['bko'],
                $rec['late'], $rec['loan'], $rec['bpjs'], $rec['net'], $rec['detail_json'],
            ]);
            if ($fillEmails && empty($rec['emp']['email']) && !empty($rec['sheet_email'])) {
                $updEmail->execute([$rec['sheet_email'], $rec['emp']['id']]);
                if ($updEmail->rowCount() > 0) $emailsFilled++;
            }
            $saved++;
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        error_log('[payroll.import] ' . $ex->getMessage());
        flash('danger', 'Gagal menyimpan draft payroll: ' . (DEV_MODE ? $ex->getMessage() : 'terjadi kesalahan.'));
        redirect('modules/payroll/import.php');
    }

    write_log('payroll', "IMPORT period={$meta['year']}-{$meta['month']} sheet=" . ($meta['active_sheet'] ?? '-') . " saved={$saved} emails_filled={$emailsFilled} by=" . current_user()['username']);
    cleanup_pay_temp($meta);
    $extra = $emailsFilled > 0 ? " ({$emailsFilled} email kosong di Master Karyawan ikut dilengkapi)" : '';
    flash('success', "Draft Payroll periode " . BULAN_ID[$meta['month']] . " {$meta['year']} berhasil disimpan ({$saved} karyawan){$extra}.");
    redirect('modules/payroll/index.php?period_id=' . $periodId);
}

$pageTitle  = 'Import Payroll Keuangan';
$activeMenu = 'payroll';
require __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0">Import Rekap Gaji / Slip Gaji</h2>
        <p class="text-muted small mb-0">Mendukung langsung template Google Workspace (<code>slip_gaji_email.xlsx</code>) tanpa perlu remap kolom</p>
    </div>
    <a href="<?= e(url('modules/payroll/index.php')) ?>" class="btn btn-light btn-sm rounded-pill px-3"><i class="bi bi-arrow-left me-1"></i>Kembali ke Payroll</a>
</div>

<?php if (!$meta): ?>
    <div class="card-soft mx-auto" style="max-width:680px">
        <div class="card-header"><i class="bi bi-file-earmark-spreadsheet me-1 text-primary"></i> Tahap 1 — Pilih Periode &amp; Unggah File</div>
        <div class="card-body">
            <form method="post" enctype="multipart/form-data" class="needs-validation" novalidate data-once>
                <?= csrf_field() ?>
                <input type="hidden" name="step" value="upload">
                <div class="row g-3 mb-3">
                    <div class="col-6">
                        <label class="form-label required">Bulan Periode</label>
                        <select name="period_month" class="form-select" required>
                            <?php for ($m = 1; $m <= 12; $m++): ?>
                                <option value="<?= $m ?>" <?= $m === (int) date('n') ? 'selected' : '' ?>><?= e(BULAN_ID[$m]) ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label required">Tahun</label>
                        <select name="period_year" class="form-select" required>
                            <?php for ($y = (int) date('Y') - 1; $y <= (int) date('Y') + 1; $y++): ?>
                                <option value="<?= $y ?>" <?= $y === (int) date('Y') ? 'selected' : '' ?>><?= $y ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label required">File Excel / CSV Slip Gaji</label>
                    <input type="file" name="file" class="form-control" accept=".xlsx,.csv,.txt" required>
                    <div class="form-text">Maksimal 10 MB. Anda bisa unggah <strong>seluruh file workbook</strong> (multi-sheet) atau cukup export 1 sheet bulan berjalan (<code>.xlsx</code> / <code>.csv</code>).</div>
                </div>
                <div class="alert alert-info alert-soft small mb-4">
                    <i class="bi bi-magic me-1"></i><strong>Deteksi Otomatis:</strong> Jika sheet memiliki format <code>ID PEGAWAI</code>, <code>GP</code>, <code>BONUS</code>, <code>LEMBUR</code>, <code>TRANSPORT</code>, <code>TUNJANGAN KELUARGA</code>, <code>TUNJANGAN ADMIN</code>, <code>BPJS</code>, <code>TABUNGAN</code>, <code>KASBON</code>, dan <code>TOTAL THP</code>, semua kolom langsung terpetakan otomatis (termasuk pengembalian tabungan karyawan <strong>RESIGN</strong>).
                </div>
                <button type="submit" class="btn btn-primary rounded-pill px-4"><i class="bi bi-upload me-1"></i>Unggah &amp; Preview</button>
            </form>
        </div>
    </div>
<?php else: ?>
    <!-- Bar Pemilihan Sheet & Periode (jika multi-sheet) -->
    <div class="card-soft p-3 mb-3">
        <form method="post" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="step" value="switch_sheet">
            <?php if (!empty($meta['sheets'])): ?>
                <div class="col-12 col-md-5">
                    <label class="form-label small fw-semibold mb-1">Sheet Excel (<code><?= e($meta['orig_name']) ?></code>)</label>
                    <select name="active_sheet" class="form-select form-select-sm">
                        <?php foreach ($meta['sheets'] as $sn): ?>
                            <option value="<?= e($sn) ?>" <?= $sn === ($meta['active_sheet'] ?? '') ? 'selected' : '' ?>><?= e($sn) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">Bulan</label>
                <select name="period_month" class="form-select form-select-sm">
                    <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?= $m ?>" <?= $m === (int) $meta['month'] ? 'selected' : '' ?>><?= e(BULAN_ID[$m]) ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1">Tahun</label>
                <select name="period_year" class="form-select form-select-sm">
                    <?php for ($y = (int) date('Y') - 1; $y <= (int) date('Y') + 1; $y++): ?>
                        <option value="<?= $y ?>" <?= $y === (int) $meta['year'] ? 'selected' : '' ?>><?= $y ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="col-12 col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-soft btn-sm rounded-pill px-3 flex-grow-1"><i class="bi bi-arrow-repeat me-1"></i>Muat Sheet</button>
                <a href="<?= e(url('modules/payroll/import.php?reset=1')) ?>" class="btn btn-light btn-sm rounded-pill px-3">Ganti File</a>
            </div>
        </form>
    </div>

    <?php if ($usePresetMR): ?>
        <div class="alert alert-success alert-soft d-flex flex-wrap align-items-center justify-content-between gap-2 small mb-3">
            <div>
                <i class="bi bi-check-circle-fill me-1"></i>
                <strong>Format Slip Gaji Mili Rejeki terdeteksi otomatis!</strong>
                Semua kolom (GP, Bonus, Insentif Pesan Antar, Lembur, Transport, Tunj. Keluarga/Admin, BPJS, Tabungan, Kasbon, Total THP) sudah dipetakan — tidak perlu remap.
            </div>
            <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="step" value="toggle_mode">
                <input type="hidden" name="mode" value="manual">
                <button type="submit" class="btn btn-light btn-sm rounded-pill px-3">Ubah Mapping Manual</button>
            </form>
        </div>
    <?php elseif ($mrMap !== null): ?>
        <div class="mb-2 text-end">
            <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="step" value="toggle_mode">
                <input type="hidden" name="mode" value="auto">
                <button type="submit" class="btn btn-soft btn-sm rounded-pill px-3"><i class="bi bi-magic me-1"></i>Kembali ke Preset Otomatis Mili Rejeki</button>
            </form>
        </div>
    <?php endif; ?>

    <form method="post">
        <?= csrf_field() ?>

        <?php if (!$usePresetMR): ?>
            <div class="card-soft mb-3">
                <div class="card-header"><i class="bi bi-sliders me-1 text-primary"></i> Column Mapping Manual</div>
                <div class="card-body">
                    <div class="row g-3 mb-3">
                        <?php
                        $fields = [
                            ['col_key',   'NIK / Nama Lengkap', true],
                            ['col_base',  'Gaji Pokok', false],
                            ['col_allow', 'Tunjangan', false],
                            ['col_ot',    'Lembur / Bonus', false],
                            ['col_bko',   'Insentif BKO', false],
                            ['col_late',  'Pot. Terlambat', false],
                            ['col_loan',  'Pot. Kasbon', false],
                            ['col_bpjs',  'Pot. BPJS / Lainnya', false],
                        ];
                        foreach ($fields as [$name, $label, $req]): ?>
                            <div class="col-md-3 col-6">
                                <label class="form-label<?= $req ? ' required' : '' ?>"><?= e($label) ?></label>
                                <select name="<?= $name ?>" class="form-select form-select-sm">
                                    <?php if (!$req): ?><option value="-1">— Tidak ada (0) —</option><?php endif; ?>
                                    <?php foreach ($headers as $idx => $h): ?>
                                        <option value="<?= $idx ?>" <?= $cfg[$name] === $idx ? 'selected' : '' ?>>Kolom <?= $idx + 1 ?>: <?= e($h ?: '(kosong)') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <div class="form-check small">
                            <input class="form-check-input" type="checkbox" name="has_header" id="payHeader" value="1" <?= $cfg['has_header'] ? 'checked' : '' ?>>
                            <label class="form-check-label" for="payHeader">Baris pertama adalah header</label>
                        </div>
                        <button type="submit" name="step" value="preview" class="btn btn-soft btn-sm rounded-pill px-3"><i class="bi bi-arrow-clockwise me-1"></i>Perbarui Preview</button>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <div class="row g-3 mb-3">
            <div class="col-6 col-xl-3"><div class="card-soft stat-card"><div class="stat-icon bg-blue"><i class="bi bi-people"></i></div><div><div class="stat-value"><?= count($records) ?></div><div class="stat-label">Baris Data</div></div></div></div>
            <div class="col-6 col-xl-3"><div class="card-soft stat-card"><div class="stat-icon bg-green"><i class="bi bi-check2-circle"></i></div><div><div class="stat-value"><?= count($records) - $unmatchedCount ?></div><div class="stat-label">Cocok DB<?= $resignCount ? " ({$resignCount} resign)" : '' ?></div></div></div></div>
            <div class="col-6 col-xl-3"><div class="card-soft stat-card"><div class="stat-icon bg-amber"><i class="bi bi-envelope-exclamation"></i></div><div><div class="stat-value"><?= $noEmailCount ?></div><div class="stat-label">Tanpa Email</div></div></div></div>
            <div class="col-6 col-xl-3"><div class="card-soft stat-card"><div class="stat-icon bg-purple"><i class="bi bi-cash-stack"></i></div><div><div class="stat-value" style="font-size:1.05rem"><?= e(rupiah($totalThpSum)) ?></div><div class="stat-label">Total THP</div></div></div></div>
        </div>

        <?php if ($unmatchedCount > 0 || $noEmailCount > 0): ?>
            <div class="alert alert-warning alert-soft small">
                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                <?php if ($unmatchedCount): ?><strong><?= $unmatchedCount ?> baris</strong> tidak cocok dengan database karyawan (akan dilewati). <?php endif; ?>
                <?php if ($noEmailCount): ?><strong><?= $noEmailCount ?> karyawan</strong> belum memiliki alamat email (slip PDF tetap dibuat, namun tidak bisa dikirim via email).<?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="card-soft">
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                <span>Preview Slip Gaji &middot; <strong><?= e(BULAN_ID[(int) $meta['month']] . ' ' . $meta['year']) ?></strong> (<?= count($records) ?> baris)</span>
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <?php if ($fillEmailCount > 0): ?>
                        <div class="form-check form-check-inline mb-0 small">
                            <input class="form-check-input" type="checkbox" name="fill_missing_emails" id="fillEmails" value="1" checked>
                            <label class="form-check-label" for="fillEmails">Lengkapi <?= $fillEmailCount ?> email kosong di Master Karyawan</label>
                        </div>
                    <?php endif; ?>
                    <button type="submit" name="step" value="commit" class="btn btn-primary rounded-pill px-4"><i class="bi bi-save me-1"></i>Simpan sebagai Draft Periode</button>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-modern">
                    <thead>
                    <tr>
                        <th>Karyawan</th>
                        <th class="text-end">Total Pendapatan</th>
                        <th class="text-end">Total Potongan</th>
                        <th class="text-end">Take Home Pay</th>
                        <th>Status</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach (array_slice($records, 0, 100) as $rec): ?>
                        <tr>
                            <td>
                                <?php if ($rec['emp']): ?>
                                    <div class="fw-semibold">
                                        <?= e($rec['emp']['full_name']) ?>
                                        <?php if (!empty($rec['is_resign'])): ?><span class="badge-soft badge-soft-secondary ms-1">Resign</span><?php endif; ?>
                                    </div>
                                    <div class="small text-muted">
                                        <?= e($rec['emp']['nik']) ?> &middot;
                                        <?= e($rec['final_email'] ?: 'Belum ada email') ?>
                                        <?php if (empty($rec['emp']['email']) && !empty($rec['sheet_email'])): ?>
                                            <span class="badge-soft badge-soft-info ms-1">dari sheet</span>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                    <div class="text-danger fw-semibold"><?= e($rec['key']) ?></div>
                                    <div class="small text-danger">Tidak ditemukan di database</div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end font-monospace small"><?= e(rupiah($rec['tot_in'])) ?></td>
                            <td class="text-end font-monospace small text-danger"><?= e(rupiah($rec['tot_ded'])) ?></td>
                            <td class="text-end font-monospace fw-bold"><?= e(rupiah($rec['net'])) ?></td>
                            <td>
                                <?php if (!$rec['emp']): ?>
                                    <span class="badge-soft badge-soft-danger">Tidak Cocok</span>
                                <?php elseif ($rec['final_email'] === ''): ?>
                                    <span class="badge-soft badge-soft-warning">Tanpa Email</span>
                                <?php else: ?>
                                    <span class="badge-soft badge-soft-success">Siap</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </form>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
