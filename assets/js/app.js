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

    // 9. Sortir tabel otomatis saat klik header <th> (global)
    var BULAN_MAP = {
        jan: 0, januari: 0, feb: 1, februari: 1, mar: 2, maret: 2, apr: 3, april: 3,
        mei: 4, may: 4, jun: 5, juni: 5, jul: 6, juli: 6, agu: 7, agt: 7, agustus: 7, aug: 7,
        sep: 8, sept: 8, september: 8, okt: 9, oct: 9, oktober: 9,
        nov: 10, november: 10, des: 11, dec: 11, desember: 11
    };

    function parseSortValue(raw) {
        var s = (raw || '').replace(/\s+/g, ' ').trim();
        if (s === '' || s === '-' || s === '—' || s.toLowerCase() === 'belum pernah') {
            return { type: 'empty', val: '' };
        }
        // Tanggal ISO: 2026-12-30
        var iso = s.match(/^(\d{4})-(\d{2})-(\d{2})/);
        if (iso) {
            return { type: 'num', val: Date.UTC(+iso[1], +iso[2] - 1, +iso[3]) };
        }
        // Tanggal Indonesia: "15 Nov 2026" atau "3 Des 2026"
        var idDate = s.match(/(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})/);
        if (idDate && Object.prototype.hasOwnProperty.call(BULAN_MAP, idDate[2].toLowerCase())) {
            return { type: 'num', val: Date.UTC(+idDate[3], BULAN_MAP[idDate[2].toLowerCase()], +idDate[1]) };
        }
        // Masa kerja: "2 th 3 bln" / "8 bln" / "12 hr"
        if (/^\d+\s*(th|bln|hr)\b/i.test(s)) {
            var y = (s.match(/(\d+)\s*th/i) || [0, 0])[1];
            var m = (s.match(/(\d+)\s*bln/i) || [0, 0])[1];
            var d = (s.match(/(\d+)\s*hr/i) || [0, 0])[1];
            return { type: 'num', val: (+y * 365) + (+m * 30) + (+d) };
        }
        // Rupiah / angka murni: "Rp 1.549.252" / "12 hari" / "30"
        if (/^(Rp\s*)?\-?\d[\d.,]*(\s*(hari|hr|menit|mnt))?$/i.test(s)) {
            var numStr = s.replace(/^Rp\s*/i, '').replace(/\s*(hari|hr|menit|mnt)$/i, '');
            if (/^\-?\d{1,3}(\.\d{3})+(,\d+)?$/.test(numStr)) {
                numStr = numStr.replace(/\./g, '').replace(',', '.');
            } else {
                numStr = numStr.replace(/,/g, '');
            }
            var n = parseFloat(numStr);
            if (!isNaN(n)) return { type: 'num', val: n };
        }
        return { type: 'str', val: s.toLowerCase() };
    }

    window.initSortableTables = function (root) {
        (root || document).querySelectorAll('table.table-modern, table.table-hover').forEach(function (table) {
            if (table.dataset.sortInit === '1') return;
            if (table.classList.contains('schedule-matrix') || table.hasAttribute('data-no-sort')) return;
            var thead = table.querySelector('thead');
            var tbody = table.querySelector('tbody');
            if (!thead || !tbody) return;

            table.dataset.sortInit = '1';
            var ths = Array.from(thead.querySelectorAll('tr:last-child th'));

            ths.forEach(function (th, colIdx) {
                var label = th.textContent.replace(/\s+/g, ' ').trim().toLowerCase();
                if (th.hasAttribute('data-no-sort') || label === '' || label === 'aksi' || label === 'bukti') return;

                th.classList.add('sortable-th');
                th.setAttribute('aria-sort', 'none');
                th.title = 'Klik untuk mengurutkan';
                if (!th.querySelector('.sort-icon')) {
                    var icon = document.createElement('i');
                    icon.className = 'bi bi-arrow-down-up sort-icon';
                    th.appendChild(icon);
                }

                th.addEventListener('click', function (e) {
                    if (e.target.closest('a, button, input, select')) return;
                    var isAsc = !th.classList.contains('sort-asc');

                    ths.forEach(function (other) {
                        other.classList.remove('sort-asc', 'sort-desc');
                        other.setAttribute('aria-sort', 'none');
                        var oi = other.querySelector('.sort-icon');
                        if (oi) oi.className = 'bi bi-arrow-down-up sort-icon';
                    });

                    th.classList.toggle('sort-asc', isAsc);
                    th.classList.toggle('sort-desc', !isAsc);
                    th.setAttribute('aria-sort', isAsc ? 'ascending' : 'descending');
                    var ic = th.querySelector('.sort-icon');
                    if (ic) ic.className = 'bi ' + (isAsc ? 'bi-arrow-up' : 'bi-arrow-down') + ' sort-icon';

                    var rows = Array.from(tbody.querySelectorAll('tr'));
                    rows.sort(function (ra, rb) {
                        var ca = ra.children[colIdx];
                        var cb = rb.children[colIdx];
                        var va = parseSortValue(ca ? (ca.dataset.sort || ca.textContent) : '');
                        var vb = parseSortValue(cb ? (cb.dataset.sort || cb.textContent) : '');

                        if (va.type === 'empty' && vb.type === 'empty') return 0;
                        if (va.type === 'empty') return 1;
                        if (vb.type === 'empty') return -1;

                        var cmp = 0;
                        if (va.type === 'num' && vb.type === 'num') {
                            cmp = va.val - vb.val;
                        } else {
                            cmp = String(va.val).localeCompare(String(vb.val), 'id', { numeric: true, sensitivity: 'base' });
                        }
                        return isAsc ? cmp : -cmp;
                    });
                    rows.forEach(function (r) { tbody.appendChild(r); });
                });
            });
        });
    };
    window.initSortableTables(document);

    // 10. Pencarian langsung (Live Search tanpa tekan Enter) untuk semua input[name="q"]
    document.querySelectorAll('form input[name="q"]').forEach(function (input) {
        var form = input.form;
        if (!form || (form.getAttribute('method') || 'get').toLowerCase() !== 'get') return;

        var timer = null;
        var controller = null;

        function buildUrl() {
            var fd = new FormData(form);
            fd.delete('page');
            var params = new URLSearchParams();
            fd.forEach(function (v, k) {
                var val = String(v).trim();
                if (val !== '') params.append(k, val);
            });
            var base = form.getAttribute('action') || window.location.pathname;
            var qs = params.toString();
            return qs ? (base + '?' + qs) : base;
        }

        function runLiveSearch() {
            var targetUrl = buildUrl();
            if (controller) controller.abort();
            controller = window.AbortController ? new AbortController() : null;

            var card = form.closest('.card-soft');
            var tableArea = card ? (card.querySelector('.table-responsive') || card.querySelector('.empty-state')) : null;
            if (tableArea) tableArea.classList.add('live-search-loading');

            fetch(targetUrl, {
                signal: controller ? controller.signal : undefined,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (res) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                return res.text();
            }).then(function (html) {
                var doc = new DOMParser().parseFromString(html, 'text/html');

                // Update semua bagian hasil tabel yang ada di halaman tanpa menyentuh input pencarian
                var curTables = document.querySelectorAll('main .card-soft .table-responsive, main .card-soft .empty-state');
                var newTables = doc.querySelectorAll('main .card-soft .table-responsive, main .card-soft .empty-state');
                if (curTables.length > 0 && newTables.length > 0) {
                    var curParent = curTables[0].parentNode;
                    var newParent = newTables[0].parentNode;
                    // Jika input ada di dalam .card-soft yang sama (employees, branches, attendances)
                    if (curParent === card) {
                        Array.from(curParent.children).forEach(function (ch) {
                            if (ch !== form) ch.remove();
                        });
                        Array.from(newParent.children).forEach(function (ch) {
                            if (!ch.matches || !ch.matches('form.filter-bar')) {
                                curParent.appendChild(document.importNode(ch, true));
                            }
                        });
                    } else {
                        // Jika filter card terpisah dari table card (users/index.php)
                        curParent.innerHTML = newParent.innerHTML;
                    }
                }

                // Update jumlah hasil di subjudul halaman (mis. "42 karyawan ditemukan")
                var curSub = document.querySelector('main p.text-muted.small');
                var newSub = doc.querySelector('main p.text-muted.small');
                if (curSub && newSub) curSub.innerHTML = newSub.innerHTML;

                if (window.history && window.history.replaceState) {
                    window.history.replaceState(null, '', targetUrl);
                }
                window.initSortableTables(document);
            }).catch(function (err) {
                if (err && err.name === 'AbortError') return;
                if (tableArea) tableArea.classList.remove('live-search-loading');
            });
        }

        input.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(runLiveSearch, 250);
        });
        input.addEventListener('search', function () {
            clearTimeout(timer);
            runLiveSearch();
        });
    });
})();


/* ---------- Pengaturan Tema (Ikuti Sistem / Terang / Gelap) ---------- */
(function () {
    var THEME_KEY = 'hris_theme';
    var mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

    function normalizePref(val) {
        return (val === 'light' || val === 'dark' || val === 'system') ? val : 'system';
    }

    function getPref() {
        try {
            return normalizePref(localStorage.getItem(THEME_KEY) || 'system');
        } catch (e) {
            return 'system';
        }
    }

    function resolveTheme(pref) {
        if (pref === 'dark') return 'dark';
        if (pref === 'light') return 'light';
        return (mq && mq.matches) ? 'dark' : 'light';
    }

    function applyTheme(pref) {
        pref = normalizePref(pref);
        var resolved = resolveTheme(pref);
        var root = document.documentElement;
        root.setAttribute('data-bs-theme', resolved);
        root.setAttribute('data-theme-pref', pref);

        var meta = document.querySelector('meta[name="theme-color"]');
        if (meta) {
            meta.setAttribute('content', resolved === 'dark' ? '#0f141b' : '#ffffff');
        }

        document.querySelectorAll('[data-theme-set]').forEach(function (btn) {
            var active = btn.getAttribute('data-theme-set') === pref;
            btn.classList.toggle('active', active);
            btn.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-theme-set]');
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();
        var pref = normalizePref(btn.getAttribute('data-theme-set'));
        try {
            localStorage.setItem(THEME_KEY, pref);
        } catch (err) {}
        applyTheme(pref);
    });

    if (mq) {
        var onChange = function () {
            if (getPref() === 'system') applyTheme('system');
        };
        if (mq.addEventListener) mq.addEventListener('change', onChange);
        else if (mq.addListener) mq.addListener(onChange);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { applyTheme(getPref()); });
    } else {
        applyTheme(getPref());
    }
})();

/* ---------- PWA (Add to Home Screen) & Web Push Notification ---------- */
(function () {
    var baseMeta = document.querySelector('meta[name="app-base"]');
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var baseUrl  = baseMeta ? baseMeta.getAttribute('content').replace(/\/+$/, '') : '';
    var csrfTok  = csrfMeta ? csrfMeta.getAttribute('content') : '';

    function urlBase64ToUint8Array(base64String) {
        var padding = '='.repeat((4 - base64String.length % 4) % 4);
        var base64  = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        var rawData = window.atob(base64);
        var outputArray = new Uint8Array(rawData.length);
        for (var i = 0; i < rawData.length; ++i) {
            outputArray[i] = rawData.charCodeAt(i);
        }
        return outputArray;
    }

    // 1. Add to Home Screen (beforeinstallprompt)
    var deferredPrompt = null;
    var installItem = document.getElementById('pwaInstallItem');
    var installBtn  = document.getElementById('pwaInstallBtn');

    window.addEventListener('beforeinstallprompt', function (e) {
        e.preventDefault();
        deferredPrompt = e;
        if (installItem) installItem.classList.remove('d-none');
    });

    window.addEventListener('appinstalled', function () {
        deferredPrompt = null;
        if (installItem) installItem.classList.add('d-none');
    });

    if (installBtn) {
        installBtn.addEventListener('click', function (e) {
            e.preventDefault();
            if (!deferredPrompt) return;
            deferredPrompt.prompt();
            deferredPrompt.userChoice.finally(function () {
                deferredPrompt = null;
                if (installItem) installItem.classList.add('d-none');
            });
        });
    }

    // 2. Service Worker & Push Notification Toggle
    var toggle   = document.getElementById('pushNotifToggle');
    var statusEl = document.getElementById('pushNotifStatus');

    function setStatus(text, checked, disabled) {
        if (statusEl) statusEl.textContent = text;
        if (toggle) {
            toggle.checked = !!checked;
            toggle.disabled = !!disabled;
        }
    }

    if (!('serviceWorker' in navigator)) {
        setStatus('Browser tidak mendukung SW', false, true);
        return;
    }

    var swPath = (baseUrl ? baseUrl : '') + '/sw.js';
    navigator.serviceWorker.register(swPath).then(function (reg) {
        if (!toggle) return;
        if (!('PushManager' in window) || !('Notification' in window)) {
            var isIos = /iphone|ipad|ipod/i.test(navigator.userAgent);
            var isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone;
            if (isIos && !isStandalone) {
                setStatus('Tambahkan ke Layar Utama dulu (iOS)', false, true);
            } else {
                setStatus('Push tidak didukung di browser ini', false, true);
            }
            return;
        }

        if (Notification.permission === 'denied') {
            setStatus('Izin diblokir di pengaturan browser', false, true);
            return;
        }

        reg.pushManager.getSubscription().then(function (sub) {
            if (sub) {
                setStatus('Aktif di perangkat ini', true, false);
            } else {
                setStatus('Nonaktif (opsional)', false, false);
            }
        });

        toggle.addEventListener('click', function (e) {
            e.stopPropagation();
        });

        toggle.addEventListener('change', function () {
            var wantEnable = toggle.checked;
            toggle.disabled = true;

            if (wantEnable) {
                setStatus('Mengaktifkan...', true, true);
                Notification.requestPermission().then(function (perm) {
                    if (perm !== 'granted') {
                        setStatus(perm === 'denied' ? 'Izin diblokir browser' : 'Izin tidak diberikan', false, perm === 'denied');
                        return;
                    }
                    return fetch(baseUrl + '/modules/notifications/push_api.php?action=vapid_key')
                        .then(function (r) { return r.json(); })
                        .then(function (res) {
                            if (!res.ok || !res.publicKey) throw new Error('VAPID key gagal');
                            return reg.pushManager.subscribe({
                                userVisibleOnly: true,
                                applicationServerKey: urlBase64ToUint8Array(res.publicKey)
                            });
                        })
                        .then(function (sub) {
                            return fetch(baseUrl + '/modules/notifications/push_api.php', {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'X-CSRF-Token': csrfTok
                                },
                                body: JSON.stringify({
                                    action: 'subscribe',
                                    subscription: sub.toJSON()
                                })
                            });
                        })
                        .then(function (r) { return r.json(); })
                        .then(function (res) {
                            if (!res.ok) throw new Error('Gagal simpan');
                            setStatus('Aktif di perangkat ini', true, false);
                            // Kirim notifikasi tes singkat
                            fetch(baseUrl + '/modules/notifications/push_api.php', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfTok },
                                body: JSON.stringify({ action: 'test' })
                            }).catch(function () {});
                        });
                }).catch(function () {
                    setStatus('Gagal mengaktifkan notifikasi', false, false);
                });
            } else {
                setStatus('Menonaktifkan...', false, true);
                reg.pushManager.getSubscription().then(function (sub) {
                    if (!sub) {
                        setStatus('Nonaktif (opsional)', false, false);
                        return;
                    }
                    var endpoint = sub.endpoint;
                    return sub.unsubscribe().then(function () {
                        return fetch(baseUrl + '/modules/notifications/push_api.php', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-Token': csrfTok
                            },
                            body: JSON.stringify({
                                action: 'unsubscribe',
                                endpoint: endpoint
                            })
                        });
                    }).then(function () {
                        setStatus('Nonaktif (opsional)', false, false);
                    });
                }).catch(function () {
                    setStatus('Gagal menonaktifkan', true, false);
                });
            }
        });
    }).catch(function () {
        setStatus('Gagal memuat Service Worker', false, true);
    });
})();

/* ---------- Soft-Prompt Onboarding PWA & Notifikasi ---------- */
(function () {
    var KEY = 'hris_onboard_prompt';
    var modalEl = document.getElementById('pwaOnboardModal');
    if (!modalEl || typeof bootstrap === 'undefined') return;

    function shouldShow() {
        try {
            var raw = localStorage.getItem(KEY);
            if (!raw) return true;
            var data = JSON.parse(raw);
            if (data.never) return false;
            if (data.until && Date.now() < data.until) return false;
            return true;
        } catch (e) {
            return true;
        }
    }

    function saveState(obj) {
        try { localStorage.setItem(KEY, JSON.stringify(obj)); } catch (e) {}
    }

    var btnEnable  = document.getElementById('btnOnboardEnablePush');
    var btnInstall = document.getElementById('btnOnboardInstallPwa');
    var btnLater   = document.getElementById('btnOnboardLater');
    var btnNever   = document.getElementById('btnOnboardNever');
    var iosHint    = document.getElementById('onboardIosHint');
    var modal      = null;

    var deferredPrompt = null;
    window.addEventListener('beforeinstallprompt', function (e) {
        deferredPrompt = e;
        if (btnInstall) btnInstall.classList.remove('d-none');
    });
    window.addEventListener('appinstalled', function () {
        deferredPrompt = null;
        if (btnInstall) btnInstall.classList.add('d-none');
    });

    if (btnInstall) {
        btnInstall.addEventListener('click', function () {
            if (!deferredPrompt) return;
            deferredPrompt.prompt();
            deferredPrompt.userChoice.finally(function () {
                deferredPrompt = null;
                btnInstall.classList.add('d-none');
            });
        });
    }

    if (btnEnable) {
        btnEnable.addEventListener('click', function () {
            var toggle = document.getElementById('pushNotifToggle');
            if (toggle && !toggle.disabled && !toggle.checked) {
                toggle.checked = true;
                toggle.dispatchEvent(new Event('change'));
            }
            saveState({ never: true });
            if (modal) modal.hide();
        });
    }

    if (btnLater) {
        btnLater.addEventListener('click', function () {
            saveState({ until: Date.now() + 3 * 24 * 60 * 60 * 1000 }); // 3 hari
            if (modal) modal.hide();
        });
    }

    if (btnNever) {
        btnNever.addEventListener('click', function () {
            saveState({ never: true });
            if (modal) modal.hide();
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (!shouldShow()) return;
        var isIos = /iphone|ipad|ipod/i.test(navigator.userAgent);
        var isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone;
        if (isIos && !isStandalone && iosHint) {
            iosHint.classList.remove('d-none');
        }
        // Jangan tampilkan jika notifikasi sudah aktif atau diblokir permanen
        if ('Notification' in window && (Notification.permission === 'granted' || Notification.permission === 'denied')) {
            if (!deferredPrompt) return;
            if (btnEnable) btnEnable.classList.add('d-none');
        }
        setTimeout(function () {
            modal = new bootstrap.Modal(modalEl);
            modal.show();
        }, 1200);
    });
})();
