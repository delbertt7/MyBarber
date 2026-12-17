<?php

declare(strict_types=1);

namespace BarberQueue\Notification;

use PDO;
use PDOException;
use RuntimeException;

final class NotificationService
{
    public static function isAllowedPushEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
            return false;
        }
        $host = strtolower(rtrim($parts['host'], '.'));
        return $host === 'fcm.googleapis.com'
            || str_ends_with($host, '.fcm.googleapis.com')
            || $host === 'updates.push.services.mozilla.com'
            || str_ends_with($host, '.push.services.mozilla.com')
            || $host === 'web.push.apple.com'
            || str_ends_with($host, '.notify.windows.com');
    }

    public static function defaults(): array
    {
        return [
            'web_push_enabled' => '0',
            'push_event_appointment_confirmed' => '1',
            'push_event_appointment_rescheduled' => '1',
            'push_event_appointment_cancelled' => '1',
            'push_event_appointment_reminder' => '1',
            'push_event_queue_registered' => '1',
            'push_event_queue_two_ahead' => '1',
            'push_event_queue_next' => '1',
            'push_event_queue_barber_ready' => '1',
            'push_event_queue_cancelled' => '1',
            'push_event_queue_delayed' => '1',
            'push_reminder_first_minutes' => '60',
            'push_reminder_second_minutes' => '15',
            'sms_fallback_enabled' => '0',
        ];
    }

    public static function setting(PDO $db, string $key, string $default = ''): string
    {
        $query = $db->prepare('SELECT value FROM settings WHERE `key` = ?');
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $query = $db->prepare('SELECT value FROM settings WHERE "key" = ?');
        }
        $query->execute([$key]);
        $value = $query->fetchColumn();
        return $value === false ? $default : (string) $value;
    }

    public static function setSetting(PDO $db, string $key, string $value): void
    {
        $exists = $db->prepare('SELECT 1 FROM settings WHERE ' . ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`key`' : '"key"') . ' = ?');
        $exists->execute([$key]);
        if ($exists->fetchColumn()) {
            $statement = $db->prepare('UPDATE settings SET value = ? WHERE ' . ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`key`' : '"key"') . ' = ?');
            $statement->execute([$value, $key]);
            return;
        }
        $statement = $db->prepare('INSERT INTO settings (' . ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`key`' : '"key"') . ', value) VALUES (?, ?)');
        $statement->execute([$key, $value]);
    }

    public static function encryptionKey(string $storagePath): string
    {
        $configured = getenv('PUSH_ENCRYPTION_KEY') ?: getenv('APP_SECRET');
        if ($configured !== false && $configured !== '') {
            $decoded = base64_decode($configured, true);
            $material = $decoded !== false && strlen($decoded) >= 32 ? $decoded : $configured;
            return hash_hkdf('sha256', $material, 32, 'barberqueue-push-at-rest');
        }

        $keyPath = rtrim($storagePath, '/\\') . DIRECTORY_SEPARATOR . 'push-encryption.key';
        if (!is_file($keyPath)) {
            $secret = random_bytes(32);
            if (file_put_contents($keyPath, base64_encode($secret), LOCK_EX) === false) {
                throw new RuntimeException('Could not create the local push encryption key.');
            }
        }
        $stored = base64_decode((string) file_get_contents($keyPath), true);
        if ($stored === false || strlen($stored) !== 32) {
            throw new RuntimeException('The local push encryption key is invalid.');
        }
        return hash_hkdf('sha256', $stored, 32, 'barberqueue-push-at-rest');
    }

    public static function encrypt(string $plaintext, string $key): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($ciphertext === false) {
            throw new RuntimeException('Could not encrypt a push subscription value.');
        }
        return base64_encode($nonce . $tag . $ciphertext);
    }

    public static function decrypt(string $encoded, string $key): string
    {
        $payload = base64_decode($encoded, true);
        if ($payload === false || strlen($payload) < 28) {
            throw new RuntimeException('An encrypted push subscription value is invalid.');
        }
        $plaintext = openssl_decrypt(substr($payload, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($payload, 0, 12), substr($payload, 12, 16));
        if ($plaintext === false) {
            throw new RuntimeException('A push subscription cannot be decrypted with the configured key.');
        }
        return $plaintext;
    }

    public static function retryDelaySeconds(int $attempt): int
    {
        return min(3600, 60 * (2 ** max(0, min(10, $attempt - 1))));
    }

    public static function retryStatus(int $attempt): string
    {
        return $attempt >= 5 ? 'failed' : 'retry';
    }

    public static function queue(
        PDO $db,
        string $type,
        string $title,
        string $message,
        string $idempotencyKey,
        ?int $appointmentId = null,
        ?int $queueId = null,
        ?int $subscriptionId = null,
        ?string $scheduledAt = null
    ): bool {
        if ($type !== 'test' && self::setting($db, 'push_event_' . $type, '1') !== '1') {
            return false;
        }
        $now = date('Y-m-d H:i:s');
        try {
            $statement = $db->prepare(
                'INSERT INTO push_notification_logs
                 (appointment_id, queue_id, subscription_id, notification_type, title, message, delivery_status, attempts, scheduled_at, idempotency_key, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)'
            );
            $statement->execute([$appointmentId, $queueId, $subscriptionId, $type, $title, $message, 'pending', $scheduledAt ?? $now, $idempotencyKey, $now, $now]);
            return true;
        } catch (PDOException $error) {
            $check = $db->prepare('SELECT 1 FROM push_notification_logs WHERE idempotency_key = ?');
            $check->execute([$idempotencyKey]);
            if ($check->fetchColumn()) {
                return false;
            }
            throw $error;
        }
    }

    public static function rescheduleAppointment(PDO $db, int $appointmentId): void
    {
        $query = $db->prepare('SELECT appointment_date, starts_at, status FROM appointments WHERE id = ?');
        $query->execute([$appointmentId]);
        $appointment = $query->fetch(PDO::FETCH_ASSOC);
        if (!$appointment || !in_array($appointment['status'], ['confirmed', 'pending'], true)) {
            $db->prepare("UPDATE push_notification_logs SET delivery_status = 'cancelled', updated_at = ? WHERE appointment_id = ? AND (notification_type = 'appointment_reminder' OR notification_type LIKE 'appointment_reminder_%') AND delivery_status IN ('pending','retry','processing')")
                ->execute([date('Y-m-d H:i:s'), $appointmentId]);
            return;
        }
        if (self::setting($db, 'push_event_appointment_reminder', '1') !== '1') {
            $db->prepare("UPDATE push_notification_logs SET delivery_status = 'cancelled', updated_at = ? WHERE appointment_id = ? AND (notification_type = 'appointment_reminder' OR notification_type LIKE 'appointment_reminder_%') AND delivery_status IN ('pending','retry','processing')")
                ->execute([date('Y-m-d H:i:s'), $appointmentId]);
            return;
        }

        $timezone = new \DateTimeZone(getenv('APP_TIMEZONE') ?: 'Asia/Manila');
        $start = new \DateTimeImmutable($appointment['appointment_date'] . ' ' . substr((string) $appointment['starts_at'], 0, 5), $timezone);
        $now = new \DateTimeImmutable('now', $timezone);
        $desiredKeys = [];
        foreach (['first' => 60, 'second' => 15] as $label => $fallback) {
            $minutes = max(1, min(1440, (int) self::setting($db, 'push_reminder_' . $label . '_minutes', (string) $fallback)));
            $due = $start->modify('-' . $minutes . ' minutes');
            if ($due <= $now) {
                continue;
            }
            $idempotencyKey = 'appointment:' . $appointmentId . ':reminder:' . $minutes . ':' . $start->format('YmdHi');
            $desiredKeys[] = $idempotencyKey;
            $existing = $db->prepare('SELECT id, delivery_status FROM push_notification_logs WHERE idempotency_key = ?');
            $existing->execute([$idempotencyKey]);
            $existingJob = $existing->fetch(PDO::FETCH_ASSOC);
            if ($existingJob && $existingJob['delivery_status'] === 'cancelled') {
                $db->prepare("UPDATE push_notification_logs SET delivery_status = 'pending', attempts = 0, scheduled_at = ?, sent_at = NULL, error_message = NULL, updated_at = ? WHERE id = ?")
                    ->execute([$due->format('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $existingJob['id']]);
            } elseif (!$existingJob) {
                self::queue(
                    $db,
                    'appointment_reminder',
                    'Appointment reminder',
                    'Your appointment is approaching. Please arrive 5–10 minutes early.',
                    $idempotencyKey,
                    $appointmentId,
                    null,
                    null,
                    $due->format('Y-m-d H:i:s')
                );
            }
        }

        $pendingQuery = $db->prepare("SELECT id, idempotency_key FROM push_notification_logs WHERE appointment_id = ? AND (notification_type = 'appointment_reminder' OR notification_type LIKE 'appointment_reminder_%') AND delivery_status IN ('pending','retry','processing')");
        $pendingQuery->execute([$appointmentId]);
        foreach ($pendingQuery->fetchAll(PDO::FETCH_ASSOC) as $pending) {
            if (!in_array($pending['idempotency_key'], $desiredKeys, true)) {
                $db->prepare("UPDATE push_notification_logs SET delivery_status = 'cancelled', updated_at = ? WHERE id = ?")
                    ->execute([date('Y-m-d H:i:s'), $pending['id']]);
            }
        }
    }
}
