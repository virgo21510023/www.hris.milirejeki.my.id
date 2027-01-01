<?php
/**
 * Modul Payroll & Slip Gaji.
 * - Admin DC: Daftar periode, ringkasan, generate PDF, tombol "Kirim Semua ke Email" (antrean), & proses antrean.
 * - Karyawan: Daftar Slip Gaji Saya (mobile-friendly) + tombol download PDF.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_login();
require_once __DIR__ . '/PayrollHelper.php';

$pdo  = db();
$u    = current_user();
$role = $u['role'];
PayrollHelper::ensureSchema($pdo);

$activeMenu = 'payroll';

/* =====================================================================
   TAMPILAN KARYAWAN — Slip Gaji Saya
   ===================================================================== */
if (in_array($role, ['karyawan', 'admin_cabang'], true)) {
    $pageTitle = 'Slip Gaji Saya';
    $slips = [];
    if ($u['employee_id']) {
        $st = $pdo->prepare(
            "SELECT p.id, p.net_salary, p.sent_at, pp.period_month, pp.period_year, pp.status AS period_status
               FROM payrolls p
               JOIN payroll_periods pp ON pp.id = p.period_id
              WHERE p.employee_id = ? AND pp.status IN ('locked','sending','sent')
           ORDER BY pp.period_year DESC, pp.period_month DESC"
        );
        $st->execute([$u['employee_id']]);
        $slips = $st->fetchAll();
    }

    require __DIR__ . '/../../includes/header.php';
    ?>
    <div class="mx-auto" style="max-width:640px">
        <div class="mb-3">
            <h2 class="h5 fw-bold mb-0">Slip Gaji Saya</h2>
            <p class="text-muted small mb-0">Unduh slip gaji resmi dalam format PDF</p>
        </div>

        <?php if (!$slips): ?>
            <div class="card-soft">
                <div class="empty-state">
                    <div class="empty-icon"><i class="bi bi-receipt"></i></div>
                    <h6 class="mt-3 text-dark">Belum ada slip gaji</h6>
                    <p class="small mb-0">Slip gaji akan muncul di sini setelah diterbitkan oleh HRD.</p>
                </div>
            </div>
        <?php else: ?>
            <div class="d-grid gap-2">
                <?php foreach ($slips as $s): ?>
                    <div class="card-soft p-3 d-flex align-items-center justify-content-between gap-3">
                        <div class="d-flex align-items-center gap-3">
                            <div class="stat-icon bg-blue"><i class="bi bi-file-earmark-pdf"></i></div>
                            <div>
                                <div class="fw-bold"><?= e(BULAN_ID[(int) $s['period_month']] . ' ' . $s['period_year']) ?></div>
                                <div class="small text-muted">Take Home Pay: <strong class="text-dark"><?= e(rupiah($s['net_salary'])) ?></strong></div>
                            </div>
                        </div>
                        <a href="<?= e(url('modules/payroll/pdf.php?id=' . $s['id'] . '&download=1')) ?>" class="btn btn-primary btn-sm rounded-pill px-3">
                            <i class="bi bi-download me-1"></i>PDF
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php
    require __DIR__ . '/../../includes/footer.php';
    exit;
}

/* =====================================================================
   TAMPILAN ADMIN DC
   ===================================================================== */
require_role('admin_dc');

// Handler POST aksi periode
if (is_post()) {
    verify_csrf();
    $action   = (string) input('action');
    $periodId = (int) input('period_id', 0);

    if ($action === 'queue_all' && $periodId > 0) {
        $pdo->prepare("UPDATE payroll_periods SET status = 'sending' WHERE id = ?")->execute([$periodId]);
        $pdo->prepare(
            "UPDATE payrolls p JOIN employees e ON e.id = p.employee_id
                SET p.email_status = 'pending'
              WHERE p.period_id = ? AND e.email IS NOT NULL AND e.email <> '' AND p.email_status <> 'sent'"
        )->execute([$periodId]);
        write_log('payroll', "QUEUE_ALL period_id={$periodId} by={$u['username']}");
        flash('success', 'Periode masuk antrean pengiriman email (status: sending). Cron job akan mengirim 5 slip per siklus, atau klik "Proses Antrean Sekarang".');
        redirect('modules/payroll/index.php?period_id=' . $periodId);
    }

    if ($action === 'publish_only' && $periodId > 0) {
        $pdo->prepare("UPDATE payroll_periods SET status = 'locked' WHERE id = ?")->execute([$periodId]);
        write_log('payroll', "PUBLISH_ONLY period_id={$periodId} by={$u['username']}");
        flash('success', 'Slip gaji periode ini berhasil diterbitkan ke akun masing-masing karyawan tanpa mengirim email.');
        redirect('modules/payroll/index.php?period_id=' . $periodId);
    }

    if ($action === 'unpublish_draft' && $periodId > 0) {
        $pdo->prepare("UPDATE payroll_periods SET status = 'draft' WHERE id = ? AND status = 'locked'")->execute([$periodId]);
        write_log('payroll', "UNPUBLISH_DRAFT period_id={$periodId} by={$u['username']}");
        flash('info', 'Periode dikembalikan ke status Draft (disembunyikan dari akun karyawan).');
        redirect('modules/payroll/index.php?period_id=' . $periodId);
    }

    if ($action === 'retry_one') {
        $payId = (int) input('payroll_id', 0);
        $pdo->prepare("UPDATE payrolls SET email_status = 'pending' WHERE id = ?")->execute([$payId]);
        if ($periodId > 0) {
            $pdo->prepare("UPDATE payroll_periods SET status = 'sending' WHERE id = ?")->execute([$periodId]);
        }
        flash('info', 'Slip dimasukkan kembali ke antrean email.');
        redirect('modules/payroll/index.php?period_id=' . $periodId);
    }

    if ($action === 'retry_failed' && $periodId > 0) {
        $stRetry = $pdo->prepare(
            "UPDATE payrolls p JOIN employees e ON e.id = p.employee_id
                SET p.email_status = 'pending'
              WHERE p.period_id = ? AND p.email_status = 'failed' AND e.email IS NOT NULL AND e.email <> ''"
        );
        $stRetry->execute([$periodId]);
        $requeued = $stRetry->rowCount();
        if ($requeued > 0) {
            $pdo->prepare("UPDATE payroll_periods SET status = 'sending' WHERE id = ?")->execute([$periodId]);
            write_log('payroll', "RETRY_FAILED period_id={$periodId} count={$requeued} by={$u['username']}");
            flash('success', "{$requeued} email berstatus gagal telah dimasukkan kembali ke antrean pengiriman.");
        } else {
            flash('info', 'Tidak ada email gagal dengan alamat email valid untuk dikirim ulang.');
        }
        redirect('modules/payroll/index.php?period_id=' . $periodId);
    }

    if ($action === 'test_smtp') {
        $testEmail = trim((string) input('test_email'));
        if (!filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
            flash('danger', 'Masukkan alamat email tujuan uji coba yang valid.');
            redirect('modules/payroll/index.php' . ($periodId > 0 ? '?period_id=' . $periodId : ''));
        }
        if (MAIL_MODE === 'log') {
            write_log('email_simulasi', "TEST_SMTP to={$testEmail} by={$u['username']}");
            flash('warning', "MAIL_MODE saat ini masih 'log' (simulasi). Uji coba dicatat ke logs/email_simulasi.log. Ubah MAIL_MODE menjadi 'smtp' di config/config.php untuk mengirim email sungguhan.");
            redirect('modules/payroll/index.php' . ($periodId > 0 ? '?period_id=' . $periodId : ''));
        }
        try {
            require_once __DIR__ . '/../../libs/SimpleSMTP.php';
            $subject = 'Tes Konfigurasi SMTP — ' . APP_COMPANY;
            $body = '<div style="font-family:Arial,sans-serif;max-width:520px;margin:auto;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden">'
                . '<div style="background:#0f2942;color:#fff;padding:16px 20px;border-bottom:3px solid #f59e0b"><strong>' . e(APP_COMPANY) . '</strong> — Tes SMTP HRIS</div>'
                . '<div style="padding:20px;font-size:14px;color:#334155">'
                . '<p style="margin-top:0">Konfigurasi email SMTP pada portal HRIS <strong>berhasil terhubung dan mengirim email!</strong></p>'
                . '<p style="font-size:12px;color:#64748b;margin-bottom:0">Waktu kirim: ' . date('d/m/Y H:i:s') . ' &middot; Host: ' . e(SMTP_HOST) . ':' . (int) SMTP_PORT . ' (' . e(SMTP_SECURE) . ')</p>'
                . '</div></div>';
            SimpleSMTP::send($testEmail, $u['name'] ?: 'Admin DC', $subject, $body);
            flash('success', "Email uji coba berhasil dikirim ke {$testEmail}! Cek kotak masuk (atau folder Spam).");
        } catch (Throwable $ex) {
            write_log('email_error', "TEST_SMTP_FAIL to={$testEmail} err=" . $ex->getMessage());
            flash('danger', 'Gagal mengirim email uji coba: ' . $ex->getMessage());
        }
        redirect('modules/payroll/index.php' . ($periodId > 0 ? '?period_id=' . $periodId : ''));
    }
}

$periods = $pdo->query('SELECT * FROM payroll_periods ORDER BY period_year DESC, period_month DESC')->fetchAll();
$periodId = (int) input('period_id', $periods[0]['id'] ?? 0);
$activePeriod = null;
foreach ($periods as $p) {
    if ((int) $p['id'] === $periodId) $activePeriod = $p;
}

$slips = [];
$stats = ['total' => 0, 'net' => 0.0, 'sent' => 0, 'pending' => 0, 'failed' => 0];
if ($activePeriod) {
    // Hindari p.* (kolom TEXT detail_json) dan ORDER BY lintas-tabel agar MariaDB tidak membuat temp table di /tmp
    $st = $pdo->prepare(
        'SELECT p.id, p.period_id, p.employee_id, p.net_salary, p.email_status, p.sent_at,
                e.nik, e.full_name, e.email, e.phone, b.id AS branch_id, b.name AS branch_name
           FROM payrolls p
           JOIN employees e ON e.id = p.employee_id
      LEFT JOIN branches b ON b.id = e.origin_branch_id
          WHERE p.period_id = ?'
    );
    $st->execute([$periodId]);
    $slips = $st->fetchAll();
    usort($slips, static function (array $a, array $b): int {
        $ba = (int) ($a['branch_id'] ?? PHP_INT_MAX);
        $bb = (int) ($b['branch_id'] ?? PHP_INT_MAX);
        return ($ba <=> $bb) ?: strcasecmp((string) $a['full_name'], (string) $b['full_name']);
    });
    foreach ($slips as $s) {
        $stats['total']++;
        $stats['net'] += (float) $s['net_salary'];
        if (isset($stats[$s['email_status']])) $stats[$s['email_status']]++;
    }
}

$pageTitle = 'Payroll & Slip Gaji';
require __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0">Payroll &amp; Slip Gaji</h2>
        <p class="text-muted small mb-0">Mode Email: <span class="badge-soft badge-soft-info"><?= e(strtoupper(MAIL_MODE)) ?></span></p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <button type="button" class="btn btn-soft btn-sm rounded-pill px-3" data-bs-toggle="modal" data-bs-target="#testSmtpModal">
            <i class="bi bi-envelope-check me-1"></i>Tes Email SMTP
        </button>
        <a href="<?= e(url('modules/payroll/import.php')) ?>" class="btn btn-primary btn-sm rounded-pill px-3"><i class="bi bi-upload me-1"></i>Import Excel Keuangan</a>
    </div>
</div>

<?php if (!$periods): ?>
    <div class="card-soft">
        <div class="empty-state">
            <div class="empty-icon"><i class="bi bi-wallet2"></i></div>
            <h6 class="mt-3 text-dark">Belum ada periode payroll</h6>
            <p class="small mb-3">Mulai dengan mengunggah file Excel/CSV rekap gaji dari bagian keuangan.</p>
            <a href="<?= e(url('modules/payroll/import.php')) ?>" class="btn btn-primary btn-sm rounded-pill px-4">Import Payroll</a>
        </div>
    </div>
<?php else: ?>
    <div class="card-soft p-3 mb-3 d-flex flex-wrap align-items-center gap-2">
        <form method="get" class="d-flex align-items-center gap-2">
            <label class="small fw-semibold mb-0">Periode:</label>
            <select name="period_id" class="form-select form-select-sm w-auto rounded-pill" data-autosubmit>
                <?php
                $statusLabels = [
                    'draft'   => 'DRAFT',
                    'locked'  => 'TERBIT DI AKUN',
                    'sending' => 'MENGIRIM EMAIL',
                    'sent'    => 'TERKIRIM',
                ];
                foreach ($periods as $p):
                    $stLbl = $statusLabels[$p['status']] ?? strtoupper((string) $p['status']); ?>
                    <option value="<?= (int) $p['id'] ?>" <?= (int) $p['id'] === $periodId ? 'selected' : '' ?>>
                        <?= e(BULAN_ID[(int) $p['period_month']] . ' ' . $p['period_year']) ?> (<?= e($stLbl) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
        <?php if ($activePeriod): ?>
            <div class="ms-md-auto d-flex flex-wrap gap-2">
                <?php if ($activePeriod['status'] === 'draft'): ?>
                    <form method="post" class="d-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="publish_only">
                        <input type="hidden" name="period_id" value="<?= $periodId ?>">
                        <button type="submit" class="btn btn-success btn-sm rounded-pill px-3"
                                data-confirm-title="Terbitkan ke akun karyawan?"
                                data-confirm="Seluruh slip gaji periode ini akan langsung muncul di akun masing-masing karyawan (menu Slip Gaji) TANPA mengirim email.">
                            <i class="bi bi-eye me-1"></i>Terbitkan ke Akun (Tanpa Email)
                        </button>
                    </form>
                <?php elseif ($activePeriod['status'] === 'locked'): ?>
                    <form method="post" class="d-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="unpublish_draft">
                        <input type="hidden" name="period_id" value="<?= $periodId ?>">
                        <button type="submit" class="btn btn-outline-secondary btn-sm rounded-pill px-3"
                                data-confirm-title="Tarik kembali ke Draft?"
                                data-confirm="Slip gaji periode ini akan disembunyikan kembali dari akun karyawan sampai diterbitkan ulang.">
                            <i class="bi bi-eye-slash me-1"></i>Tarik ke Draft
                        </button>
                    </form>
                <?php endif; ?>
                <?php if ($stats['failed'] > 0): ?>
                    <form method="post" class="d-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="retry_failed">
                        <input type="hidden" name="period_id" value="<?= $periodId ?>">
                        <button type="submit" class="btn btn-danger btn-sm rounded-pill px-3"
                                data-confirm-title="Kirim ulang semua yang gagal?"
                                data-confirm="Sebanyak <?= (int) $stats['failed'] ?> slip berstatus Failed yang memiliki alamat email akan dimasukkan kembali ke antrean pengiriman (cron job berjalan otomatis tiap 2 menit).">
                            <i class="bi bi-arrow-repeat me-1"></i>Kirim Ulang Gagal (<?= (int) $stats['failed'] ?>)
                        </button>
                    </form>
                <?php endif; ?>
                <form method="post" class="d-inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="queue_all">
                    <input type="hidden" name="period_id" value="<?= $periodId ?>">
                    <button type="submit" class="btn btn-primary btn-sm rounded-pill px-3"
                            data-confirm-title="Kirim semua slip via email?"
                            data-confirm="Periode ini akan dikunci (status: sending) dan seluruh slip yang memiliki alamat email akan masuk antrean pengiriman (MAIL_MODE=<?= e(MAIL_MODE) ?>).">
                        <i class="bi bi-send me-1"></i>Kirim Semua ke Email
                    </button>
                </form>
            </div>
        <?php endif; ?>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-6 col-xl-3"><div class="card-soft stat-card"><div class="stat-icon bg-blue"><i class="bi bi-people"></i></div><div><div class="stat-value"><?= $stats['total'] ?></div><div class="stat-label">Total Slip</div></div></div></div>
        <div class="col-6 col-xl-3"><div class="card-soft stat-card"><div class="stat-icon bg-green"><i class="bi bi-cash-stack"></i></div><div class="min-w-0"><div class="stat-value" style="font-size:clamp(.88rem,2.6vw,1.1rem);word-break:break-word"><?= e(rupiah($stats['net'])) ?></div><div class="stat-label">Total THP</div></div></div></div>
        <div class="col-6 col-xl-3"><div class="card-soft stat-card"><div class="stat-icon bg-amber"><i class="bi bi-hourglass-split"></i></div><div><div class="stat-value" id="statPending"><?= $stats['pending'] ?></div><div class="stat-label">Antrean Email</div></div></div></div>
        <div class="col-6 col-xl-3"><div class="card-soft stat-card"><div class="stat-icon bg-purple"><i class="bi bi-envelope-check"></i></div><div><div class="stat-value" id="statSent"><?= $stats['sent'] ?></div><div class="stat-label" id="statSentLabel">Terkirim<?= $stats['failed'] ? " ({$stats['failed']} gagal)" : '' ?></div></div></div></div>
    </div>

    <?php
    $isSendingInit = $activePeriod && ($activePeriod['status'] === 'sending' || $stats['pending'] > 0);
    $showProgress  = $activePeriod && ($isSendingInit || $stats['failed'] > 0);
    $withEmailInit = 0;
    foreach ($slips as $sl) {
        if (trim((string) ($sl['email'] ?? '')) !== '') $withEmailInit++;
    }
    $doneInit = $stats['sent'] + $stats['failed'];
    $pctInit  = $withEmailInit > 0 ? (int) min(100, round(($doneInit / $withEmailInit) * 100)) : 0;
    $sentPctInit = $withEmailInit > 0 ? round(($stats['sent'] / $withEmailInit) * 100, 1) : 0;
    $failPctInit = $withEmailInit > 0 ? round(($stats['failed'] / $withEmailInit) * 100, 1) : 0;
    ?>
    <?php if ($showProgress): ?>
        <div class="card-soft p-3 mb-3" id="emailProgressCard" data-period-id="<?= (int) $periodId ?>" data-sending="<?= $isSendingInit ? '1' : '0' ?>">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                <div class="d-flex align-items-center gap-2">
                    <span class="badge-soft badge-soft-<?= $isSendingInit ? 'warning' : ($stats['failed'] > 0 ? 'danger' : 'success') ?>" id="progStatusBadge">
                        <i class="bi <?= $isSendingInit ? 'bi-broadcast' : ($stats['failed'] > 0 ? 'bi-exclamation-triangle' : 'bi-check-circle') ?> me-1"></i>
                        <span id="progStatusText"><?= $isSendingInit ? 'Mengirim Realtime...' : ($stats['failed'] > 0 ? 'Selesai dengan Gagal' : 'Selesai Terkirim') ?></span>
                    </span>
                    <span class="small fw-semibold" id="progPercent"><?= $pctInit ?>%</span>
                </div>
                <div class="small text-muted d-flex align-items-center gap-2">
                    <span id="progSummary"><?= $doneInit ?> / <?= $withEmailInit ?> diproses</span>
                    <span>&middot;</span>
                    <span id="progUpdated">Update <?= date('H:i:s') ?></span>
                    <button type="button" class="btn btn-light btn-sm rounded-pill py-0 px-2" id="progRefreshBtn" title="Segarkan sekarang">
                        <i class="bi bi-arrow-clockwise"></i>
                    </button>
                </div>
            </div>
            <div class="progress rounded-pill" style="height: 10px;" role="progressbar" aria-valuenow="<?= $pctInit ?>" aria-valuemin="0" aria-valuemax="100">
                <div id="progBarSent" class="progress-bar bg-success<?= $isSendingInit ? ' progress-bar-striped progress-bar-animated' : '' ?>" style="width: <?= $sentPctInit ?>%"></div>
                <div id="progBarFail" class="progress-bar bg-danger" style="width: <?= $failPctInit ?>%"></div>
            </div>
        </div>
    <?php endif; ?>

    <div class="card-soft">
        <div class="table-responsive">
            <table class="table table-modern">
                <thead>
                <tr>
                    <th>Karyawan</th>
                    <th>Cabang</th>
                    <th class="text-end">Take Home Pay</th>
                    <th>Status Email</th>
                    <th class="text-end">Aksi</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($slips as $s): ?>
                    <tr>
                        <td>
                            <div class="fw-semibold"><?= e($s['full_name']) ?></div>
                            <div class="small text-muted"><?= e($s['nik']) ?> &middot; <?= e($s['email'] ?: 'Tanpa email') ?></div>
                        </td>
                        <td class="small"><?= e($s['branch_name'] ?? '-') ?></td>
                        <td class="text-end font-monospace fw-semibold"><?= e(rupiah($s['net_salary'])) ?></td>
                        <td data-payroll-status="<?= (int) $s['id'] ?>">
                            <?php
                            $emCls = match ($s['email_status']) {
                                'sent' => 'success', 'failed' => 'danger', default => 'warning'
                            };
                            ?>
                            <span class="badge-soft badge-soft-<?= $emCls ?>"><?= e(ucfirst($s['email_status'])) ?></span>
                            <?php if ($s['sent_at']): ?><div class="text-muted" style="font-size:.7rem"><?= e(date('d/m H:i', strtotime($s['sent_at']))) ?></div><?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <a href="<?= e(url('modules/payroll/pdf.php?id=' . $s['id'])) ?>" target="_blank" class="btn btn-soft btn-sm rounded-pill px-2"><i class="bi bi-file-earmark-pdf me-1"></i>PDF</a>
                            <?php if (empty($s['email'])):
                                $waDigits = preg_replace('/\D+/', '', (string) ($s['phone'] ?? ''));
                                if (str_starts_with($waDigits, '0')) {
                                    $waDigits = '62' . substr($waDigits, 1);
                                } elseif ($waDigits !== '' && str_starts_with($waDigits, '8')) {
                                    $waDigits = '62' . $waDigits;
                                }
                                $pLabel = $activePeriod ? (BULAN_ID[(int) $activePeriod['period_month']] . ' ' . $activePeriod['period_year']) : '';
                                $slipUrl = (BASE_URL !== '' ? BASE_URL : 'https://www.hris.milirejeki.my.id') . '/modules/payroll/pdf.php?id=' . (int) $s['id'];
                                $waText = "Halo *{$s['full_name']}*,\n\n"
                                    . "Slip Gaji Anda periode *{$pLabel}* dari *" . APP_COMPANY . "* sudah tersedia.\n\n"
                                    . "*Total Diterima (THP):* " . rupiah($s['net_salary']) . "\n\n"
                                    . "Silakan lihat & unduh slip gaji PDF Anda melalui portal HRIS:\n"
                                    . "{$slipUrl}\n\n"
                                    . "Tips Akses Portal HRIS:\n"
                                    . "• Username: *{$s['nik']}*\n"
                                    . "• Password awal: tanggal lahir format *DDMMYYYY* (jika belum diubah)\n"
                                    . "• Di portal HRIS Anda juga bisa melihat *Jadwal Kerja*, *Arsip Slip Gaji Bulan Sebelumnya*, dan *Pengajuan Izin*.\n\n"
                                    . "_Dokumen ini bersifat rahasia. Demi keamanan, Anda tetap diminta login saat membuka link._";
                                $waHref = 'https://wa.me/' . $waDigits . '?text=' . rawurlencode($waText);
                                ?>
                                <a href="<?= e($waHref) ?>" target="_blank" rel="noopener"
                                   class="btn btn-success btn-sm rounded-pill px-2 ms-1"
                                   title="<?= $waDigits !== '' ? 'Kirim via WhatsApp ke ' . e($s['phone']) : 'Kirim via WhatsApp (pilih kontak manual — no. HP belum diisi)' ?>">
                                    <i class="bi bi-whatsapp me-1"></i>WA
                                </a>
                            <?php endif; ?>
                            <?php if ($s['email_status'] === 'failed' && !empty($s['email'])): ?>
                                <form method="post" class="d-inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="retry_one">
                                    <input type="hidden" name="period_id" value="<?= $periodId ?>">
                                    <input type="hidden" name="payroll_id" value="<?= (int) $s['id'] ?>">
                                    <button type="submit" class="btn btn-light btn-sm rounded-pill px-2" title="Kirim ulang"><i class="bi bi-arrow-repeat"></i></button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="p-3 border-top small text-muted">
            <i class="bi bi-terminal me-1"></i>Cron Job cPanel (tiap 2 menit): <code>*/2 * * * * /usr/local/bin/php <?= e(ROOT_PATH) ?>/cron/send_payroll_emails.php</code>
        </div>
    </div>
<?php endif; ?>

<!-- Modal Tes Kirim Email SMTP -->
<div class="modal fade" id="testSmtpModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <form method="post" class="modal-content border-0 rounded-4 needs-validation" novalidate data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="test_smtp">
            <input type="hidden" name="period_id" value="<?= (int) $periodId ?>">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold">Tes Email SMTP</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-2">
                    Mode aktif: <strong><?= e(strtoupper(MAIL_MODE)) ?></strong><br>
                    Host: <code><?= e(SMTP_HOST) ?>:<?= (int) SMTP_PORT ?></code> (<?= e(SMTP_SECURE) ?>)
                </p>
                <label class="form-label required" for="test_email">Email Tujuan Uji Coba</label>
                <input type="email" name="test_email" id="test_email" class="form-control" required placeholder="emailanda@gmail.com">
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary rounded-pill px-4"><i class="bi bi-send me-1"></i>Kirim Tes</button>
            </div>
        </form>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var card = document.getElementById('emailProgressCard');
    if (!card) return;

    var periodId = card.getAttribute('data-period-id');
    var apiUrl = <?= json_encode(url('modules/payroll/progress_api.php')) ?> + '?period_id=' + encodeURIComponent(periodId);
    var statPending   = document.getElementById('statPending');
    var statSent      = document.getElementById('statSent');
    var statSentLabel = document.getElementById('statSentLabel');
    var barSent       = document.getElementById('progBarSent');
    var barFail       = document.getElementById('progBarFail');
    var statusBadge   = document.getElementById('progStatusBadge');
    var statusText    = document.getElementById('progStatusText');
    var percentEl     = document.getElementById('progPercent');
    var summaryEl     = document.getElementById('progSummary');
    var updatedEl     = document.getElementById('progUpdated');
    var refreshBtn    = document.getElementById('progRefreshBtn');
    var timer         = null;

    function badgeClass(st) {
        if (st === 'sent') return 'badge-soft-success';
        if (st === 'failed') return 'badge-soft-danger';
        return 'badge-soft-warning';
    }

    function applyUpdate(d) {
        if (!d || !d.ok) return;
        var denom = d.with_email > 0 ? d.with_email : Math.max(1, d.total);
        var sentPct = Math.round((d.sent / denom) * 1000) / 10;
        var failPct = Math.round((d.failed / denom) * 1000) / 10;
        var isSending = (d.period_status === 'sending' || d.pending > 0);

        if (statPending) statPending.textContent = d.pending;
        if (statSent) statSent.textContent = d.sent;
        if (statSentLabel) statSentLabel.textContent = 'Terkirim' + (d.failed > 0 ? ' (' + d.failed + ' gagal)' : '');
        if (barSent) {
            barSent.style.width = sentPct + '%';
            barSent.classList.toggle('progress-bar-striped', isSending);
            barSent.classList.toggle('progress-bar-animated', isSending);
        }
        if (barFail) barFail.style.width = failPct + '%';
        if (percentEl) percentEl.textContent = d.percent + '%';
        if (summaryEl) summaryEl.textContent = d.done + ' / ' + d.with_email + ' diproses';
        if (updatedEl) updatedEl.textContent = 'Update ' + d.updated_at;

        if (statusBadge && statusText) {
            statusBadge.className = 'badge-soft ' + (isSending ? 'badge-soft-warning' : (d.failed > 0 ? 'badge-soft-danger' : 'badge-soft-success'));
            statusText.textContent = isSending ? 'Mengirim Realtime...' : (d.failed > 0 ? 'Selesai dengan Gagal' : 'Selesai Terkirim');
        }

        if (d.items) {
            Object.keys(d.items).forEach(function (pid) {
                var td = document.querySelector('td[data-payroll-status="' + pid + '"]');
                if (!td) return;
                var info = d.items[pid];
                var label = info.status ? (info.status.charAt(0).toUpperCase() + info.status.slice(1)) : 'Pending';
                var html = '<span class="badge-soft ' + badgeClass(info.status) + '">' + label + '</span>';
                if (info.sent_at) {
                    html += '<div class="text-muted" style="font-size:.7rem">' + info.sent_at + '</div>';
                }
                td.innerHTML = html;
            });
        }

        if (!isSending) {
            if (timer) {
                clearInterval(timer);
                timer = null;
            }
            if (d.failed === 0) {
                card.classList.add('d-none');
            }
        }
    }

    function poll() {
        if (document.visibilityState === 'hidden') return;
        fetch(apiUrl, { cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(applyUpdate)
            .catch(function () {});
    }

    if (refreshBtn) {
        refreshBtn.addEventListener('click', poll);
    }

    if (card.getAttribute('data-sending') === '1') {
        timer = setInterval(poll, 5000);
    }
});
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
