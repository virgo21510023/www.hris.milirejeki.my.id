/* Service Worker HRIS CV. Mili Rejeki (PWA + Web Push) */
self.addEventListener('install', function (event) {
    self.skipWaiting();
});

self.addEventListener('activate', function (event) {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('push', function (event) {
    var data = {};
    if (event.data) {
        try {
            data = event.data.json();
        } catch (e) {
            data = { title: 'Pengumuman HRIS', body: event.data.text() };
        }
    }
    var title = data.title || 'Pengumuman HRIS';
    var options = {
        body: data.body || 'Ada pengumuman baru di HRIS.',
        icon: 'assets/img/icon-192.png',
        badge: 'assets/img/icon-192.png',
        tag: data.tag || 'hris-announcement',
        renotify: true,
        data: {
            url: data.url || './modules/announcements/index.php'
        }
    };
    event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    var targetUrl = (event.notification.data && event.notification.data.url) ? event.notification.data.url : './modules/announcements/index.php';
    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clientList) {
            for (var i = 0; i < clientList.length; i++) {
                var client = clientList[i];
                if ('focus' in client) {
                    client.navigate(targetUrl);
                    return client.focus();
                }
            }
            if (self.clients.openWindow) {
                return self.clients.openWindow(targetUrl);
            }
        })
    );
});
