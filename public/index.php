<?php

declare(strict_types=1);

use BarberQueue\Notification\NotificationService;
use BarberQueue\Notification\SubscriptionService;

$bootstrap = require dirname(__DIR__) . '/src/bootstrap.php';
$root = $bootstrap['root'];
$storage = $bootstrap['storage'];
$db = $bootstrap['db'];
date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Asia/Manila');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

// Bootstrap and static asset handling.
if (PHP_SAPI === 'cli-server') {
    $requestedPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
    if (is_file(__DIR__ . $requestedPath)) {
        return false;
    }
}

// -----------------------------------------------------------------------------
// Shared helpers
// -----------------------------------------------------------------------------

function db(): PDO
{
    global $db;
    return $db;
}

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function publicReference(): string
{
    return strtoupper(bin2hex(random_bytes(6)));
}

function csrfToken(): string
{
    $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function requireCsrf(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(419);
        renderPage('Security check', '<div class="section"><div class="notice">Security check failed. Please try again.</div></div>');
    }
}

function branch(): array
{
    return db()->query('SELECT * FROM branches WHERE active = 1 LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
}

function businessHoursForDate(int $branchId, string $date): array
{
    $weekday = (int) date('w', strtotime($date));
    $query = db()->prepare('SELECT * FROM business_hours WHERE branch_id = ? AND weekday = ?');
    $query->execute([$branchId, $weekday]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: [];
}

function services(): array
{
    return db()->query('SELECT * FROM services WHERE active = 1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

function saveServiceSampleUpload(int $serviceId): ?string
{
    $file = $_FILES['sample_image'] ?? null;
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > 5 * 1024 * 1024) {
        throw new RuntimeException('Choose an image smaller than 5 MB.');
    }

    $imageInfo = getimagesize($file['tmp_name']);
    $mime = $imageInfo['mime'] ?? '';
    if ($mime !== 'image/jpeg' || ($imageInfo[0] ?? 0) !== 800 || ($imageInfo[1] ?? 0) !== 500) {
        throw new RuntimeException('Please select the sample image again so it can be automatically resized to 800 × 500 pixels.');
    }

    $directory = __DIR__ . '/uploads/service-samples';
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('The sample image folder could not be created.');
    }
    $filename = $serviceId . '-' . bin2hex(random_bytes(8)) . '.jpg';
    if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $filename)) {
        throw new RuntimeException('The sample image could not be saved.');
    }

    return '/uploads/service-samples/' . $filename;
}

function jsonResponse(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function notificationOwner(string $token): ?array
{
    return SubscriptionService::findOwner(db(), $token);
}

function enforceNotificationRateLimit(string $action, int $limit, int $windowSeconds): bool
{
    $key = NotificationService::encryptionKey(dirname(__DIR__) . '/storage');
    $ipHash = hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown', $key);
    $now = time();
    $query = db()->prepare('SELECT window_start, request_count FROM notification_rate_limits WHERE action = ? AND ip_hash = ?');
    $query->execute([$action, $ipHash]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        db()->prepare('INSERT INTO notification_rate_limits (action, ip_hash, window_start, request_count) VALUES (?, ?, ?, 1)')->execute([$action, $ipHash, $now]);
        return true;
    }
    if ((int) $row['window_start'] + $windowSeconds <= $now) {
        db()->prepare('UPDATE notification_rate_limits SET window_start = ?, request_count = 1 WHERE action = ? AND ip_hash = ?')->execute([$now, $action, $ipHash]);
        return true;
    }
    if ((int) $row['request_count'] >= $limit) {
        return false;
    }
    db()->prepare('UPDATE notification_rate_limits SET request_count = request_count + 1 WHERE action = ? AND ip_hash = ?')->execute([$action, $ipHash]);
    return true;
}

function upsertPushSubscription(array $owner, array $subscription, string $deviceLabel, string $browserInfo): int
{
    $subscriptionId = SubscriptionService::save(db(), dirname(__DIR__) . '/storage', $owner, $subscription, $deviceLabel, $browserInfo);
    if ($owner['type'] === 'queue') {
        queuePositionNotification($owner['id']);
    }
    return $subscriptionId;
}

function queuePositionNotification(int $queueId): void
{
    $query = db()->prepare(
        "SELECT q.branch_id, q.queue_date, q.queue_number, q.status,
                (SELECT COUNT(*) FROM queue_entries ahead
                 WHERE ahead.branch_id = q.branch_id AND ahead.queue_date = q.queue_date
                   AND ahead.queue_number < q.queue_number
                   AND ahead.status IN ('waiting','called','in_service')) AS ahead_count
         FROM queue_entries q WHERE q.id = ?"
    );
    $query->execute([$queueId]);
    $queue = $query->fetch(PDO::FETCH_ASSOC);
    if (!$queue || $queue['status'] !== 'waiting') {
        return;
    }
    $ahead = (int) $queue['ahead_count'];
    if ($ahead === 2) {
        NotificationService::queue(db(), 'queue_two_ahead', 'You are getting closer', 'There are two customers ahead of you. Please stay nearby.', 'queue:' . $queueId . ':two-ahead', null, $queueId);
    } elseif ($ahead === 1) {
        NotificationService::queue(db(), 'queue_next', 'You are almost next', 'There is one customer ahead of you. Please stay nearby.', 'queue:' . $queueId . ':next', null, $queueId);
    }
}

function pushInviteMarkup(string $token, string $kind): string
{
    $title = $kind === 'appointment' ? 'Stay Updated on Your Appointment' : 'Stay Updated in the Queue';
    $description = 'Enable notifications for reminders, queue updates, and an alert when your barber is ready.';
    $manageUrl = '/notifications/manage/' . rawurlencode($token);
    return '<section class="card push-invitation" data-push-invitation data-manage-token="' . e($token) . '" data-owner-kind="' . e($kind) . '">'
        . '<div class="eyebrow">Optional notifications</div><h3>' . e($title) . '</h3><p class="muted">' . e($description) . '</p>'
        . '<p class="push-support-message" aria-live="polite">Notifications are optional. You can still use your booking if you skip this.</p>'
        . '<div class="actions"><button class="btn" type="button" data-enable-push>Enable Notifications</button><a class="btn ghost" href="' . e($manageUrl) . '">Notification settings</a><button class="btn ghost" type="button" data-dismiss-push>Maybe Later</button></div>'
        . '<p class="push-ios-help" hidden>On iPhone or iPad, add this website to your Home Screen first, then open it there to enable notifications.</p></section>';
}

function retainSubscriptionUntilCancellationNotice(PDO $database, string $type, int $ownerId, string $eventType): void
{
    $column = $type === 'appointment' ? 'appointment_id' : 'queue_id';
    $query = $database->prepare("SELECT COUNT(*) FROM push_notification_logs WHERE {$column} = ? AND notification_type = ? AND delivery_status IN ('pending','retry','processing')");
    $query->execute([$ownerId, $eventType]);
    if ((int) $query->fetchColumn() === 0) {
        SubscriptionService::deactivateOwner($database, $type, $ownerId);
    }
}

function renderPage(string $title, string $content): void
{
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    $currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
    $navigationLinks = str_starts_with($currentPath, '/admin')
        ? '<div class="navlinks"><a href="/book">Book</a><a href="/walk-in">Walk-in</a><a href="/admin">Staff</a><a href="/admin/notifications">Notifications</a></div>'
        : '<div class="navlinks"><a href="#services">Services</a><a href="#location">Hours</a><button class="nav-book" type="button" onclick="document.getElementById(\'booking-dialog\')?.showModal()">Book now</button></div>';

    echo '<!doctype html><html lang="en"><head>';
    echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<meta name="csrf-token" content="' . e(csrfToken()) . '"><meta name="theme-color" content="#171614">';
    echo '<link rel="manifest" href="/manifest.webmanifest"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-title" content="BarberQueue">';
    echo '<link rel="apple-touch-icon" href="/assets/logo.png">';
    echo '<title>' . e($title) . ' · BarberQueue</title><link rel="stylesheet" href="/assets/style.css">';
    echo '</head><body><nav class="nav"><div class="wrap">';
    echo '<a class="brand" href="/" aria-label="Katropa Barber Shop home"><img src="/assets/logo.png" alt="Katropa Barber Shop"></a>' . $navigationLinks;
    echo '</div></nav><main class="wrap">' . $content . '</main>';
    if ($currentPath === '/admin') {
        echo '<script src="/assets/service-samples.js" defer></script>';
    } elseif (str_starts_with($currentPath, '/admin/notifications')) {
        echo '<script src="/assets/admin-notifications.js" defer></script>';
    } else {
        echo '<script src="/assets/push.js" defer></script>';
    }
    echo '<footer class="footer"><div class="wrap">BarberQueue</div></footer></body></html>';
    exit;
}

function renderForm(string $title, string $intro, string $action, string $fields): void
{
    $content = '<section class="section form"><div class="eyebrow">BarberQueue</div>';
    $content .= '<h1>' . e($title) . '</h1><p class="muted">' . e($intro) . '</p>';
    $content .= '<form method="post" action="' . e($action) . '" class="card">';
    $content .= '<input type="hidden" name="csrf" value="' . csrfToken() . '">' . $fields . '</form></section>';
    renderPage($title, $content);
}

function seedDemoData(): void
{
    if ((int) db()->query('SELECT COUNT(*) FROM branches')->fetchColumn()) {
        return;
    }

    $database = db();
    $database->beginTransaction();
    $database->exec("INSERT INTO branches (name,address,timezone,phone) VALUES ('Katropa BARBERSHOP - PalmSolution','18 Makati Avenue, Manila','Asia/Manila','+63 917 555 0198')");
    $branchId = (int) $database->lastInsertId();
    $database->prepare('INSERT INTO users (name,email,password_hash,role) VALUES (?,?,?,?)')->execute([
        'Demo Admin', 'admin@barberqueue.test', password_hash('change-me', PASSWORD_DEFAULT), 'admin',
    ]);

    foreach ([
        ['Classic Cut', 'Clean taper and finish', 45, 350],
        ['Beard Sculpt', 'Hot towel beard shaping', 30, 280],
        ['Signature Cut & Beard', 'Full service cut and beard', 70, 560],
    ] as $service) {
        $database->prepare('INSERT INTO services (name,description,duration_minutes,price) VALUES (?,?,?,?)')->execute($service);
    }

    foreach (['Marco Santos', 'Eli Reyes', 'Noah Cruz'] as $barberName) {
        $database->prepare('INSERT INTO barbers (name,branch_id) VALUES (?,?)')->execute([$barberName, $branchId]);
        $barberId = (int) $database->lastInsertId();
        foreach ($database->query('SELECT id FROM services')->fetchAll(PDO::FETCH_COLUMN) as $serviceId) {
            $database->prepare('INSERT INTO barber_services VALUES (?,?)')->execute([$barberId, $serviceId]);
        }
    }

    for ($weekday = 0; $weekday < 7; $weekday++) {
        $database->prepare('INSERT INTO business_hours (branch_id,weekday,opens_at,closes_at,closed) VALUES (?,?,?,?,?)')->execute([
            $branchId, $weekday, '10:00', '20:00', $weekday === 1 ? 1 : 0,
        ]);
    }

    $database->prepare('INSERT INTO access_points (branch_id,type,label,token_hash) VALUES (?,?,?,?)')->execute([
        $branchId, 'QR', 'Main entrance', hash('sha256', 'demo-entrance'),
    ]);
    $database->commit();
}

// -----------------------------------------------------------------------------
// Request setup
// -----------------------------------------------------------------------------

seedDemoData();
$shop = branch();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($path === '/api/push/config' && $method === 'GET') {
    $enabled = NotificationService::setting(db(), 'web_push_enabled', '0') === '1';
    $publicKey = getenv('VAPID_PUBLIC_KEY') ?: '';
    $privateKey = getenv('VAPID_PRIVATE_KEY') ?: '';
    $subject = getenv('VAPID_SUBJECT') ?: '';
    $configured = $publicKey !== '' && $privateKey !== '' && $subject !== '';
    jsonResponse(['enabled' => $enabled && $configured, 'publicKey' => $enabled && $configured ? $publicKey : null]);
}

if ($path === '/api/push/subscribe' && $method === 'POST') {
    if (!enforceNotificationRateLimit('push-subscribe', 10, 600)) {
        jsonResponse(['error' => 'Too many notification requests. Please wait and try again.'], 429);
    }
    if (!hash_equals($_SESSION['csrf'] ?? '', $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        jsonResponse(['error' => 'Security check failed. Refresh the page and try again.'], 419);
    }
    $requestBody = (string) file_get_contents('php://input', false, null, 0, 8193);
    $payload = json_decode($requestBody, true);
    if (strlen($requestBody) > 8192 || !is_array($payload)) {
        jsonResponse(['error' => 'The notification request was invalid.'], 400);
    }
    if (NotificationService::setting(db(), 'web_push_enabled', '0') !== '1' || !(getenv('VAPID_PUBLIC_KEY') ?: '') || !(getenv('VAPID_PRIVATE_KEY') ?: '') || !(getenv('VAPID_SUBJECT') ?: '')) {
        jsonResponse(['error' => 'Web Push is not configured yet. Please contact the shop.'], 503);
    }
    $owner = notificationOwner((string) ($payload['token'] ?? ''));
    if (!$owner) {
        jsonResponse(['error' => 'This notification link is invalid or expired.'], 404);
    }
    $recordQuery = db()->prepare('SELECT status FROM ' . $owner['table'] . ' WHERE id = ?');
    $recordQuery->execute([$owner['id']]);
    if (!in_array($recordQuery->fetchColumn(), ['confirmed', 'pending', 'waiting', 'called', 'in_service'], true)) {
        jsonResponse(['error' => 'This booking or queue is no longer eligible for notifications.'], 410);
    }
    try {
        upsertPushSubscription(
            $owner,
            is_array($payload['subscription'] ?? null) ? $payload['subscription'] : [],
            (string) ($payload['deviceLabel'] ?? 'This device'),
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
        );
    } catch (InvalidArgumentException $error) {
        jsonResponse(['error' => $error->getMessage()], 422);
    } catch (Throwable $error) {
        error_log('Push subscription could not be saved: ' . $error->getMessage());
        jsonResponse(['error' => 'Notifications could not be saved. Please try again later.'], 500);
    }
    jsonResponse(['ok' => true, 'message' => 'Notifications are enabled on this device.']);
}

if ($path === '/api/push/revoke' && $method === 'POST') {
    if (!enforceNotificationRateLimit('push-revoke', 20, 600)) {
        jsonResponse(['error' => 'Too many notification requests. Please wait and try again.'], 429);
    }
    if (!hash_equals($_SESSION['csrf'] ?? '', $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        jsonResponse(['error' => 'Security check failed. Refresh the page and try again.'], 419);
    }
    $payload = json_decode((string) file_get_contents('php://input', false, null, 0, 8193), true);
    $owner = notificationOwner((string) ($payload['token'] ?? ''));
    $endpoint = (string) ($payload['endpoint'] ?? '');
    if (!$owner || strlen($endpoint) > 2048) {
        jsonResponse(['error' => 'This notification link is invalid or expired.'], 404);
    }
    SubscriptionService::revoke(db(), $owner, $endpoint);
    jsonResponse(['ok' => true, 'message' => 'Notifications were disabled on this device.']);
}

if (preg_match('#^/notifications/manage/([a-f0-9]{64})$#i', $path, $notificationManageMatch) && $method === 'GET') {
    $token = strtolower($notificationManageMatch[1]);
    $owner = notificationOwner($token);
    if (!$owner) {
        http_response_code(404);
        renderPage('Notification settings unavailable', '<section class="section"><div class="notice">This secure notification link is invalid or expired.</div></section>');
    }
    $subscriptionCount = db()->prepare("SELECT COUNT(*) FROM push_subscriptions WHERE scope_hash = ? AND status = 'active'");
    $subscriptionCount->execute([$owner['scope_hash']]);
    $content = '<section class="section form"><div class="eyebrow">Notification preferences</div><h1>Manage notifications</h1>';
    $content .= '<div class="card push-settings" data-push-settings data-manage-token="' . e($token) . '">';
    $content .= '<p class="muted">Notifications are optional. You can enable or revoke them for this device without an account.</p>';
    $content .= '<p class="push-current-state">Active devices linked: ' . (int) $subscriptionCount->fetchColumn() . '.</p>';
    $content .= '<p class="push-support-message" aria-live="polite">Browser permission: <span data-permission-state>checking…</span></p>';
    $content .= '<p class="push-ios-help" hidden>On iPhone or iPad, add this website to your Home Screen first, then open it there to enable notifications.</p>';
    $content .= '<div class="actions"><button class="btn" type="button" data-enable-push>Enable on this device</button><button class="btn ghost" type="button" data-revoke-push>Disable on this device</button></div>';
    $content .= '<p class="muted">If permission was denied, change notification access in your browser or device settings.</p></div></section>';
    renderPage('Notification settings', $content);
}

// -----------------------------------------------------------------------------
// Customer landing page and access points
// -----------------------------------------------------------------------------

if ($path === '/' || $path === '/index.php') {
    $cards = '';
    foreach (services() as $service) {
        $cards .= '<article class="card service-card">';
        if (!empty($service['sample_image'])) {
            $cards .= '<img class="service-sample" src="' . e($service['sample_image']) . '" alt="' . e($service['name']) . ' sample">';
        }
        $cards .= '<h3>' . e($service['name']) . '</h3>';
        $cards .= '<p class="muted">' . e($service['description']) . '</p>';
        $cards .= '<span>' . (int) $service['duration_minutes'] . ' min</span>';
        $cards .= '<span class="price"> · ₱' . number_format((float) $service['price']) . '</span></article>';
    }

    $hours = businessHoursForDate((int) $shop['id'], date('Y-m-d'));
    $status = $hours && !(int) $hours['closed']
        ? '<span class="ok">' . e(substr((string) $hours['opens_at'], 0, 5)) . '–' . e(substr((string) $hours['closes_at'], 0, 5)) . '</span>'
        : '<span class="danger">Closed today</span>';

    $content = '<section class="hero home-hero"><img class="hero-banner" src="/assets/banner.png" alt="Inside the Katropa Barber Shop"><div class="hero-shade"></div><div class="hero-copy"><div class="eyebrow"><span class="live-dot"></span> Katropa Barber Shop · Open today</div>';
    $bookingServiceOptions = '';
    foreach (services() as $service) {
        $bookingServiceOptions .= '<option value="' . $service['id'] . '">' . e($service['name']);
        $bookingServiceOptions .= ' · ' . (int) $service['duration_minutes'] . ' min · ₱' . number_format((float) $service['price']) . '</option>';
    }

    $bookingBarberOptions = '';
    foreach (db()->query('SELECT id, name FROM barbers WHERE active = 1 ORDER BY name') as $barber) {
        $bookingBarberOptions .= '<option value="' . $barber['id'] . '">' . e($barber['name']) . '</option>';
    }

    $bookingReference = trim($_GET['booking'] ?? '');
    $bookingConfirmation = null;
    $pushInvitation = null;
    if ($bookingReference !== '') {
        $confirmationQuery = db()->prepare(
            'SELECT a.public_reference, a.appointment_date, a.starts_at, s.name AS service_name
             FROM appointments a JOIN services s ON s.id = a.service_id
             WHERE a.public_reference = ? AND a.branch_id = ?'
        );
        $confirmationQuery->execute([$bookingReference, $shop['id']]);
        $bookingConfirmation = $confirmationQuery->fetch();
        if ($bookingConfirmation && ($_SESSION['push_invitation']['reference'] ?? '') === $bookingReference) {
            $pushInvitation = $_SESSION['push_invitation'];
            unset($_SESSION['push_invitation']);
        }
    }

    if ($bookingConfirmation) {
        $bookingModal = '<dialog id="booking-dialog" class="dialog"><div class="eyebrow">Booking received</div>';
        $bookingModal .= '<h2>You are on the books.</h2><div class="ticket">';
        $bookingModal .= '<div class="muted">Your reference</div><div class="number">' . e($bookingConfirmation['public_reference']) . '</div>';
        $bookingModal .= '<p>' . e($bookingConfirmation['service_name']) . ' · ' . e($bookingConfirmation['appointment_date']) . ' at ' . e($bookingConfirmation['starts_at']) . '</p>';
        $bookingModal .= '<p class="muted">Save this reference to view your appointment status.</p></div>';
        if ($pushInvitation) {
            $bookingModal .= pushInviteMarkup($pushInvitation['token'], 'appointment');
        }
        $bookingModal .= '<div class="dialog-actions"><a class="btn" href="/appointment/' . e($bookingConfirmation['public_reference']) . '">View appointment</a><button class="btn ghost" type="button" onclick="this.closest(\'dialog\').close()">Close</button></div></dialog>';
        $bookingModal .= '<script>document.getElementById("booking-dialog").showModal();</script>';
    } else {
        $bookingModal = '<dialog id="booking-dialog" class="dialog"><form method="post" action="/book/confirm">';
        $bookingModal .= '<input type="hidden" name="csrf" value="' . csrfToken() . '">';
        $bookingModal .= '<h2>Book an appointment</h2><p class="muted">Choose your service, barber, and preferred time.</p>';
        $bookingModal .= '<div class="field"><label for="landing-book-service">Service</label><select id="landing-book-service" name="service_id" required>' . $bookingServiceOptions . '</select></div>';
        $bookingModal .= '<div class="field"><label for="landing-book-barber">Barber</label><select id="landing-book-barber" name="barber_id"><option value="">Any available barber</option>' . $bookingBarberOptions . '</select></div>';
        $bookingModal .= '<div class="field"><label for="landing-book-date">Date</label><input id="landing-book-date" type="date" name="date" min="' . date('Y-m-d') . '" value="' . date('Y-m-d') . '" required></div>';
        $bookingModal .= '<div class="field"><label for="landing-book-time">Preferred time</label><input id="landing-book-time" type="time" name="time" value="10:00" required></div>';
        $bookingModal .= '<div class="field"><label for="landing-book-name">Your name</label><input id="landing-book-name" name="name" maxlength="80" required></div>';
        $bookingModal .= '<div class="field"><label for="landing-book-phone">Mobile number</label><input id="landing-book-phone" name="phone" type="tel" maxlength="30" required></div>';
        $bookingModal .= '<div class="dialog-actions"><button class="btn" type="submit">Request booking</button><button class="btn ghost" type="button" onclick="this.closest(\'dialog\').close()">Close</button></div></form></dialog>';
    }

    $queueModal = '<dialog id="queue-dialog" class="dialog"><form method="post" action="/walk-in">';
    $queueModal .= '<input type="hidden" name="csrf" value="' . csrfToken() . '">';
    $queueModal .= '<h2>Join the walk-in queue</h2><p class="muted">Get a place in line and keep your phone handy for updates.</p>';
    $queueModal .= '<div class="field"><label for="landing-queue-service">Service</label><select id="landing-queue-service" name="service_id">' . $bookingServiceOptions . '</select></div>';
    $queueModal .= '<div class="field"><label for="landing-queue-name">Your name</label><input id="landing-queue-name" name="name" maxlength="80" required></div>';
    $queueModal .= '<div class="field"><label for="landing-queue-phone">Mobile number</label><input id="landing-queue-phone" name="phone" maxlength="30" required></div>';
    $queueModal .= '<div class="dialog-actions"><button class="btn" type="submit">Get my queue number</button><button class="btn ghost" type="button" onclick="this.closest(\'dialog\').close()">Close</button></div></form></dialog>';

    $content .= '<p class="hero-kicker">Classic craft. Modern confidence.</p>';
    $content .= '<h1>Look sharp.<br><em>Feel unstoppable.</em></h1>';
    $content .= '<p class="hero-description">Premium cuts, clean fades, and beard care from barbers who pay attention to every detail.</p>';
    $content .= '<div class="actions"><button class="btn" type="button" onclick="document.getElementById(\'booking-dialog\').showModal()">Book an appointment <span aria-hidden="true">→</span></button><button class="btn ghost" type="button" onclick="document.getElementById(\'queue-dialog\').showModal()">Join walk-in queue</button></div>';
    $content .= '<div class="hero-meta"><div><strong>10:00–20:00</strong><span>Today’s hours</span></div><div><strong>Walk-ins</strong><span>Always welcome</span></div></div>';
    $content .= '</div></section>';
    $content .= '<section class="section service-catalog" id="services"><div class="section-heading"><div><div class="eyebrow">Our specialties</div><h2>Choose your look</h2></div><p>Built around the details that make it yours.</p></div><div class="grid service-grid">' . $cards . '</div></section>';
    $todayHoursText = $hours && !(int) $hours['closed']
        ? e(substr((string) $hours['opens_at'], 0, 5)) . '–' . e(substr((string) $hours['closes_at'], 0, 5))
        : 'Closed';
    $content .= '<section class="section shop-details" id="location"><div class="detail-card hours-card"><div class="eyebrow">Visit the shop</div><h3>Hours & location</h3><p>Open today <strong>' . $status . '</strong></p><p class="muted">Today’s schedule · ' . $todayHoursText . '</p><p class="address">052 Mindanao St., Phase 4, Lupang Pangako,<br>Barangay Payatas, Quezon City, 1119 Metro Manila</p></div>';
    $content .= '<div class="detail-card track-card"><div class="eyebrow">Already booked?</div><h3>Track your appointment</h3><p class="muted">Enter your reference number for live status updates.</p><form class="track-form" method="get" action="/track"><div class="field"><label for="track-reference">Reference number</label><div class="track-row"><input id="track-reference" name="reference" maxlength="24" placeholder="Enter reference" required><button class="btn" type="submit">Track</button></div></div></form></div></section>';
    $content .= $bookingModal . $queueModal;
    renderPage('Your time, well spent', $content);
}

if ($path === '/services') {
    header('Location: /');
    exit;
}

if ($path === '/track' && $method === 'GET') {
    $reference = strtoupper(trim($_GET['reference'] ?? ''));
    if ($reference === '' || !preg_match('/^[A-Z0-9]{6,24}$/', $reference)) {
        renderPage('Track appointment', '<section class="section"><div class="notice">Please enter a valid appointment reference number.</div><a class="btn" href="/">Back home</a></section>');
    }

    header('Location: /appointment/' . urlencode($reference));
    exit;
}

if (str_starts_with($path, '/go/')) {
    $token = substr($path, 4);
    $query = db()->prepare('SELECT branch_id FROM access_points WHERE token_hash = ? AND active = 1');
    $query->execute([hash('sha256', $token)]);
    if (!$query->fetch()) {
        http_response_code(404);
        renderPage('Access unavailable', '<section class="section"><div class="notice">This access point is no longer active.</div><a class="btn" href="/">Go to shop</a></section>');
    }
    header('Location: /');
    exit;
}

// -----------------------------------------------------------------------------
// Booking flow
// -----------------------------------------------------------------------------

if ($path === '/book' && $method === 'GET') {
    $serviceOptions = '';
    foreach (services() as $service) {
        $serviceOptions .= '<option value="' . $service['id'] . '">' . e($service['name']);
        $serviceOptions .= ' · ' . (int) $service['duration_minutes'] . ' min · ₱' . number_format((float) $service['price']) . '</option>';
    }

    $barberOptions = '';
    foreach (db()->query('SELECT id,name FROM barbers WHERE active = 1') as $barber) {
        $barberOptions .= '<option value="' . $barber['id'] . '">' . e($barber['name']) . '</option>';
    }

    $fields = '<div class="field"><label for="service">Service</label><select id="service" name="service_id" required>' . $serviceOptions . '</select></div>';
    $fields .= '<div class="field"><label for="barber">Barber</label><select id="barber" name="barber_id"><option value="">Any available barber</option>' . $barberOptions . '</select></div>';
    $fields .= '<div class="field"><label for="date">Date</label><input id="date" type="date" name="date" min="' . date('Y-m-d') . '" value="' . date('Y-m-d') . '" required></div>';
    $fields .= '<div class="field"><label for="time">Preferred time</label><input id="time" type="time" name="time" value="10:00" required></div>';
    $fields .= '<div class="field"><label for="name">Your name</label><input id="name" name="name" maxlength="80" required></div>';
    $fields .= '<div class="field"><label for="phone">Mobile number</label><input id="phone" name="phone" type="tel" maxlength="30" required></div>';
    $fields .= '<button class="btn" type="submit">Request booking</button>';
    renderForm('Book a chair', 'Choose a service and preferred barber. We will confirm the exact slot on submission.', '/book/confirm', $fields);
}

if ($path === '/book/confirm' && $method === 'POST') {
    requireCsrf();
    $serviceId = (int) ($_POST['service_id'] ?? 0);
    $date = $_POST['date'] ?? '';
    $time = $_POST['time'] ?? '';
    $name = trim($_POST['name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $chosenBarber = (int) ($_POST['barber_id'] ?? 0);
    $query = db()->prepare('SELECT * FROM services WHERE id = ? AND active = 1');
    $query->execute([$serviceId]);
    $service = $query->fetch();
    $appointmentTime = DateTime::createFromFormat('Y-m-d H:i', "$date $time");
    $error = !$service || !$appointmentTime || $appointmentTime->format('Y-m-d H:i') !== "$date $time" || $appointmentTime < new DateTime('now')
        ? 'Please choose a valid future date and time.' : '';
    if (!$name || !$phone) {
        $error = 'Name and mobile number are required.';
    }
    if (!$error && $service) {
        $endTime = (clone $appointmentTime)->modify('+' . (int) $service['duration_minutes'] . ' minutes');
        $hours = businessHoursForDate((int) $shop['id'], $date);
        if (!$hours || (int) $hours['closed']) {
            $error = 'The shop is closed on that day. Please choose another date.';
        } elseif ($appointmentTime->format('H:i') < substr((string) $hours['opens_at'], 0, 5)
            || $endTime->format('H:i') > substr((string) $hours['closes_at'], 0, 5)) {
            $error = 'Please choose a time within the shop’s operating hours.';
        }
    }

    $barberId = $chosenBarber;
    if (!$error) {
        $barberQuery = db()->prepare('SELECT b.id FROM barbers b JOIN barber_services bs ON bs.barber_id = b.id WHERE b.active = 1 AND bs.service_id = ?' . ($chosenBarber ? ' AND b.id = ?' : '') . ' ORDER BY b.id');
        $barberQuery->execute($chosenBarber ? [$serviceId, $chosenBarber] : [$serviceId]);
        foreach ($barberQuery->fetchAll(PDO::FETCH_COLUMN) as $candidateId) {
            $endTime = (clone $appointmentTime)->modify('+' . $service['duration_minutes'] . ' minutes');
            $conflictQuery = db()->prepare("SELECT COUNT(*) FROM appointments WHERE barber_id = ? AND appointment_date = ? AND status NOT IN ('cancelled','no_show') AND starts_at < ? AND ends_at > ?");
            $conflictQuery->execute([$candidateId, $date, $endTime->format('H:i'), $appointmentTime->format('H:i')]);
            if (!(int) $conflictQuery->fetchColumn()) {
                $barberId = (int) $candidateId;
                break;
            }
        }
        if (!$barberId) {
            $error = 'That time is no longer available. Please choose another barber or time.';
        }
    }
    if ($error) {
        renderPage('Booking unavailable', '<section class="section"><div class="notice">' . e($error) . '</div><a class="btn" href="/book">Try again</a></section>');
    }

    $reference = publicReference();
    $endTime = (clone $appointmentTime)->modify('+' . $service['duration_minutes'] . ' minutes');
    $manageToken = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO appointments (public_reference,manage_token_hash,branch_id,barber_id,customer_name,phone,service_id,appointment_date,starts_at,ends_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([
        $reference, hash('sha256', $manageToken), $shop['id'], $barberId, $name, $phone, $serviceId, $date, $appointmentTime->format('H:i'), $endTime->format('H:i'), now(),
    ]);
    $appointmentId = (int) db()->lastInsertId();
    $_SESSION['push_invitation'] = ['reference' => $reference, 'token' => $manageToken];

    // Return to the landing page and replace the booking modal with confirmation.
    header('Location: /?booking=' . urlencode($reference));
    exit;

    /* Legacy inline confirmation kept out of the request flow.
    $content = '<section class="section"><div class="eyebrow">Booking received</div><h1>You are on the books.</h1><div class="ticket">';
    $content .= '<div class="muted">Your reference</div><div class="number">' . e($reference) . '</div>';
    $content .= '<p>' . e($service['name']) . ' · ' . e($date) . ' at ' . e($time) . '</p><p class="muted">Save this reference to view your status.</p>';
    $content .= '<a class="btn" href="/appointment/' . e($reference) . '">View booking</a></div></section>';
    renderPage('Booking confirmation', $content);
    */
}

// -----------------------------------------------------------------------------
// Walk-in queue and public status pages
// -----------------------------------------------------------------------------

if ($path === '/walk-in' && $method === 'GET') {
    $options = '';
    foreach (services() as $service) {
        $options .= '<option value="' . $service['id'] . '">' . e($service['name']) . ' · ₱' . number_format((float) $service['price']) . '</option>';
    }
    $fields = '<div class="field"><label for="service">Service</label><select id="service" name="service_id">' . $options . '</select></div>';
    $fields .= '<div class="field"><label for="name">Your name</label><input id="name" name="name" maxlength="80" required></div>';
    $fields .= '<div class="field"><label for="phone">Mobile number</label><input id="phone" name="phone" maxlength="30" required></div><button class="btn" type="submit">Get my queue number</button>';
    renderForm('Join the walk-in queue', 'Get a place in line and keep your phone handy for status updates.', '/walk-in', $fields);
}

if ($path === '/walk-in' && $method === 'POST') {
    requireCsrf();
    $serviceId = (int) ($_POST['service_id'] ?? 0);
    $queueDate = date('Y-m-d');
    $queueNumber = (int) db()->query('SELECT COALESCE(MAX(queue_number),0)+1 FROM queue_entries WHERE branch_id = ' . (int) $shop['id'] . ' AND queue_date = ' . db()->quote($queueDate))->fetchColumn();
    $reference = publicReference();
    $manageToken = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO queue_entries (public_reference,manage_token_hash,branch_id,queue_date,queue_number,customer_name,phone,service_id,created_at) VALUES (?,?,?,?,?,?,?,?,?)')->execute([
        $reference, hash('sha256', $manageToken), $shop['id'], $queueDate, $queueNumber, trim($_POST['name'] ?? ''), trim($_POST['phone'] ?? ''), $serviceId, now(),
    ]);
    $queueId = (int) db()->lastInsertId();
    $content = '<section class="section"><div class="eyebrow">You are in line</div><h1>Keep this ticket handy.</h1><div class="ticket"><div class="muted">Queue number</div><div class="number">Q' . str_pad((string) $queueNumber, 2, '0', STR_PAD_LEFT) . '</div><p>Status: <span class="pill">WAITING</span></p><a class="btn" href="/queue/' . e($reference) . '">View live status</a></div>' . pushInviteMarkup($manageToken, 'queue') . '</section>';
    renderPage('Queue ticket', $content);
}

if (preg_match('#^/(appointment|queue)/([A-F0-9]+)$#', $path, $matches)) {
    $table = $matches[1] === 'appointment' ? 'appointments' : 'queue_entries';
    $query = db()->prepare("SELECT * FROM {$table} WHERE public_reference = ?");
    $query->execute([$matches[2]]);
    $record = $query->fetch();
    if (!$record) {
        http_response_code(404);
        renderPage('Not found', '<section class="section"><div class="notice">That secure link is invalid or expired.</div></section>');
    }

    if ($table === 'appointments' && $method === 'POST') {
        requireCsrf();
        $action = $_POST['action'] ?? '';

        if ($action === 'cancel') {
            if (!in_array($record['status'], ['cancelled', 'completed', 'no_show'], true)) {
                db()->prepare("UPDATE appointments SET status = 'cancelled' WHERE id = ?")->execute([$record['id']]);
                db()->prepare("UPDATE push_notification_logs SET delivery_status = 'cancelled', updated_at = ? WHERE appointment_id = ? AND notification_type <> 'appointment_cancelled' AND delivery_status IN ('pending','retry','processing')")
                    ->execute([now(), $record['id']]);
                NotificationService::rescheduleAppointment(db(), (int) $record['id']);
                NotificationService::queue(db(), 'appointment_cancelled', 'Appointment cancelled', 'Your appointment was cancelled.', 'appointment:' . $record['id'] . ':cancelled', (int) $record['id']);
                retainSubscriptionUntilCancellationNotice(db(), 'appointment', (int) $record['id'], 'appointment_cancelled');
            }

            renderPage(
                'Appointment cancelled',
                '<section class="section"><div class="eyebrow">Appointment update</div>'
                . '<h1>Your appointment is cancelled.</h1>'
                . '<div class="notice">The original barber and time are now available for the next customer to book.</div>'
                . '<a class="btn" href="/book">Book another time</a></section>'
            );
        }

        if ($action === 'reschedule') {
            $newDate = $_POST['date'] ?? '';
            $newTime = $_POST['time'] ?? '';
            $newStart = DateTime::createFromFormat('Y-m-d H:i', "$newDate $newTime");
            $rescheduleError = '';

            if (!$newStart || $newStart->format('Y-m-d H:i') !== "$newDate $newTime" || $newStart < new DateTime('now')) {
                $rescheduleError = 'Please choose a valid future date and time.';
            }

            if (!$rescheduleError) {
                $serviceQuery = db()->prepare('SELECT duration_minutes FROM services WHERE id = ? AND active = 1');
                $serviceQuery->execute([$record['service_id']]);
                $duration = $serviceQuery->fetchColumn();

                if ($duration === false) {
                    $rescheduleError = 'This service is no longer available.';
                } else {
                    $newEnd = (clone $newStart)->modify('+' . (int) $duration . ' minutes');
                    $conflictQuery = db()->prepare(
                        "SELECT COUNT(*) FROM appointments
                         WHERE barber_id = ? AND appointment_date = ? AND id != ?
                           AND status NOT IN ('cancelled', 'no_show')
                           AND starts_at < ? AND ends_at > ?"
                    );
                    $conflictQuery->execute([
                        $record['barber_id'], $newDate, $record['id'],
                        $newEnd->format('H:i'), $newStart->format('H:i'),
                    ]);

                    if ((int) $conflictQuery->fetchColumn()) {
                        $rescheduleError = 'That time is already booked with your barber. Please choose another time.';
                    }
                }
            }

            if ($rescheduleError) {
                renderPage(
                    'Reschedule unavailable',
                    '<section class="section"><div class="notice">' . e($rescheduleError) . '</div>'
                    . '<a class="btn" href="/appointment/' . e($record['public_reference']) . '">Back to appointment</a></section>'
                );
            }

            db()->prepare(
                "UPDATE appointments
                 SET appointment_date = ?, starts_at = ?, ends_at = ?, status = 'confirmed'
                 WHERE id = ?"
            )->execute([$newDate, $newStart->format('H:i'), $newEnd->format('H:i'), $record['id']]);

            NotificationService::queue(
                db(),
                'appointment_rescheduled',
                'Appointment rescheduled',
                'Your appointment time has changed. View your booking for the latest schedule.',
                'appointment:' . $record['id'] . ':rescheduled:' . $newStart->format('YmdHi'),
                (int) $record['id']
            );
            NotificationService::rescheduleAppointment(db(), (int) $record['id']);

            header('Location: /appointment/' . $record['public_reference']);
            exit;
        }
    }

    $serviceQuery = db()->prepare('SELECT name FROM services WHERE id = ?');
    $serviceQuery->execute([$record['service_id']]);
    $serviceName = $serviceQuery->fetchColumn();
    $label = $table === 'appointments' ? 'Appointment' : 'Queue ticket';
    $details = $table === 'appointments'
        ? '<p>' . e($record['appointment_date']) . ' at ' . e($record['starts_at']) . '</p>'
        : '<p>Queue number <strong class="price">Q' . str_pad((string) $record['queue_number'], 2, '0', STR_PAD_LEFT) . '</strong></p><p class="muted">Wait time is an estimate.</p>';

    $actions = '';
    if ($table === 'appointments' && in_array($record['status'], ['pending', 'confirmed'], true)) {
        $reference = e($record['public_reference']);
        $actions .= '<div class="appointment-actions">';
        $actions .= '<button class="btn" type="button" onclick="document.getElementById(\'reschedule-dialog\').showModal()">Reschedule</button>';
        $actions .= '<button class="btn ghost" type="button" onclick="document.getElementById(\'cancel-dialog\').showModal()">Cancel appointment</button>';
        $actions .= '</div>';
        $actions .= '<dialog id="reschedule-dialog" class="dialog"><form method="post" action="/appointment/' . $reference . '">';
        $actions .= '<input type="hidden" name="csrf" value="' . csrfToken() . '"><input type="hidden" name="action" value="reschedule">';
        $actions .= '<h2>Reschedule appointment</h2><p class="muted">Choose a new time with your assigned barber.</p>';
        $actions .= '<div class="field"><label for="reschedule-date">Date</label><input id="reschedule-date" type="date" name="date" min="' . date('Y-m-d') . '" value="' . e($record['appointment_date']) . '" required></div>';
        $actions .= '<div class="field"><label for="reschedule-time">Time</label><input id="reschedule-time" type="time" name="time" value="' . e($record['starts_at']) . '" required></div>';
        $actions .= '<div class="dialog-actions"><button class="btn" type="submit">Save new time</button><button class="btn ghost" type="button" onclick="this.closest(\'dialog\').close()">Keep current time</button></div></form></dialog>';
        $actions .= '<dialog id="cancel-dialog" class="dialog"><form method="post" action="/appointment/' . $reference . '">';
        $actions .= '<input type="hidden" name="csrf" value="' . csrfToken() . '"><input type="hidden" name="action" value="cancel">';
        $actions .= '<h2>Cancel appointment?</h2><p class="muted">This releases the time slot for another customer and cannot be undone.</p>';
        $actions .= '<div class="dialog-actions"><button class="btn danger-button" type="submit">Yes, cancel</button><button class="btn ghost" type="button" onclick="this.closest(\'dialog\').close()">Keep appointment</button></div></form></dialog>';
    }

    $appointmentView = '<section class="section"><div class="eyebrow">' . $label . '</div><h1>Hello, ' . e(explode(' ', $record['customer_name'])[0]) . '.</h1><div class="ticket"><span class="pill">' . e(strtoupper(str_replace('_', ' ', $record['status']))) . '</span><p>' . e($serviceName) . '</p>' . $details . '<p class="muted">Reference: ' . e($record['public_reference']) . '</p>' . $actions . '</div></section>';
    renderPage($label, $appointmentView);
}

// -----------------------------------------------------------------------------
// Staff login and dashboard
// -----------------------------------------------------------------------------

if ($path === '/login' && $method === 'GET') {
    $fields = '<div class="field"><label for="email">Email</label><input id="email" type="email" name="email" required></div>';
    $fields .= '<div class="field"><label for="password">Password</label><input id="password" type="password" name="password" required></div><button class="btn" type="submit">Sign in</button>';
    renderForm('Staff sign in', 'For authorized shop staff only.', '/login', $fields);
}

if ($path === '/login' && $method === 'POST') {
    requireCsrf();
    $query = db()->prepare('SELECT * FROM users WHERE email = ? AND active = 1');
    $query->execute([trim($_POST['email'] ?? '')]);
    $user = $query->fetch();
    if ($user && password_verify($_POST['password'] ?? '', $user['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['user'] = $user;
        header('Location: /admin');
        exit;
    }
    renderPage('Sign in failed', '<section class="section"><div class="notice">Invalid staff credentials.</div><a class="btn" href="/login">Try again</a></section>');
}

if ($path === '/logout') {
    session_destroy();
    header('Location: /');
    exit;
}

// -----------------------------------------------------------------------------
// Admin service management
// -----------------------------------------------------------------------------

if ($path === '/admin/complete' && $method === 'POST') {
    if (empty($_SESSION['user'])) {
        http_response_code(403);
        renderPage('Access denied', '<section class="section"><div class="notice">Staff sign-in is required.</div></section>');
    }

    requireCsrf();
    $recordType = $_POST['record_type'] ?? '';
    $recordId = (int) ($_POST['record_id'] ?? 0);

    if ($recordId > 0 && in_array($recordType, ['appointment', 'walk-in'], true)) {
        $table = $recordType === 'appointment' ? 'appointments' : 'queue_entries';
        db()->prepare("UPDATE {$table} SET status = 'completed' WHERE id = ?")->execute([$recordId]);
        if ($recordType === 'appointment') {
            NotificationService::rescheduleAppointment(db(), $recordId);
            SubscriptionService::deactivateOwner(db(), 'appointment', $recordId);
        } else {
            SubscriptionService::deactivateOwner(db(), 'queue', $recordId);
            $queueQuery = db()->prepare('SELECT branch_id, queue_date FROM queue_entries WHERE id = ?');
            $queueQuery->execute([$recordId]);
            $queueScope = $queueQuery->fetch(PDO::FETCH_ASSOC);
            if ($queueScope) {
                $waitingQuery = db()->prepare("SELECT id FROM queue_entries WHERE branch_id = ? AND queue_date = ? AND status = 'waiting'");
                $waitingQuery->execute([$queueScope['branch_id'], $queueScope['queue_date']]);
                foreach ($waitingQuery->fetchAll(PDO::FETCH_COLUMN) as $waitingQueueId) {
                    queuePositionNotification((int) $waitingQueueId);
                }
            }
        }
    }

    header('Location: /admin');
    exit;
}

if ($path === '/admin/queue/status' && $method === 'POST') {
    if (empty($_SESSION['user']) || ($_SESSION['user']['role'] ?? '') !== 'admin') {
        http_response_code(403);
        renderPage('Access denied', '<section class="section"><div class="notice">Only administrators can manage the queue.</div></section>');
    }
    requireCsrf();
    $queueId = (int) ($_POST['queue_id'] ?? 0);
    $newStatus = (string) ($_POST['status'] ?? '');
    $query = db()->prepare('SELECT * FROM queue_entries WHERE id = ?');
    $query->execute([$queueId]);
    $queue = $query->fetch(PDO::FETCH_ASSOC);
    if ($queue && $newStatus === 'notify_delay' && in_array($queue['status'], ['waiting', 'called', 'in_service'], true)) {
        NotificationService::queue(
            db(),
            'queue_delayed',
            'Queue delay update',
            'The walk-in queue is delayed. Please stay nearby for further updates.',
            'queue:' . $queueId . ':delay:' . intdiv(time(), 900),
            null,
            $queueId
        );
        header('Location: /admin');
        exit;
    }
    $allowedTransitions = [
        'waiting' => ['called', 'cancelled', 'no_show'],
        'called' => ['waiting', 'in_service', 'completed', 'cancelled', 'no_show'],
        'in_service' => ['completed', 'cancelled'],
    ];
    if ($queue && in_array($newStatus, $allowedTransitions[$queue['status']] ?? [], true)) {
        db()->prepare('UPDATE queue_entries SET status = ? WHERE id = ?')->execute([$newStatus, $queueId]);
        if (in_array($newStatus, ['cancelled', 'no_show', 'completed'], true)) {
            db()->prepare("UPDATE push_notification_logs SET delivery_status = 'cancelled', updated_at = ? WHERE queue_id = ? AND notification_type <> 'queue_cancelled' AND delivery_status IN ('pending','retry','processing')")
                ->execute([now(), $queueId]);
        }
        $eventKey = 'queue:' . $queueId . ':' . $newStatus . ':' . date('YmdHis');
        if ($newStatus === 'called') {
            NotificationService::queue(db(), 'queue_next', 'You are next', 'Please stay nearby. Your barber will be ready shortly.', $eventKey . ':next', null, $queueId);
            NotificationService::queue(db(), 'queue_barber_ready', 'Your barber is ready', 'Your barber is ready. Please proceed to the service area.', $eventKey . ':ready', null, $queueId);
        } elseif ($newStatus === 'cancelled' || $newStatus === 'no_show') {
            NotificationService::queue(db(), 'queue_cancelled', 'Queue update', 'Your walk-in queue entry was cancelled.', $eventKey . ':cancelled', null, $queueId);
            retainSubscriptionUntilCancellationNotice(db(), 'queue', $queueId, 'queue_cancelled');
        } elseif ($newStatus === 'completed') {
            SubscriptionService::deactivateOwner(db(), 'queue', $queueId);
        }
        $waitingQuery = db()->prepare("SELECT id FROM queue_entries WHERE branch_id = ? AND queue_date = ? AND status = 'waiting'");
        $waitingQuery->execute([$queue['branch_id'], $queue['queue_date']]);
        foreach ($waitingQuery->fetchAll(PDO::FETCH_COLUMN) as $waitingQueueId) {
            queuePositionNotification((int) $waitingQueueId);
        }
    }
    header('Location: /admin');
    exit;
}

if ($path === '/admin/notifications' && $method === 'POST') {
    if (empty($_SESSION['user']) || ($_SESSION['user']['role'] ?? '') !== 'admin') {
        http_response_code(403);
        renderPage('Access denied', '<section class="section"><div class="notice">Only administrators can manage notification settings.</div></section>');
    }
    requireCsrf();
    $action = (string) ($_POST['action'] ?? 'save');
    $eventTypes = [
        'appointment_confirmed', 'appointment_reminder', 'appointment_rescheduled', 'appointment_cancelled',
        'queue_registered', 'queue_two_ahead', 'queue_next', 'queue_barber_ready', 'queue_delayed', 'queue_cancelled',
    ];

    if ($action === 'save') {
        NotificationService::setSetting(db(), 'web_push_enabled', isset($_POST['web_push_enabled']) ? '1' : '0');
        foreach ($eventTypes as $eventType) {
            NotificationService::setSetting(db(), 'push_event_' . $eventType, isset($_POST['events'][$eventType]) ? '1' : '0');
        }
        $firstReminder = max(5, min(1440, (int) ($_POST['first_reminder'] ?? 60)));
        $secondReminder = max(5, min(1440, (int) ($_POST['second_reminder'] ?? 15)));
        if ($secondReminder >= $firstReminder) {
            $secondReminder = max(5, $firstReminder - 5);
        }
        NotificationService::setSetting(db(), 'push_reminder_first_minutes', (string) $firstReminder);
        NotificationService::setSetting(db(), 'push_reminder_second_minutes', (string) $secondReminder);
        header('Location: /admin/notifications?notice=saved');
        exit;
    }

    if ($action === 'test') {
        $configured = (bool) (getenv('VAPID_PUBLIC_KEY') ?: '') && (bool) (getenv('VAPID_PRIVATE_KEY') ?: '') && (bool) (getenv('VAPID_SUBJECT') ?: '');
        if (NotificationService::setting(db(), 'web_push_enabled', '0') !== '1' || !$configured) {
            header('Location: /admin/notifications?notice=not-configured');
            exit;
        }
        NotificationService::queue(db(), 'test', 'BarberQueue test', 'Web Push is reaching your browser.', 'test:' . bin2hex(random_bytes(16)));
        header('Location: /admin/notifications?notice=test-queued');
        exit;
    }

    if ($action === 'revoke') {
        $subscriptionId = (int) ($_POST['subscription_id'] ?? 0);
        $subscriptionQuery = db()->prepare('SELECT scope_hash, appointment_id, queue_id FROM push_subscriptions WHERE id = ?');
        $subscriptionQuery->execute([$subscriptionId]);
        $subscription = $subscriptionQuery->fetch(PDO::FETCH_ASSOC);
        if ($subscription) {
            db()->prepare("UPDATE push_subscriptions SET status = 'revoked', updated_at = ? WHERE id = ?")->execute([now(), $subscriptionId]);
            $remainingQuery = db()->prepare("SELECT COUNT(*) FROM push_subscriptions WHERE scope_hash = ? AND status = 'active'");
            $remainingQuery->execute([$subscription['scope_hash']]);
            if ((int) $remainingQuery->fetchColumn() === 0) {
                if ($subscription['appointment_id'] !== null) {
                    db()->prepare('UPDATE notification_preferences SET web_push_enabled = 0, updated_at = ? WHERE appointment_id = ?')->execute([now(), $subscription['appointment_id']]);
                } elseif ($subscription['queue_id'] !== null) {
                    db()->prepare('UPDATE notification_preferences SET web_push_enabled = 0, updated_at = ? WHERE queue_id = ?')->execute([now(), $subscription['queue_id']]);
                }
            }
        }
        header('Location: /admin/notifications?notice=revoked');
        exit;
    }
}

if ($path === '/admin/appointment-notification' && $method === 'POST') {
    if (empty($_SESSION['user']) || ($_SESSION['user']['role'] ?? '') !== 'admin') {
        http_response_code(403);
        renderPage('Access denied', '<section class="section"><div class="notice">Only administrators can send a debug notification.</div></section>');
    }
    requireCsrf();
    $appointmentId = (int) ($_POST['appointment_id'] ?? 0);
    $appointmentQuery = db()->prepare('SELECT id, status FROM appointments WHERE id = ?');
    $appointmentQuery->execute([$appointmentId]);
    $appointment = $appointmentQuery->fetch(PDO::FETCH_ASSOC);
    if (!$appointment || !in_array($appointment['status'], ['pending', 'confirmed'], true)) {
        header('Location: /admin/notifications?notice=appointment-test-inactive');
        exit;
    }
    $configured = (bool) (getenv('VAPID_PUBLIC_KEY') ?: '') && (bool) (getenv('VAPID_PRIVATE_KEY') ?: '') && (bool) (getenv('VAPID_SUBJECT') ?: '');
    if (NotificationService::setting(db(), 'web_push_enabled', '0') !== '1' || !$configured) {
        header('Location: /admin/notifications?notice=not-configured');
        exit;
    }
    $subscriptionQuery = db()->prepare(
        "SELECT COUNT(*) FROM push_subscriptions s
         JOIN notification_preferences p ON p.appointment_id = s.appointment_id AND p.web_push_enabled = 1
         WHERE s.appointment_id = ? AND s.status = 'active'"
    );
    $subscriptionQuery->execute([$appointmentId]);
    if ((int) $subscriptionQuery->fetchColumn() === 0) {
        header('Location: /admin/notifications?notice=appointment-test-no-subscription');
        exit;
    }
    NotificationService::queue(
        db(),
        'test',
        'BarberQueue test',
        'This is a test notification for your active appointment.',
        'appointment-test:' . $appointmentId . ':' . bin2hex(random_bytes(12)),
        $appointmentId
    );
    header('Location: /admin/notifications?notice=appointment-test-queued');
    exit;
}

if ($path === '/admin/notifications' && $method === 'GET') {
    if (empty($_SESSION['user']) || ($_SESSION['user']['role'] ?? '') !== 'admin') {
        header('Location: /login');
        exit;
    }
    $activeSubscriptions = (int) db()->query("SELECT COUNT(*) FROM push_subscriptions WHERE status = 'active'")->fetchColumn();
    $expiredSubscriptions = (int) db()->query("SELECT COUNT(*) FROM push_subscriptions WHERE status = 'expired'")->fetchColumn();
    $sentTodayQuery = db()->prepare("SELECT COUNT(*) FROM push_notification_logs WHERE delivery_status = 'sent' AND sent_at >= ?");
    $sentTodayQuery->execute([date('Y-m-d 00:00:00')]);
    $sentToday = (int) $sentTodayQuery->fetchColumn();
    $failedNotifications = (int) db()->query("SELECT COUNT(*) FROM push_notification_logs WHERE delivery_status = 'failed'")->fetchColumn();
    $pendingNotifications = (int) db()->query("SELECT COUNT(*) FROM push_notification_logs WHERE delivery_status IN ('pending','retry','processing')")->fetchColumn();
    $vapidConfigured = (bool) (getenv('VAPID_PUBLIC_KEY') ?: '') && (bool) (getenv('VAPID_PRIVATE_KEY') ?: '') && (bool) (getenv('VAPID_SUBJECT') ?: '');
    $webPushEnabled = NotificationService::setting(db(), 'web_push_enabled', '0') === '1';
    $firstReminder = (int) NotificationService::setting(db(), 'push_reminder_first_minutes', '60');
    $secondReminder = (int) NotificationService::setting(db(), 'push_reminder_second_minutes', '15');
    $eventNames = [
        'appointment_confirmed' => 'Appointment confirmed',
        'appointment_reminder' => 'Appointment reminders',
        'appointment_rescheduled' => 'Appointment rescheduled',
        'appointment_cancelled' => 'Appointment cancelled',
        'queue_registered' => 'Queue registration',
        'queue_two_ahead' => 'Two customers ahead',
        'queue_next' => 'Customer is next',
        'queue_barber_ready' => 'Barber is ready',
        'queue_delayed' => 'Queue delayed',
        'queue_cancelled' => 'Queue cancelled',
    ];
    $eventControls = '';
    foreach ($eventNames as $eventType => $eventName) {
        $checked = NotificationService::setting(db(), 'push_event_' . $eventType, '1') === '1' ? ' checked' : '';
        $eventControls .= '<label class="notification-event"><input type="checkbox" name="events[' . e($eventType) . ']" value="1"' . $checked . '> ' . e($eventName) . '</label>';
    }
    $noticeText = [
        'saved' => 'Notification settings saved.',
        'test-queued' => 'Test notification queued. The worker will deliver it to active subscriptions.',
        'appointment-test-queued' => 'Appointment debug notification queued for opted-in devices on that appointment.',
        'appointment-test-inactive' => 'Debug notifications are only available for pending or confirmed appointments.',
        'appointment-test-no-subscription' => 'This appointment has no active, opted-in push subscription.',
        'not-configured' => 'Enable Web Push and configure VAPID keys before sending a test.',
        'revoked' => 'Subscription revoked.',
    ][(string) ($_GET['notice'] ?? '')] ?? '';
    $content = '<section class="section"><div class="eyebrow">Operations</div><h1>Notification settings</h1>';
    if ($noticeText !== '') {
        $content .= '<div class="notice">' . e($noticeText) . '</div>';
    }
    $content .= '<div class="kpis">'
        . '<div class="card kpi"><span class="muted">Web Push</span><strong>' . ($webPushEnabled && $vapidConfigured ? 'On' : 'Off') . '</strong></div>'
        . '<div class="card kpi"><span class="muted">VAPID configuration</span><strong>' . ($vapidConfigured ? 'Ready' : 'Missing') . '</strong></div>'
        . '<div class="card kpi"><span class="muted">Active subscriptions</span><strong>' . $activeSubscriptions . '</strong></div>'
        . '<div class="card kpi"><span class="muted">Expired subscriptions</span><strong>' . $expiredSubscriptions . '</strong></div>'
        . '<div class="card kpi"><span class="muted">Sent today</span><strong>' . $sentToday . '</strong></div>'
        . '<div class="card kpi"><span class="muted">Failed notifications</span><strong>' . $failedNotifications . '</strong></div>'
        . '</div>';
    $content .= '<div class="card"><h2>Web Push configuration</h2><p class="muted">Private VAPID keys are read from protected environment configuration and are never shown here.</p>';
    $content .= '<p>Service Worker in this browser: <strong data-admin-sw-status>Checking…</strong></p><p>Queued or retrying notifications: <strong>' . $pendingNotifications . '</strong></p>';
    $content .= '<p>Worker last ran: <strong>' . e(NotificationService::setting(db(), 'push_worker_last_run', 'Not recorded')) . '</strong></p>';
    $content .= '<p class="muted">Web Push is optional. SMS fallback is unavailable because this repository has no SMS provider configured; enabling push will not affect existing booking or queue flows.</p></div>';
    $content .= '<form class="card notification-settings-form" method="post" action="/admin/notifications"><input type="hidden" name="csrf" value="' . csrfToken() . '"><input type="hidden" name="action" value="save">';
    $content .= '<h2>Preferences and events</h2><label class="notification-event"><input type="checkbox" name="web_push_enabled" value="1"' . ($webPushEnabled ? ' checked' : '') . '> Enable Web Push</label>';
    $content .= '<h3>Appointment reminder intervals</h3><div class="reminder-intervals"><label>First reminder, minutes before<input type="number" name="first_reminder" min="5" max="1440" value="' . $firstReminder . '"></label>';
    $content .= '<label>Second reminder, minutes before<input type="number" name="second_reminder" min="5" max="1440" value="' . $secondReminder . '"></label></div>';
    $content .= '<h3>Notification events</h3><div class="notification-events">' . $eventControls . '</div><button class="btn" type="submit">Save settings</button></form>';
    $content .= '<form class="card" method="post" action="/admin/notifications"><input type="hidden" name="csrf" value="' . csrfToken() . '"><input type="hidden" name="action" value="test"><h2>Test delivery</h2><p class="muted">Queue a generic test notification for all customers with an active subscription. No customer details are included.</p><button class="btn" type="submit"' . ($webPushEnabled && $vapidConfigured ? '' : ' disabled') . '>Send test notification</button></form>';

    $subscriptionRows = '';
    $subscriptions = db()->query('SELECT id, appointment_id, queue_id, device_label, browser_info, status, created_at, last_used_at FROM push_subscriptions ORDER BY created_at DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($subscriptions as $subscription) {
        $ownerType = $subscription['appointment_id'] !== null ? 'Appointment' : 'Walk-in queue';
        $revokeForm = $subscription['status'] === 'active'
            ? '<form method="post" action="/admin/notifications"><input type="hidden" name="csrf" value="' . csrfToken() . '"><input type="hidden" name="action" value="revoke"><input type="hidden" name="subscription_id" value="' . (int) $subscription['id'] . '"><button class="btn small danger-button" type="submit">Revoke</button></form>'
            : '';
        $subscriptionRows .= '<tr><td>' . e($ownerType) . '</td><td>' . e($subscription['device_label'] ?: 'Browser device') . '</td><td>' . e($subscription['status']) . '</td><td>' . e($subscription['created_at']) . '</td><td>' . e($subscription['last_used_at'] ?: '—') . '</td><td>' . $revokeForm . '</td></tr>';
    }
    $content .= '<div class="card"><h2>Subscriptions</h2><p class="muted">Device and status information only. Push endpoints and encryption keys are stored encrypted and are not displayed.</p><div class="table-scroll"><table><tr><th>Booking type</th><th>Device</th><th>Status</th><th>Created</th><th>Last used</th><th>Action</th></tr>' . $subscriptionRows . '</table></div></div>';

    $historyRows = '';
    $history = db()->query('SELECT notification_type, title, delivery_status, attempts, scheduled_at, sent_at, error_message, created_at FROM push_notification_logs ORDER BY created_at DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($history as $log) {
        $historyRows .= '<tr><td>' . e(str_replace('_', ' ', $log['notification_type'])) . '</td><td>' . e($log['title']) . '</td><td>' . e($log['delivery_status']) . '</td><td>' . (int) $log['attempts'] . '</td><td>' . e($log['scheduled_at']) . '</td><td>' . e($log['sent_at'] ?: '—') . '</td><td>' . e($log['error_message'] ?: '—') . '</td></tr>';
    }
    $content .= '<div class="card"><h2>Notification history</h2><p class="muted">A successful push response confirms delivery to the push service, not that the customer viewed the notification.</p><div class="table-scroll"><table><tr><th>Type</th><th>Notification</th><th>Status</th><th>Attempts</th><th>Scheduled</th><th>Sent</th><th>Failure</th></tr>' . $historyRows . '</table></div></div></section>';
    renderPage('Notification settings', $content);
}

if ($path === '/admin/hours' && $method === 'POST') {
    if (empty($_SESSION['user']) || ($_SESSION['user']['role'] ?? '') !== 'admin') {
        http_response_code(403);
        renderPage('Access denied', '<section class="section"><div class="notice">Only administrators can manage operating hours.</div></section>');
    }

    requireCsrf();
    $shop = branch();
    if (empty($shop)) {
        renderPage('Hours unavailable', '<section class="section"><div class="notice">The active branch could not be found.</div></section>');
    }

    $errors = [];
    db()->beginTransaction();
    try {
        for ($weekday = 0; $weekday < 7; $weekday++) {
            $closed = isset($_POST['closed'][$weekday]) ? 1 : 0;
            $opensAt = trim((string) ($_POST['opens_at'][$weekday] ?? ''));
            $closesAt = trim((string) ($_POST['closes_at'][$weekday] ?? ''));

            if (!$closed && (!preg_match('/^\d{2}:\d{2}$/', $opensAt) || !preg_match('/^\d{2}:\d{2}$/', $closesAt) || $opensAt >= $closesAt)) {
                $errors[] = 'Enter a valid opening and closing time.';
                break;
            }

            $query = db()->prepare('SELECT id FROM business_hours WHERE branch_id = ? AND weekday = ?');
            $query->execute([(int) $shop['id'], $weekday]);
            $existing = $query->fetchColumn();

            if ($existing) {
                db()->prepare('UPDATE business_hours SET opens_at = ?, closes_at = ?, closed = ? WHERE id = ?')->execute([
                    $closed ? null : $opensAt,
                    $closed ? null : $closesAt,
                    $closed,
                    (int) $existing,
                ]);
            } else {
                db()->prepare('INSERT INTO business_hours (branch_id,weekday,opens_at,closes_at,closed) VALUES (?,?,?,?,?)')->execute([
                    (int) $shop['id'],
                    $weekday,
                    $closed ? null : $opensAt,
                    $closed ? null : $closesAt,
                    $closed,
                ]);
            }
        }

        if ($errors) {
            db()->rollBack();
            renderPage('Operating hours error', '<section class="section"><div class="notice">' . e(implode(' ', $errors)) . '</div><a class="btn" href="/admin">Back to dashboard</a></section>');
        }
        db()->commit();
    } catch (Throwable $error) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $error;
    }

    header('Location: /admin?notice=hours-saved');
    exit;
}

if ($path === '/admin/services' && $method === 'POST') {
    if (empty($_SESSION['user']) || ($_SESSION['user']['role'] ?? '') !== 'admin') {
        http_response_code(403);
        renderPage('Access denied', '<section class="section"><div class="notice">Only administrators can manage services.</div></section>');
    }

    requireCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        $name = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $duration = max(1, (int) ($_POST['duration_minutes'] ?? 0));
        $price = max(0, (float) ($_POST['price'] ?? 0));

        if ($name === '') {
            renderPage('Service error', '<section class="section"><div class="notice">A service name is required.</div><a class="btn" href="/admin">Back to dashboard</a></section>');
        }

        $insert = db()->prepare(
            'INSERT INTO services (name, description, duration_minutes, price) VALUES (?, ?, ?, ?)'
        );
        $insert->execute([$name, $description, $duration, $price]);
        $serviceId = (int) db()->lastInsertId();
        try {
            $sampleImage = saveServiceSampleUpload($serviceId);
        } catch (RuntimeException $error) {
            db()->prepare('DELETE FROM services WHERE id = ?')->execute([$serviceId]);
            renderPage('Service image error', '<section class="section"><div class="notice">' . e($error->getMessage()) . '</div><a class="btn" href="/admin">Back to dashboard</a></section>');
        }
        if ($sampleImage !== null) {
            db()->prepare('UPDATE services SET sample_image = ? WHERE id = ?')->execute([$sampleImage, $serviceId]);
        }
    }

    if ($action === 'update') {
        $serviceId = (int) ($_POST['service_id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $duration = max(1, (int) ($_POST['duration_minutes'] ?? 0));
        $price = max(0, (float) ($_POST['price'] ?? 0));

        if ($serviceId > 0 && $name !== '') {
            try {
                $sampleImage = saveServiceSampleUpload($serviceId);
            } catch (RuntimeException $error) {
                renderPage('Service image error', '<section class="section"><div class="notice">' . e($error->getMessage()) . '</div><a class="btn" href="/admin">Back to dashboard</a></section>');
            }
            db()->prepare(
                'UPDATE services
                 SET name = ?, description = ?, duration_minutes = ?, price = ?
                 WHERE id = ?'
            )->execute([$name, $description, $duration, $price, $serviceId]);
            if ($sampleImage !== null) {
                db()->prepare('UPDATE services SET sample_image = ? WHERE id = ?')->execute([$sampleImage, $serviceId]);
            }
        }
    }

    if ($action === 'set-status') {
        $serviceId = (int) ($_POST['service_id'] ?? 0);
        $active = (int) ($_POST['active'] ?? 0) === 1 ? 1 : 0;

        if ($serviceId > 0) {
            db()->prepare('UPDATE services SET active = ? WHERE id = ?')->execute([$active, $serviceId]);
        }
    }

    header('Location: /admin');
    exit;
}

if ($path === '/admin') {
    if (empty($_SESSION['user'])) {
        header('Location: /login');
        exit;
    }

    $today = date('Y-m-d');
    $appointmentCount = db()->prepare("SELECT COUNT(*) FROM appointments WHERE appointment_date = ? AND status NOT IN ('cancelled','no_show')");
    $appointmentCount->execute([$today]);
    $waitingCount = db()->query("SELECT COUNT(*) FROM queue_entries WHERE queue_date = " . db()->quote($today) . " AND status = 'waiting'")->fetchColumn();
    $completedCount = db()->query("SELECT COUNT(*) FROM queue_entries WHERE queue_date = " . db()->quote($today) . " AND status = 'completed'")->fetchColumn();

    $hoursRows = db()->prepare('SELECT * FROM business_hours WHERE branch_id = ? ORDER BY weekday');
    $hoursRows->execute([(int) $shop['id']]);
    $weeklyHours = [];
    foreach ($hoursRows->fetchAll(PDO::FETCH_ASSOC) as $hourRow) {
        $weeklyHours[(int) $hourRow['weekday']] = $hourRow;
    }
    for ($weekday = 0; $weekday < 7; $weekday++) {
        $weeklyHours[$weekday] ??= [
            'weekday' => $weekday,
            'opens_at' => '10:00',
            'closes_at' => '20:00',
            'closed' => 0,
        ];
    }

    $appointments = db()->query("SELECT a.*,s.name AS service,b.name AS barber FROM appointments a JOIN services s ON s.id=a.service_id LEFT JOIN barbers b ON b.id=a.barber_id WHERE a.appointment_date >= " . db()->quote($today) . ' ORDER BY a.appointment_date,a.starts_at LIMIT 30')->fetchAll();
    $appointmentRows = '';
    foreach ($appointments as $appointment) {
        $completionAction = in_array($appointment['status'], ['completed', 'cancelled', 'no_show'], true)
            ? ''
            : '<form class="inline-form" method="post" action="/admin/complete"><input type="hidden" name="csrf" value="' . csrfToken() . '"><input type="hidden" name="record_type" value="appointment"><input type="hidden" name="record_id" value="' . (int) $appointment['id'] . '"><button class="btn small" type="submit">Complete</button></form>';
        if (in_array($appointment['status'], ['pending', 'confirmed'], true)) {
            $completionAction .= '<form class="inline-form" method="post" action="/admin/appointment-notification"><input type="hidden" name="csrf" value="' . csrfToken() . '"><input type="hidden" name="appointment_id" value="' . (int) $appointment['id'] . '"><button class="btn small ghost" type="submit" title="Queue a debug push only to this appointment’s opted-in devices">Test notification</button></form>';
        }
        $appointmentRows .= '<tr><td><a href="/appointment/' . e($appointment['public_reference']) . '">' . e($appointment['public_reference']) . '</a></td><td>' . e($appointment['appointment_date']) . '<br>' . e($appointment['starts_at']) . '</td><td>' . e($appointment['customer_name']) . '</td><td>' . e($appointment['service']) . '</td><td>' . e($appointment['barber'] ?? 'Any available') . '</td><td><span class="pill">' . e(strtoupper($appointment['status'])) . '</span></td><td>' . $completionAction . '</td></tr>';
    }

    $queueRows = db()->query("SELECT q.*,s.name AS service FROM queue_entries q JOIN services s ON s.id=q.service_id WHERE q.queue_date = " . db()->quote($today) . ' ORDER BY q.queue_number DESC LIMIT 15')->fetchAll();
    $queueTableRows = '';
    foreach ($queueRows as $queue) {
        $queueActions = '';
        $actionsByStatus = [
            'waiting' => ['called' => 'Call', 'cancelled' => 'Cancel'],
            'called' => ['in_service' => 'Start', 'completed' => 'Complete', 'cancelled' => 'Cancel'],
            'in_service' => ['completed' => 'Complete', 'cancelled' => 'Cancel'],
        ];
        foreach ($actionsByStatus[$queue['status']] ?? [] as $nextStatus => $actionLabel) {
            $queueActions .= '<form class="inline-form" method="post" action="/admin/queue/status"><input type="hidden" name="csrf" value="' . csrfToken() . '"><input type="hidden" name="queue_id" value="' . (int) $queue['id'] . '"><input type="hidden" name="status" value="' . e($nextStatus) . '"><button class="btn small" type="submit">' . e($actionLabel) . '</button></form>';
        }
        if (in_array($queue['status'], ['waiting', 'called', 'in_service'], true)) {
            $queueActions .= '<form class="inline-form" method="post" action="/admin/queue/status"><input type="hidden" name="csrf" value="' . csrfToken() . '"><input type="hidden" name="queue_id" value="' . (int) $queue['id'] . '"><input type="hidden" name="status" value="notify_delay"><button class="btn small ghost" type="submit">Delay alert</button></form>';
        }
        $queueTableRows .= '<tr><td>Q' . str_pad((string) $queue['queue_number'], 2, '0', STR_PAD_LEFT) . '</td><td>' . e($queue['customer_name']) . '</td><td>' . e($queue['service']) . '</td><td><span class="pill">' . e(strtoupper(str_replace('_', ' ', $queue['status']))) . '</span></td><td>' . $queueActions . '</td></tr>';
    }

    $serviceRows = '';
    $allServices = db()->query('SELECT * FROM services ORDER BY active DESC, name')->fetchAll();
    foreach ($allServices as $service) {
        $formId = 'service-form-' . (int) $service['id'];
        $serviceRows .= '<tr><td><form id="' . $formId . '" class="service-form" method="post" enctype="multipart/form-data" action="/admin/services">';
        $serviceRows .= '<input type="hidden" name="csrf" value="' . csrfToken() . '">';
        $serviceRows .= '<input type="hidden" name="action" value="update">';
        $serviceRows .= '<input type="hidden" name="service_id" value="' . (int) $service['id'] . '">';
        $serviceRows .= '<input name="name" value="' . e($service['name']) . '" required></form></td>';
        $serviceRows .= '<td><input form="' . $formId . '" name="description" value="' . e($service['description']) . '"></td>';
        $samplePreview = !empty($service['sample_image']) ? '<img class="sample-thumb" src="' . e($service['sample_image']) . '" alt="Current sample">' : '';
        $serviceRows .= '<td class="sample-cell">' . $samplePreview . '<input form="' . $formId . '" type="file" name="sample_image" accept="image/jpeg,image/png,image/webp" aria-label="Sample image for ' . e($service['name']) . '"><small class="sample-upload-status" aria-live="polite"></small></td>';
        $serviceRows .= '<td><input form="' . $formId . '" class="compact-input" type="number" name="duration_minutes" min="1" value="' . (int) $service['duration_minutes'] . '" required></td>';
        $serviceRows .= '<td><input form="' . $formId . '" class="compact-input" type="number" name="price" min="0" step="0.01" value="' . e((string) $service['price']) . '" required></td>';
        $serviceRows .= '<td><button class="btn small" form="' . $formId . '" type="submit">Save</button>';
        $serviceRows .= '<form class="inline-form" method="post" action="/admin/services">';
        $serviceRows .= '<input type="hidden" name="csrf" value="' . csrfToken() . '">';
        $serviceRows .= '<input type="hidden" name="action" value="set-status">';
        $serviceRows .= '<input type="hidden" name="service_id" value="' . (int) $service['id'] . '">';
        $serviceRows .= '<input type="hidden" name="active" value="' . ((int) $service['active'] === 1 ? '0' : '1') . '">';
        $buttonLabel = (int) $service['active'] === 1 ? 'Remove' : 'Restore';
        $buttonClass = (int) $service['active'] === 1 ? 'btn small danger-button' : 'btn small ghost';
        $confirm = (int) $service['active'] === 1 ? ' onclick="return confirm(\'Remove this service from new bookings?\')"' : '';
        $serviceRows .= '<button class="' . $buttonClass . '" type="submit"' . $confirm . '>' . $buttonLabel . '</button></form></td></tr>';
    }

    $addServiceForm = '<form class="service-form service-create" method="post" enctype="multipart/form-data" action="/admin/services">';
    $addServiceForm .= '<input type="hidden" name="csrf" value="' . csrfToken() . '">';
    $addServiceForm .= '<input type="hidden" name="action" value="add">';
    $addServiceForm .= '<input name="name" placeholder="Service name" required>';
    $addServiceForm .= '<input name="description" placeholder="Short description">';
    $addServiceForm .= '<div class="sample-upload-field"><input type="file" name="sample_image" accept="image/jpeg,image/png,image/webp" aria-label="Sample image"><small class="sample-upload-status" aria-live="polite"></small></div>';
    $addServiceForm .= '<input class="compact-input" type="number" name="duration_minutes" min="1" placeholder="Minutes" required>';
    $addServiceForm .= '<input class="compact-input" type="number" name="price" min="0" step="0.01" placeholder="Price" required>';
    $addServiceForm .= '<button class="btn small" type="submit">Add service</button></form>';

    $content = '<section class="section"><div class="actions dashboard-heading"><div><div class="eyebrow">Operations</div><h1>Good morning, ' . e($_SESSION['user']['name']) . '.</h1></div><a href="/logout">Sign out</a></div>';
    $content .= '<div class="kpis"><div class="card kpi"><span class="muted">Today appointments</span><strong>' . $appointmentCount->fetchColumn() . '</strong></div><div class="card kpi"><span class="muted">Waiting</span><strong>' . $waitingCount . '</strong></div><div class="card kpi"><span class="muted">Completed</span><strong>' . $completedCount . '</strong></div></div>';
    if (isset($_GET['notice']) && $_GET['notice'] === 'hours-saved') {
        $content .= '<div class="notice">Operating hours saved successfully.</div>';
    }
    $content .= '<section class="section operating-hours"><div class="card hours-manager">';
    $content .= '<div class="section-heading"><div><div class="eyebrow">Weekly schedule</div><h2>Operating hours</h2></div><p>Set recurring hours for every day of the week.</p></div>';
    $content .= '<form method="post" action="/admin/hours"><input type="hidden" name="csrf" value="' . csrfToken() . '">';
    $content .= '<div class="week-calendar">';
    $dayNames = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 0 => 'Sunday'];
    $monday = strtotime('monday this week');
    foreach ([1, 2, 3, 4, 5, 6, 0] as $weekday) {
        $offset = $weekday === 0 ? 6 : $weekday - 1;
        $dateLabel = date('M j', strtotime('+' . $offset . ' days', $monday));
        $row = $weeklyHours[$weekday];
        $isClosed = (int) $row['closed'] === 1;
        $opensAt = $isClosed ? '10:00' : substr((string) ($row['opens_at'] ?: '10:00'), 0, 5);
        $closesAt = $isClosed ? '20:00' : substr((string) ($row['closes_at'] ?: '20:00'), 0, 5);
        $content .= '<div class="day-slot' . ($isClosed ? ' is-closed' : '') . '">';
        $content .= '<div class="day-heading"><div><strong>' . $dayNames[$weekday] . '</strong><span>' . $dateLabel . '</span></div>';
        $content .= '<label class="closed-toggle"><input type="checkbox" name="closed[' . $weekday . ']" value="1"' . ($isClosed ? ' checked' : '') . ' onchange="const slot=this.closest(\'.day-slot\');slot.classList.toggle(\'is-closed\',this.checked);slot.querySelectorAll(\'.day-times input\').forEach(input=>input.disabled=this.checked)"><span>Closed</span></label></div>';
        $content .= '<div class="day-times"><label>Opens<input type="time" name="opens_at[' . $weekday . ']" value="' . e($opensAt) . '"' . ($isClosed ? ' disabled' : '') . '></label>';
        $content .= '<label>Closes<input type="time" name="closes_at[' . $weekday . ']" value="' . e($closesAt) . '"' . ($isClosed ? ' disabled' : '') . '></label></div>';
        $content .= '</div>';
    }
    $content .= '</div><div class="hours-actions"><button class="btn" type="submit">Save weekly hours</button></div></form></div></section>';
    $content .= '<section class="section"><div class="card"><h2>Upcoming appointments</h2><p class="muted">Appointments from today onward, including future bookings.</p><div class="table-scroll"><table><tr><th>Reference</th><th>Date</th><th>Guest</th><th>Service</th><th>Barber</th><th>Status</th><th>Action</th></tr>' . $appointmentRows . '</table></div></div></section>';
    $content .= '<section class="section"><div class="card"><h2>Live queue</h2><p class="muted">Refresh this board as the day moves.</p><div class="table-scroll"><table><tr><th>Ticket</th><th>Guest</th><th>Service</th><th>Status</th><th>Action</th></tr>' . $queueTableRows . '</table></div></div></section></section>';
    $content .= '<section class="section"><div class="card"><h2>Services & pricing</h2><p class="muted">Update prices or remove a service from future bookings. Existing bookings keep their history. Sample images are standardized to 800 × 500 pixels and may stretch to fit, but are never cropped.</p>' . $addServiceForm;
    $content .= '<div class="table-scroll"><table><tr><th>Name</th><th>Description</th><th>Sample image</th><th>Minutes</th><th>Price</th><th>Actions</th></tr>' . $serviceRows . '</table></div></div></section>';
    renderPage('Staff dashboard', $content);
}

http_response_code(404);
renderPage('Not found', '<section class="section"><h1>That page is not here.</h1><a class="btn" href="/">Return home</a></section>');
