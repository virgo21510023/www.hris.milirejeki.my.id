<?php
/**
 * Daftar & Persetujuan Pengajuan Izin, Sakit & Cuti.
 * - Admin DC & SPV: Filter status, jenis, cabang + Lightbox Bukti + Modal Setujui/Tolak.
 * - Karyawan: Riwayat pengajuan sendiri (mobile-friendly) + tombol Ajukan.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_login();

$pdo  = db();
$u    = current_user();
$role = $u['role'];

function leave_status_badge(string $status): string
{
    $map = [
        'menunggu'  => ['warning', 'Menunggu'],
        'disetujui' => ['success', 'Disetujui'],
        'ditolak'   => ['danger',  'Ditolak'],
    ];
    [$cls, $label] = $map[$status] ?? ['secondary', ucfirst($status)];
    return '<span class="badge-soft badge-soft-' . $cls . '">' . e($label) . '</span>';
}

function leave_type_badge(string $type): string
{
    $map = [
        'izin'  => ['info',    'Izin'],
        'sakit' => ['danger',  'Sakit'],
        'cuti'  => ['success', 'Cuti'],
    ];
    [$cls, $label] = $map[$type] ?? ['secondary', ucfirst($type)];
    return '<span class="badge-soft badge-soft-' . $cls . '">' . e($label) . '</span>';
}

function leave_days(string $start, string $end): int
{
    $diff = (int) round((strtotime($end) - strtotime($start)) / 86400) + 1;
    return max(1, $diff);
}

$activeMenu = 'leaves';

/* =====================================================================
   TAMPILAN KARYAWAN (Riwayat Pengajuan)
   ===================================================================== */
if ($role === 'karyawan') {
    $pageTitle = 'Pengajuan Izin';
    $rows = [];
    if ($u['employee_id']) {
        $st = $pdo->prepare(
            'SELECT l.*, u.username AS approver_name
               FROM leave_requests l
          LEFT JOIN users u ON u.id = l.approved_by
              WHERE l.employee_id = ?
           ORDER BY l.created_at DESC
              LIMIT 50'
        );
        $st->execute([$u['employee_id']]);
        $rows = $st->fetchAll();
    }

    require __DIR__ . '/../../includes/header.php';
    ?>
    <div class="mx-auto" style="max-width:640px">
        <div class="d-flex align-items-center justify-content-between mb-3">
            <div>
                <h2 class="h5 fw-bold mb-0">Riwayat Izin &amp; Cuti</h2>
                <p class="text-muted small mb-0"><?= count($rows) ?> pengajuan terakhir</p>
            </div>
            <?php if ($u['employee_id']): ?>
                <a href="<?= e(url('modules/leaves/create.php')) ?>" class="btn btn-primary btn-sm rounded-pill px-3">
                    <i class="bi bi-plus-lg me-1"></i>Ajukan
                </a>
            <?php endif; ?>
        </div>

        <?php if (!$rows): ?>
            <div class="card-soft">
                <div class="empty-state">
                    <div class="empty-icon"><i class="bi bi-envelope-paper"></i></div>
                    <h6 class="mt-3 text-dark">Belum ada pengajuan</h6>
                    <p class="small mb-3">Anda belum pernah mengajukan izin, sakit, atau cuti.</p>
                    <?php if ($u['employee_id']): ?>
                        <a href="<?= e(url('modules/leaves/create.php')) ?>" class="btn btn-primary btn-sm rounded-pill px-4">+ Ajukan Izin / Sakit</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php else: ?>
            <div class="d-grid gap-2">
                <?php foreach ($rows as $r):
                    $days = leave_days($r['start_date'], $r['end_date']);
                    ?>
                    <div class="card-soft p-3">
                        <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                            <div class="d-flex align-items-center gap-2">
                                <?= leave_type_badge($r['type']) ?>
                                <span class="small fw-semibold"><?= e(tgl_id($r['start_date'], true)) ?><?= $r['end_date'] !== $r['start_date'] ? ' – ' . e(tgl_id($r['end_date'], true)) : '' ?></span>
                                <span class="text-muted small">(<?= $days ?> hr)</span>
                            </div>
                            <?= leave_status_badge($r['status']) ?>
                        </div>
                        <p class="small mb-2"><?= nl2br(e($r['reason'])) ?></p>
                        <?php if (!empty($r['approval_note'])): ?>
                            <div class="small p-2 rounded-3 bg-light mb-2">
                                <strong>Catatan <?= e($r['approver_name'] ?: 'Admin') ?>:</strong> <?= e($r['approval_note']) ?>
                            </div>
                        <?php endif; ?>
                        <div class="d-flex align-items-center justify-content-between small text-muted">
                            <span>Diajukan <?= e(tgl_id($r['created_at'], true)) ?></span>
                            <div class="d-flex gap-2">
                                <?php if (!empty($r['attachment_path'])): ?>
                                    <button type="button" class="btn btn-soft btn-sm rounded-pill py-0 px-2 btn-preview"
                                            data-src="<?= e(url($r['attachment_path'])) ?>"
                                            data-title="Bukti <?= e(ucfirst($r['type'])) ?>">
                                        <i class="bi bi-paperclip me-1"></i>Bukti
                                    </button>
                                <?php endif; ?>
                                <?php if ($r['status'] === 'menunggu'): ?>
                                    <form method="post" action="<?= e(url('modules/leaves/action.php')) ?>" class="d-inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="cancel">
                                        <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                        <button type="submit" class="btn btn-light btn-sm rounded-pill py-0 px-2 text-danger"
                                                data-confirm-title="Batalkan pengajuan?" data-confirm="Pengajuan ini akan dihapus.">
                                            Batalkan
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php
} else {
    /* =====================================================================
       TAMPILAN ADMIN DC & SPV (Daftar & Persetujuan)
       ===================================================================== */
    $isAdmin   = $role === 'admin_dc';
    $canDecide = in_array($role, ['admin_dc', 'spv'], true); // admin_cabang: read-only
    $pageTitle = $isAdmin ? 'Izin, Sakit & Cuti' : ($canDecide ? 'Persetujuan Izin Cabang' : 'Riwayat Izin Cabang');

    $status  = (string) input('status');
    $type    = (string) input('type');
    $allowedBranchIds = user_branch_ids($u);
    $branch  = (int) input('branch', 0);
    $page    = max(1, (int) input('page', 1));
    $perPage = 20;

    if (!$isAdmin && empty($allowedBranchIds)) {
        abort(403, 'Akun Anda belum terhubung ke cabang. Hubungi Admin DC.');
    }
    if (!$isAdmin && $branch > 0 && !in_array($branch, $allowedBranchIds, true)) {
        $branch = 0;
    }

    $where  = [];
    $params = [];
    if (in_array($status, ['menunggu', 'disetujui', 'ditolak'], true)) {
        $where[] = 'l.status = :status';
        $params[':status'] = $status;
    }
    if (in_array($type, ['izin', 'sakit', 'cuti'], true)) {
        $where[] = 'l.type = :type';
        $params[':type'] = $type;
    }
    if ($branch > 0) {
        $where[] = 'e.origin_branch_id = :branch';
        $params[':branch'] = $branch;
    } elseif (!$isAdmin) {
        $inB = implode(',', array_map('intval', $allowedBranchIds));
        $where[] = "e.origin_branch_id IN ({$inB})";
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $cnt = $pdo->prepare("SELECT COUNT(*) FROM leave_requests l JOIN employees e ON e.id = l.employee_id $whereSql");
    $cnt->execute($params);
    $pg = paginate((int) $cnt->fetchColumn(), $perPage, $page);

    $st = $pdo->prepare(
        "SELECT l.*, e.full_name, e.nik, b.name AS branch_name, u.username AS approver_name
           FROM leave_requests l
           JOIN employees e ON e.id = l.employee_id
      LEFT JOIN branches b ON b.id = e.origin_branch_id
      LEFT JOIN users u ON u.id = l.approved_by
           $whereSql
       ORDER BY FIELD(l.status, 'menunggu', 'disetujui', 'ditolak'), l.created_at DESC
          LIMIT {$perPage} OFFSET {$pg['offset']}"
    );
    $st->execute($params);
    $rows = $st->fetchAll();

    // Hitung ringkasan per status
    if ($branch > 0) {
        $sumWhere = 'WHERE e.origin_branch_id = ' . (int) $branch;
    } elseif (!$isAdmin) {
        $inB = implode(',', array_map('intval', $allowedBranchIds));
        $sumWhere = "WHERE e.origin_branch_id IN ({$inB})";
    } else {
        $sumWhere = '';
    }
    $sumRows   = $pdo->query("SELECT l.status, COUNT(*) c FROM leave_requests l JOIN employees e ON e.id = l.employee_id $sumWhere GROUP BY l.status")->fetchAll();
    $summary   = ['menunggu' => 0, 'disetujui' => 0, 'ditolak' => 0];
    foreach ($sumRows as $sr) {
        $summary[$sr['status']] = (int) $sr['c'];
    }
    if ($isAdmin) {
        $branches = $pdo->query('SELECT id, name FROM branches ORDER BY is_active DESC, id')->fetchAll();
    } else {
        $inB = implode(',', array_map('intval', $allowedBranchIds));
        $branches = $pdo->query("SELECT id, name FROM branches WHERE id IN ({$inB}) ORDER BY is_active DESC, id")->fetchAll();
    }

    require __DIR__ . '/../../includes/header.php';
    ?>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div>
            <h2 class="h5 fw-bold mb-0"><?= e($pageTitle) ?></h2>
            <p class="text-muted small mb-0"><?= number_format($pg['total'], 0, ',', '.') ?> pengajuan ditemukan</p>
        </div>
        <?php if ($u['employee_id']): ?>
            <a href="<?= e(url('modules/leaves/create.php')) ?>" class="btn btn-primary btn-sm rounded-pill px-3"><i class="bi bi-plus-lg me-1"></i>Ajukan Sendiri</a>
        <?php endif; ?>
    </div>

    <div class="d-flex flex-wrap gap-2 mb-3">
        <?php foreach ([
            ''          => ['Semua', array_sum($summary)],
            'menunggu'  => ['Menunggu', $summary['menunggu']],
            'disetujui' => ['Disetujui', $summary['disetujui']],
            'ditolak'   => ['Ditolak', $summary['ditolak']],
        ] as $key => [$label, $count]): ?>
            <a href="<?= e(query_with(['status' => $key, 'page' => null])) ?>"
               class="btn btn-sm rounded-pill px-3 <?= $status === $key ? 'btn-primary' : 'btn-light' ?>">
                <?= e($label) ?> <span class="opacity-75 ms-1"><?= $count ?></span>
            </a>
        <?php endforeach; ?>
    </div>

    <div class="card-soft">
        <form class="filter-bar" method="get">
            <select name="status" class="form-select form-select-sm w-auto rounded-pill" data-autosubmit>
                <option value="">Semua status</option>
                <option value="menunggu" <?= $status === 'menunggu' ? 'selected' : '' ?>>Menunggu</option>
                <option value="disetujui" <?= $status === 'disetujui' ? 'selected' : '' ?>>Disetujui</option>
                <option value="ditolak" <?= $status === 'ditolak' ? 'selected' : '' ?>>Ditolak</option>
            </select>
            <select name="type" class="form-select form-select-sm w-auto rounded-pill" data-autosubmit>
                <option value="">Semua jenis</option>
                <option value="izin" <?= $type === 'izin' ? 'selected' : '' ?>>Izin</option>
                <option value="sakit" <?= $type === 'sakit' ? 'selected' : '' ?>>Sakit</option>
                <option value="cuti" <?= $type === 'cuti' ? 'selected' : '' ?>>Cuti</option>
            </select>
            <?php if ($isAdmin || count($branches) > 1): ?>
                <select name="branch" class="form-select form-select-sm w-auto rounded-pill" data-autosubmit>
                    <option value=""><?= $isAdmin ? 'Semua cabang' : 'Semua cabang saya' ?></option>
                    <?php foreach ($branches as $b): ?>
                        <option value="<?= (int) $b['id'] ?>" <?= $branch === (int) $b['id'] ? 'selected' : '' ?>><?= e($b['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <?php if ($status !== '' || $type !== '' || ($isAdmin && $branch > 0)): ?>
                <a href="<?= e(url('modules/leaves/index.php')) ?>" class="btn btn-light btn-sm rounded-pill px-3">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (!$rows): ?>
            <div class="empty-state">
                <div class="empty-icon"><i class="bi bi-envelope-check"></i></div>
                <p class="mt-3 mb-0">Tidak ada pengajuan yang cocok dengan filter.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-modern">
                    <thead>
                    <tr>
                        <th>Karyawan</th>
                        <th>Jenis &amp; Tanggal</th>
                        <th>Alasan</th>
                        <th>Bukti</th>
                        <th>Status</th>
                        <th class="text-end">Aksi</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $r):
                        $days = leave_days($r['start_date'], $r['end_date']);
                        ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?= e($r['full_name']) ?></div>
                                <div class="small text-muted"><?= e($r['branch_name'] ?? '-') ?></div>
                            </td>
                            <td class="text-nowrap">
                                <?= leave_type_badge($r['type']) ?>
                                <div class="small mt-1"><?= e(tgl_id($r['start_date'], true)) ?><?= $r['end_date'] !== $r['start_date'] ? ' – ' . e(tgl_id($r['end_date'], true)) : '' ?></div>
                                <div class="text-muted" style="font-size:.72rem"><?= $days ?> hari</div>
                            </td>
                            <td class="small" style="max-width:260px">
                                <?= nl2br(e($r['reason'])) ?>
                                <?php if (!empty($r['approval_note'])): ?>
                                    <div class="text-muted mt-1"><em>Catatan: <?= e($r['approval_note']) ?></em></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($r['attachment_path'])): ?>
                                    <button type="button" class="btn btn-soft btn-sm rounded-pill px-2 py-1 btn-preview"
                                            data-src="<?= e(url($r['attachment_path'])) ?>"
                                            data-title="Bukti <?= e(ucfirst($r['type'])) ?> — <?= e($r['full_name']) ?>">
                                        <i class="bi bi-eye me-1"></i>Lihat
                                    </button>
                                <?php else: ?>
                                    <span class="text-muted small">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= leave_status_badge($r['status']) ?>
                                <?php if ($r['approver_name']): ?>
                                    <div class="text-muted mt-1" style="font-size:.72rem">oleh @<?= e($r['approver_name']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <?php if ($r['status'] === 'menunggu' && $canDecide): ?>
                                    <button type="button" class="btn btn-sm btn-success rounded-pill px-2 btn-decide"
                                            data-id="<?= (int) $r['id'] ?>" data-action="approve" data-name="<?= e($r['full_name']) ?>">
                                        <i class="bi bi-check-lg"></i> Setujui
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-2 btn-decide"
                                            data-id="<?= (int) $r['id'] ?>" data-action="reject" data-name="<?= e($r['full_name']) ?>">
                                        <i class="bi bi-x-lg"></i> Tolak
                                    </button>
                                <?php else: ?>
                                    <span class="text-muted small"><?= $r['status'] === 'menunggu' ? 'Menunggu SPV/Admin DC' : 'Selesai' ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="d-flex justify-content-between align-items-center p-3 border-top">
                <small class="text-muted">Halaman <?= $pg['page'] ?> dari <?= $pg['pages'] ?></small>
                <?= render_pagination($pg) ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Modal Setujui / Tolak -->
    <div class="modal fade" id="decideModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" action="<?= e(url('modules/leaves/action.php')) ?>" class="modal-content border-0 rounded-4" data-once>
                <?= csrf_field() ?>
                <input type="hidden" name="id" id="decId">
                <input type="hidden" name="action" id="decAction">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold" id="decTitle">Konfirmasi</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="small text-muted mb-3" id="decDesc"></p>
                    <label class="form-label" for="decNote" id="decNoteLabel">Catatan</label>
                    <textarea class="form-control" name="approval_note" id="decNote" rows="3" maxlength="255" placeholder="Tambahkan catatan..."></textarea>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn rounded-pill px-4" id="decSubmit">Simpan</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}
?>

<!-- Modal Lightbox Preview Bukti -->
<div class="modal fade" id="previewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 rounded-4">
            <div class="modal-header border-0 pb-2">
                <h6 class="modal-title fw-bold" id="prevTitle">Bukti Lampiran</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center pt-0" id="prevBody"></div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Lightbox preview bukti
    var prevModalEl = document.getElementById('previewModal');
    if (prevModalEl) {
        var prevModal = bootstrap.Modal.getOrCreateInstance(prevModalEl);
        document.querySelectorAll('.btn-preview').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var src = btn.dataset.src;
                document.getElementById('prevTitle').textContent = btn.dataset.title || 'Bukti Lampiran';
                var body = document.getElementById('prevBody');
                if (src.toLowerCase().endsWith('.pdf')) {
                    body.innerHTML = '<iframe src="' + src + '" style="width:100%;height:70vh;border:0;border-radius:12px"></iframe>'
                        + '<div class="mt-2"><a href="' + src + '" target="_blank" class="btn btn-soft btn-sm rounded-pill">Buka PDF di tab baru</a></div>';
                } else {
                    body.innerHTML = '<img src="' + src + '" class="img-fluid rounded-3" style="max-height:72vh" alt="Bukti">';
                }
                prevModal.show();
            });
        });
    }

    // Modal Setujui / Tolak
    var decEl = document.getElementById('decideModal');
    if (decEl) {
        var decModal = bootstrap.Modal.getOrCreateInstance(decEl);
        document.querySelectorAll('.btn-decide').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var isReject = btn.dataset.action === 'reject';
                document.getElementById('decId').value = btn.dataset.id;
                document.getElementById('decAction').value = btn.dataset.action;
                document.getElementById('decTitle').textContent = isReject ? 'Tolak Pengajuan' : 'Setujui Pengajuan';
                document.getElementById('decDesc').textContent = (isReject ? 'Menolak' : 'Menyetujui') + ' pengajuan milik ' + btn.dataset.name + '.';
                var note = document.getElementById('decNote');
                note.value = '';
                note.required = isReject;
                document.getElementById('decNoteLabel').className = 'form-label' + (isReject ? ' required' : '');
                document.getElementById('decNoteLabel').textContent = isReject ? 'Alasan Penolakan' : 'Catatan (opsional)';
                var sub = document.getElementById('decSubmit');
                sub.className = 'btn rounded-pill px-4 ' + (isReject ? 'btn-danger' : 'btn-success');
                sub.textContent = isReject ? 'Tolak' : 'Setujui';
                decModal.show();
            });
        });
    }
});
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
