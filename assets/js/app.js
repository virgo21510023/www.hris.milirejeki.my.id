/* HRIS Mili Rejeki - Vanilla JS helpers (tanpa build step) */
(function () {
    'use strict';

    // 1. Validasi form Bootstrap (class .needs-validation)
    document.querySelectorAll('form.needs-validation').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            if (!form.checkValidity()) {
                e.preventDefault();
                e.stopPropagation();
                var first = form.querySelector(':invalid');
                if (first) first.focus();
            }
            form.classList.add('was-validated');
        });
    });

    // 2. Toast sederhana
    window.appToast = function (message) {
        var el = document.getElementById('appToast');
        if (!el || !window.bootstrap) { alert(message); return; }
        document.getElementById('appToastBody').textContent = message;
        bootstrap.Toast.getOrCreateInstance(el, { delay: 2500 }).show();
    };

    // 3. Menu "Segera hadir"
    document.querySelectorAll('.disabled-soon, .bottom-nav .soon, .menu-tile.soon').forEach(function (a) {
        a.addEventListener('click', function (e) {
            e.preventDefault();
            var label = a.dataset.soon || (a.querySelector('span') ? a.querySelector('span').textContent : 'Fitur ini');
            window.appToast(label + ' akan tersedia pada fase berikutnya.');
        });
    });

    // 4. Konfirmasi via modal: <button data-confirm="Teks" data-confirm-title="Judul"> di dalam <form>
    var modalEl = document.getElementById('confirmModal');
    var pendingForm = null;
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-confirm]');
        if (!btn || !modalEl) return;
        e.preventDefault();
        pendingForm = btn.closest('form');
        document.getElementById('confirmTitle').textContent = btn.dataset.confirmTitle || 'Konfirmasi';
        document.getElementById('confirmText').textContent = btn.dataset.confirm;
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    });
    var okBtn = document.getElementById('confirmOk');
    if (okBtn) {
        okBtn.addEventListener('click', function () {
            if (pendingForm) {
                okBtn.disabled = true;
                pendingForm.submit();
            }
        });
    }

    // 5. Toggle tampilkan password
    document.querySelectorAll('[data-toggle-pass]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.querySelector(btn.dataset.togglePass);
            if (!input) return;
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.innerHTML = show ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
        });
    });

    // 6. Auto-submit filter (select dengan data-autosubmit)
    document.querySelectorAll('[data-autosubmit]').forEach(function (el) {
        el.addEventListener('change', function () { el.form.submit(); });
    });

    // 7. Auto-hide alert sukses
    setTimeout(function () {
        document.querySelectorAll('.alert-success.alert-dismissible').forEach(function (a) {
            if (window.bootstrap) bootstrap.Alert.getOrCreateInstance(a).close();
        });
    }, 4500);

    // 8. Tombol submit: cegah double submit
    document.querySelectorAll('form[data-once]').forEach(function (form) {
        form.addEventListener('submit', function () {
            if (form.classList.contains('needs-validation') && !form.checkValidity()) return;
            form.querySelectorAll('button[type=submit]').forEach(function (b) {
                b.disabled = true;
                b.dataset.originalText = b.innerHTML;
                b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Memproses...';
            });
        });
    });
})();
