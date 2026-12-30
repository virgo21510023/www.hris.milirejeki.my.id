<?php
if (!defined('HRIS_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
$activeMenu = $activeMenu ?? '';
?>
    </main>
    <footer class="app-footer">
        &copy; <?= date('Y') ?> <?= e(APP_COMPANY) ?> &middot; HRIS Internal
    </footer>
</div>

<?php if (user_role() === 'karyawan'): ?>
<!-- Bottom navigation (gaya iOS) khusus karyawan -->
<nav class="bottom-nav d-lg-none">
    <a href="<?= e(url('modules/dashboard/index.php')) ?>" class="<?= $activeMenu === 'dashboard' ? 'active' : '' ?>"><i class="bi bi-house-door"></i><span>Beranda</span></a>
    <a href="<?= e(url('modules/schedules/index.php')) ?>" class="<?= $activeMenu === 'schedules' ? 'active' : '' ?>"><i class="bi bi-calendar-week"></i><span>Jadwal</span></a>
    <a href="<?= e(url('modules/attendances/index.php')) ?>" class="<?= $activeMenu === 'attendance' ? 'active' : '' ?>"><i class="bi bi-fingerprint"></i><span>Absen</span></a>
    <a href="<?= e(url('modules/leaves/index.php')) ?>" class="<?= $activeMenu === 'leaves' ? 'active' : '' ?>"><i class="bi bi-envelope-paper"></i><span>Izin</span></a>
</nav>
<?php endif; ?>

<!-- Modal konfirmasi generik (dipakai tombol [data-confirm]) -->
<div class="modal fade" id="confirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content border-0 rounded-4">
            <div class="modal-body text-center p-4">
                <div class="confirm-icon mb-3"><i class="bi bi-question-lg"></i></div>
                <h6 class="fw-semibold mb-1" id="confirmTitle">Konfirmasi</h6>
                <p class="text-muted small mb-0" id="confirmText">Lanjutkan tindakan ini?</p>
            </div>
            <div class="modal-footer border-0 p-2 d-flex gap-2">
                <button type="button" class="btn btn-light flex-fill rounded-pill" data-bs-dismiss="modal">Batal</button>
                <button type="button" class="btn btn-danger flex-fill rounded-pill" id="confirmOk">Ya, lanjutkan</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="pwaOnboardModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content rounded-4 border-0 shadow">
            <div class="modal-header border-0 pb-0">
                <span class="badge-soft badge-soft-primary"><i class="bi bi-stars me-1"></i>Info Aplikasi</span>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body text-center px-4 pt-2 pb-3">
                <div class="mx-auto mb-3 d-inline-flex align-items-center justify-content-center rounded-4 bg-blue" style="width:52px;height:52px;font-size:1.5rem">
                    <i class="bi bi-bell-fill"></i>
                </div>
                <h6 class="fw-bold mb-1">Aktifkan Notifikasi &amp; Aplikasi</h6>
                <p class="text-muted small mb-3">Dapatkan info pengumuman terbaru langsung di perangkat Anda, dan pasang HRIS ke layar utama agar lebih cepat diakses.</p>
                <div id="onboardIosHint" class="d-none small text-muted bg-light rounded-3 p-2 mb-3 text-start">
                    <i class="bi bi-phone me-1"></i><strong>Pengguna iPhone/iPad:</strong> ketuk ikon <strong>Bagikan (Share)</strong> lalu pilih <strong>Tambahkan ke Layar Utama</strong> agar notifikasi dapat aktif.
                </div>
                <div class="d-grid gap-2">
                    <button type="button" class="btn btn-primary rounded-pill" id="btnOnboardEnablePush">
                        <i class="bi bi-bell me-1"></i>Aktifkan Notifikasi
                    </button>
                    <button type="button" class="btn btn-soft rounded-pill d-none" id="btnOnboardInstallPwa">
                        <i class="bi bi-phone-flip me-1"></i>Install ke Layar Utama
                    </button>
                    <div class="d-flex gap-2 mt-1">
                        <button type="button" class="btn btn-light btn-sm flex-fill rounded-pill" id="btnOnboardLater">Ingatkan Nanti</button>
                        <button type="button" class="btn btn-light btn-sm flex-fill rounded-pill text-muted" id="btnOnboardNever">Jangan Tampilkan</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="toast-container position-fixed top-0 end-0 p-3">
    <div id="appToast" class="toast align-items-center border-0 rounded-4 shadow-sm" role="status">
        <div class="d-flex">
            <div class="toast-body" id="appToastBody"></div>
            <button type="button" class="btn-close me-2 m-auto" data-bs-dismiss="toast"></button>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= e(asset('js/app.js')) ?>"></script>
</body>
</html>
