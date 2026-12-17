# BarberQueue

A mobile-first PHP 8.2+ QR/NFC-ready barber booking and walk-in queue app. SQLite is the default local database; MySQL/MariaDB can be selected with environment configuration. Optional Web Push notifications are implemented as a separate channel and do not require customer accounts.

## Run locally

1. Install PHP 8.2+ with PDO SQLite, cURL, OpenSSL, and mbstring enabled.
2. Run `composer install`.
3. Copy `.env.example` to `.env`. For local development, SQLite is ready by default.
4. From this folder run `php -S localhost:8080 -t public public/index.php`.
5. Open http://localhost:8080. The first request creates `storage/barberqueue.sqlite` and seeds demo data.
6. Staff login: `admin@barberqueue.test` / `change-me` (development only; change it before deployment).

If PHP is installed through XAMPP but is not on your PATH, run the server with its full executable path from PowerShell, for example:

```powershell
& 'C:\xampp\php\php.exe' -S localhost:8080 -t public public/index.php
```

The XAMPP Control Panel's Apache and MySQL services are not needed for this local setup: this command uses PHP's built-in development server and SQLite.

### Share on your local network

To let another device on the same trusted Wi-Fi or LAN use the app, start the built-in server listening on all network interfaces:

```powershell
& 'C:\xampp\php\php.exe' -S 0.0.0.0:8080 -t public public/index.php
```

Find this computer's private IPv4 address with `ipconfig`, then open `http://<computer-ip>:8080` on the other device (for example, `http://192.168.1.25:8080`). If Windows Firewall prompts you, allow PHP on private networks only. Keep the computer and server running while the app is in use. All devices connect to the same app and database on this computer.

Change the development admin password before sharing access, and only share the app with trusted devices on your private network. Do not expose PHP's built-in development server directly to the internet; use a properly configured web server with HTTPS for production or access from outside your network.

For production use HTTPS, a strong stable `APP_SECRET`, a non-demo admin password, MySQL/MariaDB, backups, and a web server configuration that routes app requests to `public/index.php` while serving static files directly.

## Route map

Public: `/`, `/go/{token}`, `/book`, `/book/confirm`, `/appointment/{reference}`, `/walk-in`, `/queue/{reference}`, `/services`.
Staff: `/login`, `/logout`, `/admin`, `/admin/notifications`.

QR access points use opaque `/go/{token}` URLs. NFC is intentionally hardware-free: an ordinary NFC URL tag can store the same URL. Deactivating an access point immediately rejects its token.

## Web Push setup

Web Push is optional. Booking and queue registration work if the browser is unsupported, permission is denied, the feature is disabled, or VAPID is not configured. Customers are invited after booking or joining the walk-in queue; no account is needed. Appointment-management tokens are generated with 256 bits of randomness and only their SHA-256 hashes are stored.

1. Configure the site for HTTPS in production. `http://localhost` is treated as a secure context by modern browsers for local development.
2. Generate a VAPID key pair with `php bin/generate-vapid.php` (or `composer push:generate-vapid`). Copy the printed values to protected environment configuration; do not commit the private key. Set `VAPID_SUBJECT` to a valid `mailto:` address or HTTPS contact URL.
3. Keep `APP_SECRET` (or `PUSH_ENCRYPTION_KEY`) stable and secret. Subscription endpoints and encryption keys are encrypted at rest with AES-256-GCM. For local development only, if neither environment key is set, a key is generated under `storage/push-encryption.key`. Back up that key with the database; losing or changing it makes saved subscriptions unreadable.
4. Sign into `/admin/notifications`, enable Web Push, configure events and reminder intervals, and use **Send test notification** after a customer device has opted in.
5. Schedule the CLI worker every minute. For Windows Task Scheduler, run `C:\xampp\php\php.exe` with argument `F:\MyBarber\bin\push-worker.php` and set **Start in** to the project directory. For Linux, add a cron entry such as `* * * * * cd /path/to/MyBarber && php bin/push-worker.php`.

The worker claims jobs atomically, applies idempotency keys, retries temporary failures with exponential backoff, and deactivates expired subscriptions. The service worker displays generic lock-screen-safe messages and opens the booking/queue status page. Push service acceptance is not proof that a customer viewed a notification. iPhone/iPad users need iOS 16.4+ and must open the site as a Home Screen web app before opting in. Browser permission itself must be changed in browser/device settings; BarberQueue can unsubscribe and revoke its server-side subscription.

The repository did not previously contain an SMS provider or notification queue. Web Push now has its own database queue and worker; SMS fallback is intentionally shown as unavailable in the admin settings until an SMS provider is added. There is no attempt to send duplicate SMS messages or to fake SMS delivery.

## Database configuration

Set `DB_DRIVER=sqlite` and `DB_PATH=storage/barberqueue.sqlite` for local development. For MySQL/MariaDB set `DB_DRIVER=mysql`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD`; `database/schema.mysql.sql` creates the application and notification tables. The schema and runtime migration paths are implemented for both drivers, but this workspace has been exercised against SQLite only.

## QA

- Run `composer test` for notification token/access, encryption, multiple-device subscription, revocation, scheduling/idempotency, and retry-policy checks.
- Web Push delivery requires a real HTTPS/localhost browser subscription, configured VAPID keys, and a running worker; the automated tests do not contact browser push services.
- Existing booking/queue QA checklist: book an available slot; try the same barber/time twice; join the queue; refresh status pages; exercise staff status changes; verify closed days and past dates; test `/go/demo-entrance`.

## QA checklist

- Book an available slot and verify the opaque appointment reference.
- Try the same barber/time twice; the server rejects the conflict.
- Join the walk-in queue twice and verify unique daily queue numbers.
- Refresh appointment and queue status pages.
- Log in to the staff dashboard and move a queue entry through call, start, complete, or cancel.
- Verify closed days and past dates reject booking.
- Test `/go/demo-entrance` and deactivate it from the dashboard.
