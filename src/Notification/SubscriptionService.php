<?php

declare(strict_types=1);

namespace BarberQueue\Notification;

use InvalidArgumentException;
use PDO;

final class SubscriptionService
{
    public static function findOwner(PDO $db, string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
            return null;
        }
        $tokenHash = hash('sha256', strtolower($token));
        foreach ([['appointment', 'appointments', 'appointment_id'], ['queue', 'queue_entries', 'queue_id']] as [$type, $table, $foreignKey]) {
            $query = $db->prepare("SELECT id FROM {$table} WHERE manage_token_hash = ? LIMIT 1");
            $query->execute([$tokenHash]);
            $recordId = $query->fetchColumn();
            if ($recordId !== false) {
                return ['type' => $type, 'table' => $table, 'foreign_key' => $foreignKey, 'id' => (int) $recordId, 'scope_hash' => $tokenHash];
            }
        }
        return null;
    }

    public static function save(PDO $db, string $storagePath, array $owner, array $subscription, string $deviceLabel, string $browserInfo): int
    {
        $endpoint = trim((string) ($subscription['endpoint'] ?? ''));
        $keys = $subscription['keys'] ?? [];
        if (strlen($endpoint) > 2048 || !NotificationService::isAllowedPushEndpoint($endpoint)) {
            throw new InvalidArgumentException('The browser returned an invalid push endpoint.');
        }
        $publicKey = (string) ($keys['p256dh'] ?? '');
        $authToken = (string) ($keys['auth'] ?? '');
        $decodeKey = static function (string $value): string|false {
            return base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        };
        $decodedPublicKey = $decodeKey($publicKey);
        $decodedAuthToken = $decodeKey($authToken);
        if ($decodedPublicKey === false || strlen($decodedPublicKey) !== 65 || $decodedAuthToken === false || strlen($decodedAuthToken) < 16) {
            throw new InvalidArgumentException('The browser returned invalid encryption keys.');
        }

        $encryptionKey = NotificationService::encryptionKey($storagePath);
        $scopeHash = $owner['scope_hash'];
        $subscriptionHash = hash('sha256', $endpoint);
        $query = $db->prepare('SELECT id FROM push_subscriptions WHERE scope_hash = ? AND subscription_hash = ?');
        $query->execute([$scopeHash, $subscriptionHash]);
        $existingId = $query->fetchColumn();
        $values = [
            NotificationService::encrypt($endpoint, $encryptionKey),
            NotificationService::encrypt($publicKey, $encryptionKey),
            NotificationService::encrypt($authToken, $encryptionKey),
            substr($deviceLabel, 0, 120),
            substr($browserInfo, 0, 255),
            date('Y-m-d H:i:s'),
        ];
        if ($existingId) {
            $db->prepare("UPDATE push_subscriptions SET endpoint_ciphertext = ?, p256dh_ciphertext = ?, auth_ciphertext = ?, device_label = ?, browser_info = ?, status = 'active', updated_at = ? WHERE id = ?")
                ->execute([...$values, $existingId]);
            $subscriptionId = (int) $existingId;
        } else {
            $db->prepare('INSERT INTO push_subscriptions (appointment_id, queue_id, endpoint_ciphertext, p256dh_ciphertext, auth_ciphertext, scope_hash, subscription_hash, device_label, browser_info, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([
                    $owner['type'] === 'appointment' ? $owner['id'] : null,
                    $owner['type'] === 'queue' ? $owner['id'] : null,
                    $values[0], $values[1], $values[2], $scopeHash, $subscriptionHash, $values[3], $values[4], 'active', date('Y-m-d H:i:s'), date('Y-m-d H:i:s'),
                ]);
            $subscriptionId = (int) $db->lastInsertId();
        }

        self::enablePreference($db, $owner);
        if ($owner['type'] === 'appointment') {
            NotificationService::queue($db, 'appointment_confirmed', 'Appointment confirmed', 'Your BarberQueue appointment is confirmed.', 'appointment:' . $owner['id'] . ':confirmed:subscription:' . $subscriptionId, $owner['id'], null, $subscriptionId);
            NotificationService::rescheduleAppointment($db, $owner['id']);
        } else {
            NotificationService::queue($db, 'queue_registered', 'You are in the queue', 'Your walk-in place is saved. We will let you know when it is your turn.', 'queue:' . $owner['id'] . ':registered:subscription:' . $subscriptionId, null, $owner['id'], $subscriptionId);
        }
        return $subscriptionId;
    }

    public static function revoke(PDO $db, array $owner, string $endpoint): void
    {
        if ($endpoint !== '') {
            $db->prepare("UPDATE push_subscriptions SET status = 'revoked', updated_at = ? WHERE scope_hash = ? AND subscription_hash = ?")
                ->execute([date('Y-m-d H:i:s'), $owner['scope_hash'], hash('sha256', $endpoint)]);
        }
        $activeQuery = $db->prepare("SELECT COUNT(*) FROM push_subscriptions WHERE scope_hash = ? AND status = 'active'");
        $activeQuery->execute([$owner['scope_hash']]);
        if ((int) $activeQuery->fetchColumn() === 0) {
            $column = $owner['foreign_key'];
            $db->prepare("UPDATE notification_preferences SET web_push_enabled = 0, updated_at = ? WHERE {$column} = ?")
                ->execute([date('Y-m-d H:i:s'), $owner['id']]);
        }
    }

    public static function deactivateOwner(PDO $db, string $type, int $ownerId): void
    {
        if (!in_array($type, ['appointment', 'queue'], true)) {
            return;
        }
        $column = $type === 'appointment' ? 'appointment_id' : 'queue_id';
        $db->prepare("UPDATE push_subscriptions SET status = 'revoked', updated_at = ? WHERE {$column} = ? AND status = 'active'")
            ->execute([date('Y-m-d H:i:s'), $ownerId]);
        $db->prepare("UPDATE notification_preferences SET web_push_enabled = 0, updated_at = ? WHERE {$column} = ?")
            ->execute([date('Y-m-d H:i:s'), $ownerId]);
    }

    private static function enablePreference(PDO $db, array $owner): void
    {
        $column = $owner['foreign_key'];
        $query = $db->prepare("SELECT id FROM notification_preferences WHERE {$column} = ?");
        $query->execute([$owner['id']]);
        if ($query->fetchColumn()) {
            $db->prepare("UPDATE notification_preferences SET web_push_enabled = 1, consent_timestamp = ?, updated_at = ? WHERE {$column} = ?")
                ->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $owner['id']]);
        } else {
            $db->prepare("INSERT INTO notification_preferences ({$column}, web_push_enabled, sms_enabled, consent_timestamp, created_at, updated_at) VALUES (?, 1, 0, ?, ?, ?)")
                ->execute([$owner['id'], date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        }
    }
}
