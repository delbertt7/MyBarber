<?php

declare(strict_types=1);

use BarberQueue\Notification\NotificationService;
use BarberQueue\Notification\SubscriptionService;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    echo "PASS: {$message}\n";
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec((string) file_get_contents($root . '/database/schema.sql'));
foreach (NotificationService::defaults() as $key => $value) {
    NotificationService::setSetting($db, $key, $value);
}
$db->exec("INSERT INTO branches (name) VALUES ('Test branch')");
$branchId = (int) $db->lastInsertId();
$db->exec("INSERT INTO services (name, duration_minutes, price) VALUES ('Test cut', 45, 350)");
$serviceId = (int) $db->lastInsertId();
$token = bin2hex(random_bytes(32));
$date = (new DateTimeImmutable('+1 day'))->format('Y-m-d');
$db->prepare('INSERT INTO appointments (public_reference, manage_token_hash, branch_id, customer_name, phone, service_id, appointment_date, starts_at, ends_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([strtoupper(bin2hex(random_bytes(6))), hash('sha256', $token), $branchId, 'Test Customer', '000000', $serviceId, $date, '15:00', '15:45', date('Y-m-d H:i:s')]);
$appointmentId = (int) $db->lastInsertId();
$owner = SubscriptionService::findOwner($db, $token);
expect($owner !== null && $owner['id'] === $appointmentId, 'unpredictable management token resolves its own appointment');
expect(SubscriptionService::findOwner($db, bin2hex(random_bytes(32))) === null, 'unrelated management token cannot access the appointment');
expect(!NotificationService::isAllowedPushEndpoint('https://127.0.0.1/private'), 'private push endpoints are rejected');
expect(NotificationService::retryStatus(4) === 'retry' && NotificationService::retryStatus(5) === 'failed', 'retry attempts stop after the configured maximum');
expect(NotificationService::retryDelaySeconds(1) === 60 && NotificationService::retryDelaySeconds(4) === 480, 'temporary failures use exponential backoff');

$temporaryStorage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'barberqueue-test-' . bin2hex(random_bytes(8));
mkdir($temporaryStorage, 0700, true);
$key = NotificationService::encryptionKey($temporaryStorage);
$plaintext = 'sensitive-subscription-value';
expect(NotificationService::decrypt(NotificationService::encrypt($plaintext, $key), $key) === $plaintext, 'subscription secrets encrypt and decrypt with authenticated encryption');

$encodeKey = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
$firstEndpoint = 'https://fcm.googleapis.com/fcm/send/test-device-one';
$firstSubscription = ['endpoint' => $firstEndpoint, 'keys' => ['p256dh' => $encodeKey(str_repeat("\x01", 65)), 'auth' => $encodeKey(str_repeat("\x02", 16))]];
$firstId = SubscriptionService::save($db, $temporaryStorage, $owner, $firstSubscription, 'Test browser', 'Test User-Agent');
$duplicateId = SubscriptionService::save($db, $temporaryStorage, $owner, $firstSubscription, 'Test browser', 'Test User-Agent');
expect($firstId === $duplicateId, 're-subscribing the same browser endpoint does not create a duplicate');
$secondSubscription = $firstSubscription;
$secondSubscription['endpoint'] = 'https://fcm.googleapis.com/fcm/send/test-device-two';
$secondId = SubscriptionService::save($db, $temporaryStorage, $owner, $secondSubscription, 'Second browser', 'Test User-Agent');
$count = (int) $db->query("SELECT COUNT(*) FROM push_subscriptions WHERE appointment_id = {$appointmentId} AND status = 'active'")->fetchColumn();
expect($count === 2 && $firstId !== $secondId, 'one booking supports subscriptions on multiple devices');
$storedEndpoint = (string) $db->query('SELECT endpoint_ciphertext FROM push_subscriptions WHERE id = ' . $firstId)->fetchColumn();
expect($storedEndpoint !== $firstEndpoint && NotificationService::decrypt($storedEndpoint, $key) === $firstEndpoint, 'push endpoints are encrypted at rest');
$preference = $db->query('SELECT web_push_enabled FROM notification_preferences WHERE appointment_id = ' . $appointmentId)->fetchColumn();
expect((int) $preference === 1, 'successful subscription records notification consent');

SubscriptionService::revoke($db, $owner, $firstEndpoint);
$countAfterOneRevoke = (int) $db->query("SELECT COUNT(*) FROM push_subscriptions WHERE appointment_id = {$appointmentId} AND status = 'active'")->fetchColumn();
expect($countAfterOneRevoke === 1, 'revoking one endpoint preserves another device subscription');
SubscriptionService::revoke($db, $owner, $secondSubscription['endpoint']);
$preferenceAfterRevoke = $db->query('SELECT web_push_enabled FROM notification_preferences WHERE appointment_id = ' . $appointmentId)->fetchColumn();
expect((int) $preferenceAfterRevoke === 0, 'revoking the last endpoint disables the booking preference');

NotificationService::rescheduleAppointment($db, $appointmentId);
$reminders = $db->prepare("SELECT COUNT(*) FROM push_notification_logs WHERE appointment_id = ? AND notification_type = 'appointment_reminder' AND delivery_status = 'pending'");
$reminders->execute([$appointmentId]);
expect((int) $reminders->fetchColumn() === 2, 'one-hour and fifteen-minute reminders are scheduled for a future appointment');
NotificationService::rescheduleAppointment($db, $appointmentId);
$reminders->execute([$appointmentId]);
expect((int) $reminders->fetchColumn() === 2, 'rescheduling is idempotent and replaces pending reminders');

$firstEnqueue = NotificationService::queue($db, 'test', 'Test', 'Test', 'test:idempotency-key');
$secondEnqueue = NotificationService::queue($db, 'test', 'Test', 'Test', 'test:idempotency-key');
expect($firstEnqueue && !$secondEnqueue, 'idempotency keys prevent duplicate notification jobs');
NotificationService::setSetting($db, 'push_event_appointment_reminder', '0');
NotificationService::rescheduleAppointment($db, $appointmentId);
$disabledReminders = $db->prepare("SELECT COUNT(*) FROM push_notification_logs WHERE appointment_id = ? AND notification_type = 'appointment_reminder' AND delivery_status = 'pending'");
$disabledReminders->execute([$appointmentId]);
expect((int) $disabledReminders->fetchColumn() === 0, 'disabled notification events are not newly scheduled');

@unlink($temporaryStorage . DIRECTORY_SEPARATOR . 'push-encryption.key');
@rmdir($temporaryStorage);
echo "Notification service checks completed.\n";
