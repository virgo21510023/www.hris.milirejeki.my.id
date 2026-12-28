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
