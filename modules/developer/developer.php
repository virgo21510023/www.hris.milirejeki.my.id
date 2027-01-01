<?php
/**
 * Developer Options - HANYA untuk admin_dc saat DEV_MODE = true.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc');

if (!is_dev_mode_enabled()) {
    abort(404, 'Developer Options dinonaktifkan. Aktifkan lewat menu profil Admin DC jika diperlukan.');
}

require_once __DIR__ . '/DevTools.php';

$pdo = db();
$me  = current_user();

/* ---------------------- Unduh file log (aman dari path traversal) ---------------------- */
if (isset($_GET['download_log'])) {
    $reqName = basename((string) $_GET['download_log']);
    $logRoot = realpath(LOG_PATH);
    $target  = ($logRoot !== false && $reqName !== '') ? realpath($logRoot . DIRECTORY_SEPARATOR . $reqName) : false;

    if (
        $target === false ||
        $logRoot === false ||
        !str_starts_with($target, $logRoot . DIRECTORY_SEPARATOR) ||
        !is_file($target) ||
        strtolower(pathinfo($target, PATHINFO_EXTENSION)) !== 'log'
    ) {
        abort(404, 'File log tidak ditemukan.');
    }

    write_log('developer', "DOWNLOAD LOG {$reqName} by={$me['username']}");
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $reqName) . '"');
    header('Content-Length: ' . filesize($target));
    header('X-Content-Type-Options: nosniff');
    readfile($target);
    exit;
}

/* ---------------------- Handler aksi (POST) ---------------------- */
if (is_post()) {
    verify_csrf();
    $action = (string) input('action');

    try {
        switch ($action) {
            case 'seed_light':
            case 'seed_full':
                $mode = $action === 'seed_full' ? 'full' : 'light';
                $withAtt = isset($_POST['with_attendances']);
                if ($withAtt) {
                    require_once __DIR__ . '/../attendances/AttendanceHelper.php';
                    AttendanceHelper::ensureSchema($pdo);
                }
                $r = DevTools::seed($pdo, $mode, $me['id'], $withAtt);
                write_log('developer', "SEED {$mode} by={$me['username']} " . json_encode($r));
                flash('success', sprintf(
                    'Seed %s berhasil: %d cabang, %d karyawan%s%s. Akun demo: spv_demo & karyawan_demo (password123).',
                    $mode === 'full' ? 'Lengkap' : 'Ringan', $r['branches'], $r['employees'],
                    $mode === 'full' ? ", {$r['warnings']} SP, {$r['schedules']} jadwal" : '',
                    $withAtt ? ", {$r['attendances']} absensi" : ''
                ));
                break;

            case 'clean':
                if (input('confirm_text') !== 'RESET') {
                    flash('danger', 'Konfirmasi tidak valid. Ketik RESET (huruf kapital) untuk melanjutkan.');
                    break;
                }
                $done = DevTools::clean($pdo, isset($_POST['reset_branches']));
                write_log('developer', "CLEAN by={$me['username']} tables=" . implode(', ', $done));
                flash('success', 'Database dibersihkan: ' . implode(', ', $done) . '. Akun Admin DC tetap aman.');
                break;

            case 'clear_temp':
                $n = DevTools::clearDirectory(TEMP_PATH);
                flash('success', "Folder temp dibersihkan ({$n} file dihapus).");
                break;

            case 'clear_logs':
                $n = DevTools::clearDirectory(LOG_PATH);
                write_log('developer', "CLEAR LOGS by={$me['username']} ({$n} file)");
                flash('success', "Folder logs dibersihkan ({$n} file dihapus).");
                break;

            case 'backup':
                write_log('developer', "BACKUP DB by={$me['username']}");
                DevTools::streamBackup($pdo); // exit di dalam

            default:
                flash('warning', 'Aksi tidak dikenal.');
        }
    } catch (Throwable $e) {
        error_log('[developer] ' . $e->getMessage());
        flash('danger', 'Gagal: ' . $e->getMessage());
    }
    redirect('modules/developer/developer.php');
}

/* ---------------------- Data tampilan ---------------------- */
$h = DevTools::health($pdo);
$logFiles = DevTools::listFiles(LOG_PATH);
$quota = HOSTING_QUOTA_BYTES;
$used  = $h['storage']['project']['bytes'] + $h['db_size'];
$pct   = $quota > 0 ? min(100, $used / $quota * 100) : 0;

$okIcon = static fn(bool $ok, string $yes = 'OK', string $no = 'Gagal') =>
    $ok ? '<span class="badge-soft badge-soft-success"><i class="bi bi-check-circle me-1"></i>' . $yes . '</span>'
        : '<span class="badge-soft badge-soft-danger"><i class="bi bi-x-circle me-1"></i>' . $no . '</span>';

$pageTitle  = 'Developer Options';
$activeMenu = 'developer';
require __DIR__ . '/../../includes/header.php';
?>
<div class="dev-banner d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
    <div class="d-flex align-items-start gap-3">
        <i class="bi bi-exclamation-octagon fs-4"></i>
        <div class="small">
            <strong>Mode Developer aktif.</strong> Halaman ini hanya dapat diakses oleh Admin DC.
            <?php if (defined('DEV_MODE') && DEV_MODE === true): ?>
                Saat ini dikunci aktif melalui <code>DEV_MODE = true</code> di <code>config/config.php</code>.
            <?php else: ?>
                Segera nonaktifkan kembali setelah selesai troubleshooting.
            <?php endif; ?>
        </div>
    </div>
    <?php if (!defined('DEV_MODE') || DEV_MODE !== true): ?>
        <form method="post" action="<?= e(url('modules/developer/toggle.php')) ?>" class="m-0">
            <?= csrf_field() ?>
            <input type="hidden" name="enable" value="0">
            <button type="submit" class="btn btn-warning btn-sm rounded-pill px-3">
                <i class="bi bi-power me-1"></i>Nonaktifkan
            </button>
        </form>
    <?php endif; ?>
</div>

<div class="row g-3">
    <!-- ===================== Kolom kiri: Aksi ===================== -->
    <div class="col-xl-5">
        <div class="card-soft mb-3">
            <div class="card-header"><i class="bi bi-database-add me-1 text-primary"></i> Seed Dummy Data</div>
            <div class="card-body">
                <p class="small text-muted">Menambahkan data contoh tanpa menghapus data yang ada maupun akun Admin DC. Akun demo <code>spv_demo</code> &amp; <code>karyawan_demo</code> (password <code>password123</code>) ikut dibuat.</p>
                <div class="form-check form-switch mb-3 small">
                    <input class="form-check-input" type="checkbox" id="seedWithAtt" checked>
                    <label class="form-check-label" for="seedWithAtt">Sertakan dummy absensi 1 bulan terakhir</label>
                </div>
                <div class="row g-2">
                    <div class="col-sm-6">
                        <form method="post" class="seed-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="seed_light">
                            <input type="hidden" name="with_attendances" value="1" class="seed-att-val">
                            <button type="submit" class="btn btn-soft w-100 text-start p-3 h-100"
                                    data-confirm-title="Seed data ringan?" data-confirm="Akan ditambahkan 3 cabang dummy dan 10 karyawan.">
                                <div class="fw-semibold"><i class="bi bi-feather me-1"></i> Ringan</div>
                                <div class="small opacity-75">3 cabang &middot; 10 karyawan</div>
                            </button>
                        </form>
                    </div>
                    <div class="col-sm-6">
                        <form method="post" class="seed-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="seed_full">
                            <input type="hidden" name="with_attendances" value="1" class="seed-att-val">
                            <button type="submit" class="btn btn-primary w-100 text-start p-3 h-100"
                                    data-confirm-title="Seed data lengkap?" data-confirm="Akan ditambahkan 5 cabang, 30 karyawan, contoh SP, serta jadwal 7 hari & perbantuan (BKO).">
                                <div class="fw-semibold"><i class="bi bi-stack me-1"></i> Lengkap</div>
                                <div class="small opacity-75">5 cabang &middot; 30 karyawan &middot; SP &middot; jadwal/BKO</div>
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <div class="card-soft mb-3">
            <div class="card-header"><i class="bi bi-tools me-1 text-primary"></i> Pemeliharaan</div>
            <div class="card-body d-grid gap-2">
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="backup">
                    <button type="submit" class="btn btn-light w-100 d-flex align-items-center gap-2 text-start">
                        <span class="stat-icon bg-green" style="width:36px;height:36px;font-size:1rem;border-radius:10px"><i class="bi bi-download"></i></span>
                        <span><span class="d-block fw-semibold">Download Backup Database</span><span class="small text-muted">File .sql &middot; <?= e(format_bytes($h['db_size'])) ?></span></span>
                    </button>
                </form>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="clear_temp">
                    <button type="submit" class="btn btn-light w-100 d-flex align-items-center gap-2 text-start"
                            data-confirm-title="Bersihkan temp?" data-confirm="Semua file cache PDF sementara di folder temp/ akan dihapus.">
                        <span class="stat-icon bg-blue" style="width:36px;height:36px;font-size:1rem;border-radius:10px"><i class="bi bi-file-earmark-x"></i></span>
                        <span><span class="d-block fw-semibold">Clear Temp</span><span class="small text-muted"><?= (int) $h['storage']['temp']['files'] ?> file &middot; <?= e(format_bytes($h['storage']['temp']['bytes'])) ?></span></span>
                    </button>
                </form>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="clear_logs">
                    <button type="submit" class="btn btn-light w-100 d-flex align-items-center gap-2 text-start"
                            data-confirm-title="Bersihkan logs?" data-confirm="Semua file log (email simulasi, error, audit) akan dihapus.">
                        <span class="stat-icon bg-amber" style="width:36px;height:36px;font-size:1rem;border-radius:10px"><i class="bi bi-journal-x"></i></span>
                        <span><span class="d-block fw-semibold">Clear Logs</span><span class="small text-muted"><?= (int) $h['storage']['logs']['files'] ?> file &middot; <?= e(format_bytes($h['storage']['logs']['bytes'])) ?></span></span>
                    </button>
                </form>
            </div>
        </div>

        <div class="card-soft mb-3" style="border-color:#f6aea9">
            <div class="card-header text-danger"><i class="bi bi-radioactive me-1"></i> Zona Berbahaya</div>
            <div class="card-body">
                <p class="small text-muted mb-3">Mengosongkan tabel karyawan &amp; seluruh transaksi (jadwal, izin, absensi, payroll, SP, pengumuman) serta akun SPV/karyawan. <strong>Akun Admin DC tidak dihapus.</strong></p>
                <button type="button" class="btn btn-outline-danger w-100 rounded-pill" data-bs-toggle="modal" data-bs-target="#cleanModal">
                    <i class="bi bi-trash3 me-1"></i> Clean Database
                </button>
            </div>
        </div>
    </div>

    <!-- ===================== Kolom kanan: Health ===================== -->
    <div class="col-xl-7">
        <div class="card-soft mb-3">
            <div class="card-header"><i class="bi bi-hdd-stack me-1 text-primary"></i> Storage Monitor <span class="small text-muted fw-normal">(kuota <?= e(format_bytes($quota, 0)) ?> NVMe)</span></div>
            <div class="card-body">
                <div class="d-flex justify-content-between small mb-1">
                    <span>Terpakai (file proyek + database)</span>
                    <strong><?= e(format_bytes($used)) ?> &middot; <?= number_format($pct, 2, ',', '.') ?>%</strong>
                </div>
                <div class="progress mb-3">
                    <div class="progress-bar <?= $pct > 85 ? 'bg-danger' : ($pct > 60 ? 'bg-warning' : '') ?>" style="width: <?= max(0.5, $pct) ?>%"></div>
                </div>
                <div class="row g-2 text-center">
                    <?php foreach ([
                        'Total Proyek' => [$h['storage']['project'], 'bi-folder2', 'bg-blue'],
                        'uploads/'     => [$h['storage']['uploads'], 'bi-cloud-arrow-up', 'bg-green'],
                        'logs/'        => [$h['storage']['logs'], 'bi-journal-text', 'bg-amber'],
                        'temp/'        => [$h['storage']['temp'], 'bi-file-earmark-pdf', 'bg-purple'],
                    ] as $label => [$s, $icon, $bg]): ?>
                        <div class="col-6 col-md-3">
                            <div class="border rounded-4 p-2 h-100">
                                <div class="stat-icon <?= $bg ?> mx-auto mb-1" style="width:34px;height:34px;font-size:1rem;border-radius:10px"><i class="bi <?= $icon ?>"></i></div>
                                <div class="fw-semibold small"><?= e(format_bytes($s['bytes'])) ?></div>
                                <div class="text-muted" style="font-size:.72rem"><?= e($label) ?> &middot; <?= (int) $s['files'] ?> file</div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="small text-muted mt-2">Database: <?= e(format_bytes($h['db_size'])) ?></div>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-md-6">
                <div class="card-soft h-100">
                    <div class="card-header"><i class="bi bi-heart-pulse me-1 text-primary"></i> System Health</div>
                    <div class="health-row"><span>PHP <?= e($h['php_version']) ?></span><?= $okIcon($h['php_ok'], 'OK', 'Butuh ≥ 8.1') ?></div>
                    <div class="health-row"><span>MySQL <?= e($h['db']['ok'] ? $h['db']['version'] : '') ?></span><?= $okIcon($h['db']['ok'], 'Terhubung', 'Gagal') ?></div>
                    <?php foreach ($h['extensions'] as $x): ?>
                        <div class="health-row">
                            <span><code><?= e($x['name']) ?></code> <?= $x['required'] ? '<small class="text-danger">wajib</small>' : '<small class="text-muted">opsional</small>' ?></span>
                            <?= $x['loaded'] ? $okIcon(true, 'Aktif') : ($x['required'] ? $okIcon(false, '', 'Tidak ada') : '<span class="badge-soft badge-soft-secondary">Tidak ada</span>') ?>
                        </div>
                    <?php endforeach; ?>
                    <?php foreach ($h['dirs'] as $d): ?>
                        <div class="health-row"><span><i class="bi bi-folder me-1 text-muted"></i><?= e($d['name']) ?>/</span><?= $okIcon($d['writable'], 'Writable', $d['exists'] ? 'Read-only' : 'Tidak ada') ?></div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card-soft mb-3">
                    <div class="card-header"><i class="bi bi-server me-1 text-primary"></i> Server</div>
                    <?php foreach ($h['server'] as $k => $v): ?>
                        <div class="health-row"><span class="text-muted"><?= e($k) ?></span><span class="text-end text-truncate ms-2" style="max-width:60%"><?= e((string) $v) ?></span></div>
                    <?php endforeach; ?>
                    <div class="health-row"><span class="text-muted">MAIL_MODE</span><span class="badge-soft badge-soft-info"><?= e(MAIL_MODE) ?></span></div>
                </div>
                <div class="card-soft">
                    <div class="card-header"><i class="bi bi-table me-1 text-primary"></i> Jumlah Baris Tabel</div>
                    <?php foreach ($h['tables'] as $t => $c): ?>
                        <div class="health-row"><code><?= e($t) ?></code><span class="fw-semibold"><?= number_format($c, 0, ',', '.') ?></span></div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="card-soft mt-3">
            <div class="card-header"><i class="bi bi-journal-code me-1 text-primary"></i> File Log</div>
            <?php if (!$logFiles): ?>
                <div class="empty-state py-3"><p class="small mb-0">Belum ada file log.</p></div>
            <?php else: ?>
                <?php foreach ($logFiles as $f): ?>
                    <div class="health-row gap-2">
                        <span class="text-truncate"><i class="bi bi-file-text me-1 text-muted"></i><?= e($f['name']) ?></span>
                        <div class="d-flex align-items-center gap-2 flex-shrink-0">
                            <span class="small text-muted"><?= e(format_bytes($f['size'])) ?> &middot; <?= date('d/m H:i', $f['mtime']) ?></span>
                            <a href="<?= e(url('modules/developer/developer.php?download_log=' . urlencode($f['name']))) ?>"
                               class="btn btn-soft btn-sm rounded-pill py-0 px-2"
                               title="Unduh <?= e($f['name']) ?>">
                                <i class="bi bi-download me-1"></i>Unduh
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ===================== Modal Clean Database (konfirmasi ganda) ===================== -->
<div class="modal fade" id="cleanModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content border-0 rounded-4" id="cleanForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="clean">
            <!-- Langkah 1 -->
            <div id="cleanStep1">
                <div class="modal-body p-4">
                    <div class="confirm-icon mb-3"><i class="bi bi-exclamation-triangle"></i></div>
                    <h5 class="text-center fw-bold">Kosongkan database?</h5>
                    <p class="small text-muted text-center">Data berikut akan <strong>dihapus permanen</strong>:</p>
                    <ul class="small mb-3">
                        <li>Semua karyawan &amp; akun SPV/karyawan</li>
                        <li>Jadwal, perbantuan (BKO), izin/cuti &amp; file bukti izin</li>
                        <li>Absensi, periode &amp; slip gaji, SP, pengumuman</li>
                    </ul>
                    <div class="form-check bg-light rounded-3 p-2 ps-5">
                        <input class="form-check-input" type="checkbox" name="reset_branches" value="1" id="resetBranches">
                        <label class="form-check-label small" for="resetBranches">Reset juga master cabang ke 21 cabang default</label>
                    </div>
                    <div class="alert alert-info alert-soft small mt-3 mb-0"><i class="bi bi-shield-check me-1"></i>Akun Admin DC tetap aman. Disarankan download backup terlebih dahulu.</div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-light rounded-pill px-4" data-bs-dismiss="modal">Batal</button>
                    <button type="button" class="btn btn-danger rounded-pill px-4" id="cleanNext">Saya mengerti, lanjut</button>
                </div>
            </div>
            <!-- Langkah 2 -->
            <div id="cleanStep2" class="d-none">
                <div class="modal-body p-4">
                    <h5 class="fw-bold mb-1">Konfirmasi terakhir</h5>
                    <p class="small text-muted">Ketik <code class="fs-6">RESET</code> untuk mengonfirmasi penghapusan.</p>
                    <input type="text" class="form-control form-control-lg text-center font-monospace" name="confirm_text" id="confirmText2" autocomplete="off" placeholder="RESET" spellcheck="false">
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-light rounded-pill px-4" id="cleanBack">Kembali</button>
                    <button type="submit" class="btn btn-danger rounded-pill px-4" id="cleanSubmit" disabled><i class="bi bi-trash3 me-1"></i>Hapus Sekarang</button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var s1 = document.getElementById('cleanStep1'), s2 = document.getElementById('cleanStep2');
    var input = document.getElementById('confirmText2'), btn = document.getElementById('cleanSubmit');
    var modal = document.getElementById('cleanModal');
    function step(n) {
        s1.classList.toggle('d-none', n !== 1);
        s2.classList.toggle('d-none', n !== 2);
        if (n === 2) setTimeout(function () { input.focus(); }, 50);
    }
    document.getElementById('cleanNext').addEventListener('click', function () { step(2); });
    document.getElementById('cleanBack').addEventListener('click', function () { step(1); });
    input.addEventListener('input', function () { btn.disabled = input.value !== 'RESET'; });
    modal.addEventListener('hidden.bs.modal', function () { step(1); input.value = ''; btn.disabled = true; });
    document.getElementById('cleanForm').addEventListener('submit', function (e) {
        if (input.value !== 'RESET') { e.preventDefault(); return; }
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Menghapus...';
    });
    var attChk = document.getElementById('seedWithAtt');
    if (attChk) {
        attChk.addEventListener('change', function () {
            document.querySelectorAll('.seed-att-val').forEach(function (el) { el.disabled = !attChk.checked; });
        });
    }
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
