self.addEventListener('install', (event) => {
    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', (event) => {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('push', (event) => {
    let payload = {};
    try {
        payload = event.data ? event.data.json() : {};
    } catch {
        payload = { message: event.data?.text() ?? 'You have a BarberQueue update.' };
    }

    const title = typeof payload.title === 'string' ? payload.title.slice(0, 80) : 'BarberQueue update';
    const options = {
        body: typeof payload.message === 'string' ? payload.message.slice(0, 180) : 'There is an update to your booking.',
        icon: '/assets/logo.png',
        badge: '/assets/logo.png',
        tag: typeof payload.tag === 'string' ? payload.tag.slice(0, 64) : 'barberqueue-update',
        data: { url: typeof payload.url === 'string' && payload.url.startsWith('/') ? payload.url : '/' },
        renotify: false,
    };
    event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = new URL(event.notification.data?.url ?? '/', self.location.origin).href;
    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (const client of windows) {
            if (client.url === target && 'focus' in client) return client.focus();
        }
        if (self.clients.openWindow) return self.clients.openWindow(target);
    })());
});
