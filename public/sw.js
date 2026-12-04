self.addEventListener('push', function (event) {
    if (!event.data) return;
    let payload = {};
    try {
        payload = event.data.json();
    } catch (e) {
        payload = { title: 'Exereto', body: event.data.text() };
    }

    const title = payload.title || 'Exereto';
    const options = {
        body: payload.body || '',
        icon: payload.icon || '/favicon.svg',
        badge: '/favicon.svg',
        data: { url: payload.url || '/favorites' }
    };

    event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    const targetUrl = (event.notification.data && event.notification.data.url) || '/favorites';
    event.waitUntil(
        clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clientList) {
            for (const client of clientList) {
                if (client.url === targetUrl && 'focus' in client) {
                    return client.focus();
                }
            }
            if (clients.openWindow) {
                return clients.openWindow(targetUrl);
            }
        })
    );
});
