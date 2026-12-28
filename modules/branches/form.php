<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc');

$id = (int) input('id', 0);
$isEdit = $id > 0;
$activeMenu = 'branches';
$pageTitle  = $isEdit ? 'Ubah Cabang' : 'Tambah Cabang';

$data = ['code' => '', 'name' => '', 'address' => '', 'is_active' => 1];
if ($isEdit) {
    $st = db()->prepare('SELECT * FROM branches WHERE id = ?');
    $st->execute([$id]);
    $found = $st->fetch();
    if (!$found) {
        flash('danger', 'Cabang tidak ditemukan.');
        redirect('modules/branches/index.php');
    }
    $data = $found;
}

$errors = [];
if (is_post()) {
    verify_csrf();
    $data['code']      = strtoupper((string) input('code'));
    $data['name']      = (string) input('name');
    $data['address']   = (string) input('address');
    $data['is_active'] = isset($_POST['is_active']) ? 1 : 0;

    if ($data['code'] === '') {
        $errors['code'] = 'Kode cabang wajib diisi.';
    } elseif (!preg_match('/^[A-Z0-9\-]{2,20}$/', $data['code'])) {
        $errors['code'] = 'Kode 2–20 karakter: huruf kapital, angka, atau tanda minus.';
    } else {
        $st = db()->prepare('SELECT COUNT(*) FROM branches WHERE code = ? AND id <> ?');
        $st->execute([$data['code'], $id]);
        if ((int) $st->fetchColumn() > 0) {
            $errors['code'] = 'Kode cabang sudah digunakan.';
        }
    }
    if ($data['name'] === '') {
        $errors['name'] = 'Nama cabang wajib diisi.';
    } elseif (mb_strlen($data['name']) > 100) {
        $errors['name'] = 'Nama maksimal 100 karakter.';
    }
    if (mb_strlen($data['address']) > 255) {
        $errors['address'] = 'Alamat maksimal 255 karakter.';
    }

    if (!$errors) {
        $params = [$data['code'], $data['name'], $data['address'] ?: null, $data['is_active']];
        if ($isEdit) {
            $params[] = $id;
            db()->prepare('UPDATE branches SET code = ?, name = ?, address = ?, is_active = ? WHERE id = ?')->execute($params);
            flash('success', 'Cabang "' . $data['name'] . '" berhasil diperbarui.');
        } else {
            db()->prepare('INSERT INTO branches (code, name, address, is_active) VALUES (?, ?, ?, ?)')->execute($params);
            flash('success', 'Cabang "' . $data['name'] . '" berhasil ditambahkan.');
        }
        redirect('modules/branches/index.php');
    }
}

require __DIR__ . '/../../includes/header.php';
?>
<div class="mx-auto" style="max-width:720px">
    <a href="<?= e(url('modules/branches/index.php')) ?>" class="small text-muted d-inline-flex align-items-center gap-1 mb-2"><i class="bi bi-arrow-left"></i> Kembali ke daftar</a>
    <div class="card-soft">
        <div class="card-header"><?= e($pageTitle) ?></div>
        <div class="card-body">
            <?php if ($errors): ?>
                <div class="alert alert-danger alert-soft small">Periksa kembali isian yang ditandai.</div>
            <?php endif; ?>
            <form method="post" class="needs-validation" novalidate data-once>
                <?= csrf_field() ?>
                <div class="row g-3">
                    <div class="col-sm-4">
                        <label class="form-label required" for="code">Kode</label>
                        <input type="text" class="form-control text-uppercase font-monospace<?= invalid_class($errors, 'code') ?>" id="code" name="code"
                               value="<?= e($data['code']) ?>" required maxlength="20" pattern="[A-Za-z0-9\-]{2,20}" placeholder="MR01">
                        <div class="invalid-feedback"><?= e($errors['code'] ?? 'Kode 2–20 karakter (huruf/angka/-).') ?></div>
                    </div>
                    <div class="col-sm-8">
                        <label class="form-label required" for="name">Nama Cabang</label>
                        <input type="text" class="form-control<?= invalid_class($errors, 'name') ?>" id="name" name="name"
                               value="<?= e($data['name']) ?>" required maxlength="100" placeholder="Mili Rejeki 1">
                        <div class="invalid-feedback"><?= e($errors['name'] ?? 'Nama cabang wajib diisi.') ?></div>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="address">Alamat</label>
                        <textarea class="form-control<?= invalid_class($errors, 'address') ?>" id="address" name="address" rows="3" maxlength="255" placeholder="Jl. ..."><?= e($data['address']) ?></textarea>
                        <div class="invalid-feedback"><?= e($errors['address'] ?? 'Alamat maksimal 255 karakter.') ?></div>
                    </div>
                    <div class="col-12">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" id="is_active" name="is_active" value="1" <?= (int) $data['is_active'] === 1 ? 'checked' : '' ?>>
                            <label class="form-check-label" for="is_active">Cabang aktif</label>
                        </div>
                    </div>
                </div>
                <div class="d-flex justify-content-end gap-2 mt-4">
                    <a href="<?= e(url('modules/branches/index.php')) ?>" class="btn btn-light rounded-pill px-4">Batal</a>
                    <button type="submit" class="btn btn-primary rounded-pill px-4"><i class="bi bi-check2 me-1"></i>Simpan</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
