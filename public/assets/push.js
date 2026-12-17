(() => {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const invitation = document.querySelector('[data-push-invitation]');
    const settings = document.querySelector('[data-push-settings]');

    function isIosHomeScreenApp() {
        const ios = /iphone|ipad|ipod/i.test(navigator.userAgent);
        const standalone = navigator.standalone === true || window.matchMedia('(display-mode: standalone)').matches;
        return !ios || standalone;
    }

    function urlBase64ToUint8Array(value) {
        const normalized = value.replace(/-/g, '+').replace(/_/g, '/');
        const padded = normalized + '='.repeat((4 - normalized.length % 4) % 4);
        const raw = atob(padded);
        return Uint8Array.from(raw, (character) => character.charCodeAt(0));
    }

    async function getConfig() {
        const response = await fetch('/api/push/config', { credentials: 'same-origin', cache: 'no-store' });
        if (!response.ok) throw new Error('Notification settings could not be loaded.');
        return response.json();
    }

    async function ensureSubscription(token) {
        if (!window.isSecureContext) {
            throw new Error('Notifications require a secure HTTPS connection. This phone link uses local HTTP, which browsers block for push notifications.');
        }
        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            throw new Error('This browser does not support web notifications. You can still use your booking as usual.');
        }
        if (!isIosHomeScreenApp()) {
            const help = invitation?.querySelector('.push-ios-help') ?? settings?.querySelector('.push-ios-help');
            if (help) help.hidden = false;
            throw new Error('On iPhone or iPad, add BarberQueue to your Home Screen and open it there first.');
        }

        const config = await getConfig();
        if (!config.enabled || !config.publicKey) {
            throw new Error('Browser notifications are not configured yet. Your booking or queue place is still saved.');
        }
        if (Notification.permission === 'denied') {
            throw new Error('Notifications are blocked in browser settings. Enable them there, then return to this page.');
        }
        const permission = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();
        if (permission !== 'granted') {
            throw new Error('Notifications were not enabled. You can continue using your booking without them.');
        }

        const registration = await navigator.serviceWorker.register('/service-worker.js');
        let subscription = await registration.pushManager.getSubscription();
        if (!subscription) {
            subscription = await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: urlBase64ToUint8Array(config.publicKey),
            });
        }
        const response = await fetch('/api/push/subscribe', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            body: JSON.stringify({
                token,
                subscription: subscription.toJSON(),
                deviceLabel: /iphone|ipad|ipod/i.test(navigator.userAgent) ? 'Apple device' : 'Browser device',
            }),
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.error ?? 'The notification subscription could not be saved.');
        localStorage.setItem(`barberqueue.pushEndpoint.${token.slice(0, 16)}`, subscription.endpoint);
        return result.message;
    }

    async function revokeSubscription(token) {
        let endpoint = '';
        if ('serviceWorker' in navigator) {
            const registration = await navigator.serviceWorker.getRegistration('/');
            const subscription = registration ? await registration.pushManager.getSubscription() : null;
            if (subscription) {
                endpoint = subscription.endpoint;
                await subscription.unsubscribe();
            }
        }
        if (!endpoint) {
            endpoint = localStorage.getItem(`barberqueue.pushEndpoint.${token.slice(0, 16)}`) ?? '';
        }
        const response = await fetch('/api/push/revoke', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            body: JSON.stringify({ token, endpoint }),
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.error ?? 'The notification subscription could not be revoked.');
        localStorage.removeItem(`barberqueue.pushEndpoint.${token.slice(0, 16)}`);
        return result.message;
    }

    function attachControls(container) {
        if (!container) return;
        const token = container.dataset.manageToken;
        const status = container.querySelector('.push-support-message');
        const permissionState = container.querySelector('[data-permission-state]');
        const enable = container.querySelector('[data-enable-push]');
        const revoke = container.querySelector('[data-revoke-push]');
        const dismiss = container.querySelector('[data-dismiss-push]');

        if (permissionState) {
            permissionState.textContent = 'Notification' in window ? Notification.permission : 'not supported by this browser';
        }
        if (!isIosHomeScreenApp()) {
            const help = container.querySelector('.push-ios-help');
            if (help) help.hidden = false;
        }

        enable?.addEventListener('click', async () => {
            enable.disabled = true;
            if (status) status.textContent = 'Setting up notifications…';
            try {
                const message = await ensureSubscription(token);
                if (status) status.textContent = message;
                if (permissionState) permissionState.textContent = Notification.permission;
            } catch (error) {
                if (status) status.textContent = error.message;
            } finally {
                enable.disabled = false;
            }
        });

        revoke?.addEventListener('click', async () => {
            revoke.disabled = true;
            if (status) status.textContent = 'Disabling notifications on this device…';
            try {
                const message = await revokeSubscription(token);
                if (status) status.textContent = message;
                if (permissionState) permissionState.textContent = Notification.permission;
            } catch (error) {
                if (status) status.textContent = error.message;
            } finally {
                revoke.disabled = false;
            }
        });

        dismiss?.addEventListener('click', () => container.remove());
    }

    attachControls(invitation);
    attachControls(settings);
})();
