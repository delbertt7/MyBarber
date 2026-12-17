(() => {
    const status = document.querySelector('[data-admin-sw-status]');
    if (!status) return;
    if (!('serviceWorker' in navigator)) {
        status.textContent = 'Not supported';
        return;
    }
    navigator.serviceWorker.getRegistration('/')
        .then((registration) => {
            status.textContent = registration ? 'Registered in this browser' : 'Not registered in this browser';
        })
        .catch(() => {
            status.textContent = 'Status unavailable';
        });
})();
