<?php
/**
 * Form Pengajuan Izin, Sakit & Cuti (Mobile-Friendly)
 * Dilengkapi kompresi gambar sisi browser (Canvas JS: maks 1200px, ~150-200 KB) & validasi PDF maks 500 KB.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_login();

$pdo = db();
$u   = current_user();

if (!$u['employee_id']) {
    flash('warning', 'Akun Anda belum terhubung ke data karyawan sehingga tidak dapat mengajukan izin.');
    redirect('modules/leaves/index.php');
}

$data = [
    'type'       => (string) input('type', 'izin'),
    'start_date' => (string) input('start_date', date('Y-m-d')),
    'end_date'   => (string) input('end_date', date('Y-m-d')),
    'reason'     => (string) input('reason'),
];
$errors = [];

if (is_post()) {
    verify_csrf();
    $data['type']       = (string) input('type');
    $data['start_date'] = (string) input('start_date');
    $data['end_date']   = (string) input('end_date');
    $data['reason']     = (string) input('reason');

    if (!in_array($data['type'], ['izin', 'sakit', 'cuti'], true)) {
        $errors['type'] = 'Pilih jenis pengajuan yang valid.';
    }
    if (!valid_date($data['start_date'])) {
        $errors['start_date'] = 'Tanggal mulai tidak valid.';
    }
    if (!valid_date($data['end_date'])) {
        $errors['end_date'] = 'Tanggal selesai tidak valid.';
    } elseif (valid_date($data['start_date']) && $data['end_date'] < $data['start_date']) {
        $errors['end_date'] = 'Tanggal selesai tidak boleh sebelum tanggal mulai.';
    }
    if ($data['reason'] === '') {
        $errors['reason'] = 'Alasan / keterangan wajib diisi.';
    } elseif (mb_strlen($data['reason']) > 1000) {
        $errors['reason'] = 'Alasan maksimal 1000 karakter.';
    }

    // Validasi & simpan lampiran (opsional untuk izin/cuti, sangat disarankan untuk sakit)
    $attachmentPath = null;
    if (!empty($_FILES['attachment']['name']) && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE) {
        $file = $_FILES['attachment'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors['attachment'] = 'Gagal mengunggah file (kode error: ' . $file['error'] . ').';
        } else {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime  = (string) $finfo->file($file['tmp_name']);
            $allowedMimes = [
                'image/jpeg'      => 'jpg',
                'image/png'       => 'png',
                'image/webp'      => 'webp',
                'application/pdf' => 'pdf',
            ];
            if (!isset($allowedMimes[$mime])) {
                $errors['attachment'] = 'Format file harus JPG, PNG, WEBP, atau PDF.';
            } else {
                $ext = $allowedMimes[$mime];
                $maxBytes = $ext === 'pdf' ? 512 * 1024 : 2 * 1024 * 1024; // PDF maks 500 KB, gambar maks 2 MB (server safeguard)
                if ($file['size'] > $maxBytes) {
                    $errors['attachment'] = $ext === 'pdf'
                        ? 'Ukuran PDF maksimal 500 KB.'
                        : 'Ukuran gambar terlalu besar (maksimal 2 MB).';
                } elseif (!$errors) {
                    $dir = UPLOAD_PATH . '/izin';
                    if (!is_dir($dir)) {
                        @mkdir($dir, 0755, true);
                    }
                    $filename = uniqid('izin_', true) . '.' . $ext;
                    $dest = $dir . '/' . $filename;
                    if (!move_uploaded_file($file['tmp_name'], $dest)) {
                        $errors['attachment'] = 'Gagal menyimpan file bukti ke server.';
                    } else {
                        $attachmentPath = 'uploads/izin/' . $filename;
                    }
                }
            }
        }
    }

    if (!$errors) {
        $pdo->prepare(
            "INSERT INTO leave_requests (employee_id, type, start_date, end_date, reason, attachment_path, status)
             VALUES (?, ?, ?, ?, ?, ?, 'menunggu')"
        )->execute([$u['employee_id'], $data['type'], $data['start_date'], $data['end_date'], $data['reason'], $attachmentPath]);

        write_log('leave', "CREATE emp={$u['employee_id']} type={$data['type']} {$data['start_date']}..{$data['end_date']}");
        flash('success', 'Pengajuan ' . ucfirst($data['type']) . ' berhasil dikirim dan menunggu persetujuan.');
        redirect('modules/leaves/index.php');
    }
}

$pageTitle  = 'Ajukan Izin / Sakit / Cuti';
$activeMenu = 'leaves';
require __DIR__ . '/../../includes/header.php';
?>
<div class="mx-auto" style="max-width:640px">
    <a href="<?= e(url('modules/leaves/index.php')) ?>" class="small text-muted d-inline-flex align-items-center gap-1 mb-2">
        <i class="bi bi-arrow-left"></i> Kembali ke riwayat
    </a>

    <div class="card-soft">
        <div class="card-header"><i class="bi bi-envelope-paper me-1 text-primary"></i> Form Pengajuan</div>
        <div class="card-body">
            <?php if ($errors): ?>
                <div class="alert alert-danger alert-soft small"><i class="bi bi-exclamation-circle me-1"></i>Periksa kembali isian yang ditandai.</div>
            <?php endif; ?>

            <form method="post" enctype="multipart/form-data" class="needs-validation" id="leaveForm" novalidate>
                <?= csrf_field() ?>

                <div class="mb-3">
                    <label class="form-label required">Jenis Pengajuan</label>
                    <div class="row g-2">
                        <?php foreach ([
                            'izin'  => ['Izin',  'bi-calendar-event', 'bg-blue'],
                            'sakit' => ['Sakit', 'bi-bandaid',        'bg-red'],
                            'cuti'  => ['Cuti',  'bi-luggage',        'bg-green'],
                        ] as $val => [$label, $icon, $bg]): ?>
                            <div class="col-4">
                                <input type="radio" class="btn-check" name="type" id="type_<?= $val ?>" value="<?= $val ?>" <?= $data['type'] === $val ? 'checked' : '' ?> required>
                                <label class="leave-type-card w-100" for="type_<?= $val ?>">
                                    <span class="stat-icon <?= $bg ?>" style="width:36px;height:36px;font-size:1.1rem;border-radius:10px"><i class="bi <?= $icon ?>"></i></span>
                                    <span class="fw-semibold small"><?= $label ?></span>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if (isset($errors['type'])): ?><div class="text-danger small mt-1"><?= e($errors['type']) ?></div><?php endif; ?>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-6">
                        <label class="form-label required" for="start_date">Tanggal Mulai</label>
                        <input type="date" class="form-control<?= invalid_class($errors, 'start_date') ?>" id="start_date" name="start_date" value="<?= e($data['start_date']) ?>" required>
                        <div class="invalid-feedback"><?= e($errors['start_date'] ?? 'Wajib diisi.') ?></div>
                    </div>
                    <div class="col-6">
                        <label class="form-label required" for="end_date">Tanggal Selesai</label>
                        <input type="date" class="form-control<?= invalid_class($errors, 'end_date') ?>" id="end_date" name="end_date" value="<?= e($data['end_date']) ?>" required>
                        <div class="invalid-feedback"><?= e($errors['end_date'] ?? 'Wajib diisi.') ?></div>
                    </div>
                    <div class="col-12 mt-1">
                        <div class="badge-soft badge-soft-info" id="dayCountBadge"><i class="bi bi-clock me-1"></i>Durasi: 1 hari</div>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label required" for="reason">Alasan / Keterangan</label>
                    <textarea class="form-control<?= invalid_class($errors, 'reason') ?>" id="reason" name="reason" rows="3" required maxlength="1000" placeholder="Jelaskan alasan pengajuan Anda..."><?= e($data['reason']) ?></textarea>
                    <div class="invalid-feedback"><?= e($errors['reason'] ?? 'Alasan wajib diisi.') ?></div>
                </div>

                <div class="mb-4">
                    <label class="form-label" for="attachment">Bukti / Surat Dokter <span class="text-muted fw-normal">(opsional)</span></label>
                    <input type="file" class="form-control<?= invalid_class($errors, 'attachment') ?>" id="attachment" name="attachment" accept="image/jpeg,image/png,image/webp,application/pdf">
                    <div class="form-text">Foto otomatis dikompresi (maks. 1200px, ~150–200 KB) sebelum dikirim. PDF maks. 500 KB.</div>
                    <?php if (isset($errors['attachment'])): ?><div class="text-danger small mt-1"><?= e($errors['attachment']) ?></div><?php endif; ?>

                    <div id="compressInfo" class="d-none mt-2 p-2 rounded-3 bg-light small"></div>
                    <div id="previewWrap" class="d-none mt-2 text-center">
                        <img id="previewImg" class="img-fluid rounded-3 border" style="max-height:220px" alt="Preview bukti">
                    </div>
                </div>

                <div class="d-flex justify-content-end gap-2">
                    <a href="<?= e(url('modules/leaves/index.php')) ?>" class="btn btn-light rounded-pill px-4">Batal</a>
                    <button type="submit" class="btn btn-primary rounded-pill px-4" id="submitBtn"><i class="bi bi-send me-1"></i>Kirim Pengajuan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    var startEl = document.getElementById('start_date');
    var endEl   = document.getElementById('end_date');
    var badge   = document.getElementById('dayCountBadge');
    var fileEl  = document.getElementById('attachment');
    var infoEl  = document.getElementById('compressInfo');
    var prevW   = document.getElementById('previewWrap');
    var prevImg = document.getElementById('previewImg');
    var form    = document.getElementById('leaveForm');
    var subBtn  = document.getElementById('submitBtn');
    var isCompressing = false;

    function fmtKB(bytes) {
        return bytes >= 1048576 ? (bytes / 1048576).toFixed(2) + ' MB' : Math.round(bytes / 1024) + ' KB';
    }

    function updateDays() {
        if (!startEl.value || !endEl.value) return;
        endEl.min = startEl.value;
        if (endEl.value < startEl.value) endEl.value = startEl.value;
        var d1 = new Date(startEl.value + 'T00:00:00');
        var d2 = new Date(endEl.value + 'T00:00:00');
        var diff = Math.round((d2 - d1) / 86400000) + 1;
        badge.innerHTML = '<i class="bi bi-clock me-1"></i>Durasi: ' + (diff > 0 ? diff : 1) + ' hari';
    }
    startEl.addEventListener('change', updateDays);
    endEl.addEventListener('change', updateDays);
    updateDays();

    // Kompresi gambar sisi browser (Canvas JS: maks 1200px, target ~150-200 KB)
    function compressImage(file) {
        return new Promise(function (resolve, reject) {
            var reader = new FileReader();
            reader.onload = function (ev) {
                var img = new Image();
                img.onload = function () {
                    var maxDim = 1200;
                    var w = img.width, h = img.height;
                    if (w > maxDim || h > maxDim) {
                        if (w >= h) { h = Math.round(h * maxDim / w); w = maxDim; }
                        else { w = Math.round(w * maxDim / h); h = maxDim; }
                    }
                    var canvas = document.createElement('canvas');
                    canvas.width = w;
                    canvas.height = h;
                    var ctx = canvas.getContext('2d');
                    ctx.fillStyle = '#ffffff';
                    ctx.fillRect(0, 0, w, h);
                    ctx.drawImage(img, 0, 0, w, h);

                    var targetMax = 200 * 1024; // ~200 KB
                    var quality = 0.85;

                    function tryEncode(q) {
                        canvas.toBlob(function (blob) {
                            if (!blob) { reject(new Error('Gagal mengompresi gambar.')); return; }
                            if (blob.size <= targetMax || q <= 0.35) {
                                var baseName = file.name.replace(/\.[^.]+$/, '');
                                var compressed = new File([blob], baseName + '.jpg', { type: 'image/jpeg', lastModified: Date.now() });
                                resolve({ file: compressed, w: w, h: h, quality: q });
                            } else {
                                tryEncode(Math.max(0.35, +(q - 0.1).toFixed(2)));
                            }
                        }, 'image/jpeg', q);
                    }
                    tryEncode(quality);
                };
                img.onerror = function () { reject(new Error('File gambar tidak dapat dibaca.')); };
                img.src = ev.target.result;
            };
            reader.onerror = function () { reject(new Error('Gagal membaca file.')); };
            reader.readAsDataURL(file);
        });
    }

    fileEl.addEventListener('change', function () {
        infoEl.classList.add('d-none');
        prevW.classList.add('d-none');
        var file = fileEl.files && fileEl.files[0];
        if (!file) return;

        // Validasi PDF (maks 500 KB tanpa kompresi canvas)
        if (file.type === 'application/pdf') {
            if (file.size > 512 * 1024) {
                infoEl.className = 'mt-2 p-2 rounded-3 alert-danger alert-soft small';
                infoEl.innerHTML = '<i class="bi bi-x-circle me-1"></i>Ukuran PDF (' + fmtKB(file.size) + ') melebihi batas maksimal <strong>500 KB</strong>.';
                fileEl.value = '';
                return;
            }
            infoEl.className = 'mt-2 p-2 rounded-3 alert-success alert-soft small';
            infoEl.innerHTML = '<i class="bi bi-file-earmark-pdf me-1"></i>PDF siap diunggah (' + fmtKB(file.size) + ').';
            return;
        }

        if (!file.type.startsWith('image/')) {
            infoEl.className = 'mt-2 p-2 rounded-3 alert-danger alert-soft small';
            infoEl.innerHTML = '<i class="bi bi-x-circle me-1"></i>Format tidak didukung. Pilih gambar (JPG/PNG/WEBP) atau PDF.';
            fileEl.value = '';
            return;
        }

        isCompressing = true;
        subBtn.disabled = true;
        infoEl.className = 'mt-2 p-2 rounded-3 bg-light small text-muted';
        infoEl.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Mengompresi gambar...';

        var origSize = file.size;
        compressImage(file).then(function (res) {
            var dt = new DataTransfer();
            dt.items.add(res.file);
            fileEl.files = dt.files;

            var saved = origSize > 0 ? Math.max(0, Math.round((1 - res.file.size / origSize) * 100)) : 0;
            infoEl.className = 'mt-2 p-2 rounded-3 alert-success alert-soft small';
            infoEl.innerHTML = '<i class="bi bi-check-circle me-1"></i>Terkompresi: <strong>' + fmtKB(origSize) + '</strong> &rarr; <strong>' + fmtKB(res.file.size) + '</strong> (hemat ' + saved + '%, ' + res.w + '&times;' + res.h + 'px)';
            prevImg.src = URL.createObjectURL(res.file);
            prevW.classList.remove('d-none');
        }).catch(function (err) {
            infoEl.className = 'mt-2 p-2 rounded-3 alert-danger alert-soft small';
            infoEl.innerHTML = '<i class="bi bi-x-circle me-1"></i>' + err.message;
            fileEl.value = '';
        }).finally(function () {
            isCompressing = false;
            subBtn.disabled = false;
        });
    });

    form.addEventListener('submit', function (e) {
        if (isCompressing) { e.preventDefault(); return; }
        if (form.checkValidity()) {
            subBtn.disabled = true;
            subBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Mengirim...';
        }
    });
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
