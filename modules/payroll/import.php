<?php
/**
 * Import File Excel (.xlsx) / CSV Keuangan & Kalkulasi Payroll Otomatis (Khusus Admin DC).
 * Alur 2 Tahap: Upload + Periode -> Smart Column Mapping & Preview -> Simpan sebagai Draft Periode.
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
    if ($s === '' || $s === '-') return 0.0;
    // Hapus Rp, spasi, dan pemisah ribuan
    $s = preg_replace('/[^0-9,.\-]/', '', $s);
    // Jika format Indonesia "3.500.000,00" -> ubah ke "3500000.00"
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
    if ($file['size'] > 5 * 1024 * 1024) {
        flash('danger', 'Ukuran file maksimal 5 MB.');
        redirect('modules/payroll/import.php');
    }

    if (!is_dir(TEMP_PATH)) @mkdir(TEMP_PATH, 0755, true);
    $dest = TEMP_PATH . '/' . uniqid('pay_', true) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        flash('danger', 'Gagal menyimpan file sementara.');
        redirect('modules/payroll/import.php');
    }

    try {
        $rows = SimpleXLSXReader::parse($dest, $ext);
        if (count($rows) < 2) {
            @unlink($dest);
            flash('warning', 'File kosong atau hanya berisi header.');
            redirect('modules/payroll/import.php');
        }
    } catch (Throwable $e) {
        @unlink($dest);
        flash('danger', 'Gagal membaca file: ' . $e->getMessage());
        redirect('modules/payroll/import.php');
    }

    $_SESSION[$sessionKey] = [
        'path' => $dest, 'orig_name' => basename($file['name']), 'ext' => $ext,
        'rows' => count($rows), 'month' => $month, 'year' => $year,
    ];
    redirect('modules/payroll/import.php');
}

$meta = $_SESSION[$sessionKey] ?? null;
$rows = [];
$headers = [];
if ($meta && is_file($meta['path'])) {
    $rows    = SimpleXLSXReader::parse($meta['path'], $meta['ext']);
    $headers = $rows[0] ?? [];
}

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
    'has_header' => is_post() ? isset($_POST['has_header']) : true,
    'col_key'    => is_post() ? (int) input('col_key', 0) : pay_guess($headers, ['nik', 'nama', 'name'], 0),
    'col_base'   => is_post() ? (int) input('col_base', -1) : pay_guess($headers, ['pokok', 'base', 'gaji pokok'], 1),
    'col_allow'  => is_post() ? (int) input('col_allow', -1) : pay_guess($headers, ['tunjangan', 'allowance'], -1),
    'col_ot'     => is_post() ? (int) input('col_ot', -1) : pay_guess($headers, ['lembur', 'bonus', 'overtime'], -1),
    'col_bko'    => is_post() ? (int) input('col_bko', -1) : pay_guess($headers, ['bko', 'perbantuan', 'insentif'], -1),
    'col_late'   => is_post() ? (int) input('col_late', -1) : pay_guess($headers, ['terlambat', 'telat', 'late'], -1),
    'col_loan'   => is_post() ? (int) input('col_loan', -1) : pay_guess($headers, ['kasbon', 'pinjaman', 'loan'], -1),
    'col_bpjs'   => is_post() ? (int) input('col_bpjs', -1) : pay_guess($headers, ['bpjs', 'lain', 'potongan'], -1),
];

// Indeks karyawan berdasarkan NIK & Nama (case-insensitive)
$empByNik  = [];
$empByName = [];
foreach ($pdo->query('SELECT id, nik, full_name, email FROM employees')->fetchAll() as $e) {
    $empByNik[strtoupper(trim($e['nik']))] = $e;
    $empByName[strtolower(trim($e['full_name']))] = $e;
}

$records = [];
$unmatchedCount = 0;
$noEmailCount   = 0;
if ($meta && $rows) {
    $dataRows = $cfg['has_header'] ? array_slice($rows, 1) : $rows;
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

        $records[] = [
            'key' => $keyVal, 'emp' => $emp,
            'base' => $base, 'allow' => $allow, 'ot' => $ot, 'bko' => $bko,
            'late' => $late, 'loan' => $loan, 'bpjs' => $bpjs,
            'tot_in' => $totIn, 'tot_ded' => $totDed, 'net' => $net,
        ];
    }
}

/* ---------- Tahap 2: Simpan sebagai Draft Periode ---------- */
if (is_post() && input('step') === 'commit' && $meta && $records) {
    verify_csrf();
    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            "INSERT INTO payroll_periods (period_month, period_year, status) VALUES (?, ?, 'draft')
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), status = 'draft'"
        )->execute([$meta['month'], $meta['year']]);
        $periodId = (int) $pdo->lastInsertId();

        $upsert = $pdo->prepare(
            "INSERT INTO payrolls (period_id, employee_id, base_salary, allowance, overtime, bko_incentive,
                                   deduction_late, deduction_loan, deduction_bpjs, net_salary, email_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
             ON DUPLICATE KEY UPDATE
               base_salary = VALUES(base_salary), allowance = VALUES(allowance), overtime = VALUES(overtime),
               bko_incentive = VALUES(bko_incentive), deduction_late = VALUES(deduction_late),
               deduction_loan = VALUES(deduction_loan), deduction_bpjs = VALUES(deduction_bpjs),
               net_salary = VALUES(net_salary), pdf_path = NULL"
        );

        $saved = 0;
        foreach ($records as $rec) {
            if (!$rec['emp']) continue;
            $upsert->execute([
                $periodId, $rec['emp']['id'], $rec['base'], $rec['allow'], $rec['ot'], $rec['bko'],
                $rec['late'], $rec['loan'], $rec['bpjs'], $rec['net'],
            ]);
            $saved++;
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        error_log('[payroll.import] ' . $ex->getMessage());
        flash('danger', 'Gagal menyimpan draft payroll: ' . (DEV_MODE ? $ex->getMessage() : 'terjadi kesalahan.'));
        redirect('modules/payroll/import.php');
    }

    write_log('payroll', "IMPORT period={$meta['year']}-{$meta['month']} saved={$saved} by=" . current_user()['username']);
    cleanup_pay_temp($meta);
    flash('success', "Draft Payroll periode " . BULAN_ID[$meta['month']] . " {$meta['year']} berhasil disimpan ({$saved} karyawan).");
    redirect('modules/payroll/index.php?period_id=' . $periodId);
}

$pageTitle  = 'Import Payroll Keuangan';
$activeMenu = 'payroll';
require __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0">Import Rekap Gaji Keuangan</h2>
        <p class="text-muted small mb-0">Unggah file <code>.xlsx</code> atau <code>.csv</code> lalu cocokkan kolom</p>
    </div>
    <a href="<?= e(url('modules/payroll/index.php')) ?>" class="btn btn-light btn-sm rounded-pill px-3"><i class="bi bi-arrow-left me-1"></i>Kembali ke Payroll</a>
</div>

<?php if (!$meta): ?>
    <div class="card-soft mx-auto" style="max-width:640px">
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
                <div class="mb-4">
                    <label class="form-label required">File Excel / CSV Keuangan</label>
                    <input type="file" name="file" class="form-control" accept=".xlsx,.csv,.txt" required>
                    <div class="form-text">Maksimal 5 MB. Kolom kunci dapat berupa NIK atau Nama Lengkap karyawan.</div>
                </div>
                <button type="submit" class="btn btn-primary rounded-pill px-4"><i class="bi bi-upload me-1"></i>Unggah &amp; Lanjut Mapping</button>
            </form>
        </div>
    </div>
<?php else: ?>
    <form method="post">
        <?= csrf_field() ?>
        <div class="card-soft mb-3">
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                <span><i class="bi bi-sliders me-1 text-primary"></i> Tahap 2 — Column Mapping &middot; Periode <strong><?= e(BULAN_ID[$meta['month']] . ' ' . $meta['year']) ?></strong> (<code><?= e($meta['orig_name']) ?></code>)</span>
                <a href="<?= e(url('modules/payroll/import.php?reset=1')) ?>" class="btn btn-light btn-sm rounded-pill px-3">Ganti File</a>
            </div>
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

        <?php if ($unmatchedCount > 0 || $noEmailCount > 0): ?>
            <div class="alert alert-warning alert-soft small">
                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                <?php if ($unmatchedCount): ?><strong><?= $unmatchedCount ?> baris</strong> tidak cocok dengan database karyawan (akan dilewati). <?php endif; ?>
                <?php if ($noEmailCount): ?><strong><?= $noEmailCount ?> karyawan</strong> belum memiliki alamat email (slip tetap dibuat, namun tidak bisa dikirim via email).<?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="card-soft">
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                <span>Preview Perhitungan (<?= count($records) ?> baris)</span>
                <button type="submit" name="step" value="commit" class="btn btn-primary rounded-pill px-4"><i class="bi bi-save me-1"></i>Simpan sebagai Draft Periode</button>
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
                    <?php foreach (array_slice($records, 0, 50) as $rec): ?>
                        <tr>
                            <td>
                                <?php if ($rec['emp']): ?>
                                    <div class="fw-semibold"><?= e($rec['emp']['full_name']) ?></div>
                                    <div class="small text-muted"><?= e($rec['emp']['nik']) ?> &middot; <?= e($rec['emp']['email'] ?: 'Belum ada email') ?></div>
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
                                <?php elseif (empty($rec['emp']['email'])): ?>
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
