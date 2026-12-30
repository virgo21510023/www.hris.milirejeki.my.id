<?php
/**
 * Modul Pengumuman Internal (Khusus Admin DC).
 * Pengumuman aktif tampil otomatis di Dashboard Admin DC, SPV, dan Karyawan.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/WebPush.php';
require_role('admin_dc');

$pdo = db();
$u   = current_user();

if (is_post()) {
    verify_csrf();
    $action = (string) input('action');

    if ($action === 'create') {
        $title   = (string) input('title');
        $content = (string) input('content');
        if ($title === '' || $content === '') {
            flash('danger', 'Judul dan isi pengumuman wajib diisi.');
        } else {
            $pdo->prepare('INSERT INTO announcements (title, content, created_by, is_active) VALUES (?, ?, ?, 1)')
                ->execute([mb_substr($title, 0, 150), $content, $u['id']]);
            $sent = PushHelper::broadcastAnnouncement('Pengumuman: ' . mb_substr($title, 0, 80), $content, url('modules/dashboard/index.php'));
            $msg = 'Pengumuman berhasil dipublikasikan.';
            if ($sent > 0) {
                $msg .= " Notifikasi terkirim ke {$sent} perangkat.";
            }
            flash('success', $msg);
        }
        redirect('modules/announcements/index.php');
    }

    if ($action === 'toggle') {
        $id = (int) input('id', 0);
        $pdo->prepare('UPDATE announcements SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?')->execute([$id]);
        flash('success', 'Status pengumuman diperbarui.');
        redirect('modules/announcements/index.php');
    }

    if ($action === 'delete') {
        $id = (int) input('id', 0);
        $pdo->prepare('DELETE FROM announcements WHERE id = ?')->execute([$id]);
        flash('success', 'Pengumuman dihapus.');
        redirect('modules/announcements/index.php');
    }
}

$rows = $pdo->query(
    'SELECT a.*, u.username AS author FROM announcements a LEFT JOIN users u ON u.id = a.created_by ORDER BY a.created_at DESC'
)->fetchAll();

$pageTitle  = 'Pengumuman';
$activeMenu = 'announcements';
require __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h2 class="h5 fw-bold mb-0">Pengumuman Internal</h2>
        <p class="text-muted small mb-0">Tampil otomatis di Dashboard seluruh karyawan</p>
    </div>
    <button type="button" class="btn btn-primary btn-sm rounded-pill px-3" data-bs-toggle="modal" data-bs-target="#annModal">
        <i class="bi bi-megaphone me-1"></i>Buat Pengumuman
    </button>
</div>

<div class="card-soft">
    <?php if (!$rows): ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="bi bi-megaphone"></i></div>
            <p class="mt-3 mb-0">Belum ada pengumuman.</p>
        </div>
    <?php else: ?>
        <ul class="list-soft">
            <?php foreach ($rows as $r): ?>
                <li class="align-items-start">
                    <div class="flex-grow-1">
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <span class="fw-bold"><?= e($r['title']) ?></span>
                            <?= (int) $r['is_active'] === 1 ? '<span class="badge-soft badge-soft-success">Aktif</span>' : '<span class="badge-soft badge-soft-secondary">Nonaktif</span>' ?>
                        </div>
                        <p class="small text-muted mb-1"><?= nl2br(e($r['content'])) ?></p>
                        <div class="text-muted" style="font-size:.72rem"><?= e(tgl_id($r['created_at'])) ?> &middot; oleh @<?= e($r['author'] ?: 'admin') ?></div>
                    </div>
                    <div class="d-flex gap-1">
                        <form method="post">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                            <button type="submit" class="btn btn-light btn-action" title="Aktif/Nonaktifkan"><i class="bi bi-eye<?= (int) $r['is_active'] ? '-slash' : '' ?>"></i></button>
                        </form>
                        <form method="post">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                            <button type="submit" class="btn btn-light btn-action text-danger" data-confirm-title="Hapus pengumuman?" data-confirm="Pengumuman ini akan dihapus permanen."><i class="bi bi-trash"></i></button>
                        </form>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>

<div class="modal fade" id="annModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content border-0 rounded-4 needs-validation" novalidate data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold">Buat Pengumuman</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label required">Judul</label>
                    <input type="text" name="title" class="form-control" required maxlength="150" placeholder="Mis. Libur Nasional / Stock Opname">
                </div>
                <div>
                    <label class="form-label required">Isi Pengumuman</label>
                    <textarea name="content" class="form-control" rows="4" required placeholder="Tulis informasi untuk karyawan..."></textarea>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary rounded-pill px-4">Publikasikan</button>
            </div>
        </form>
    </div>
</div>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
