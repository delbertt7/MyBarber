<?php

declare(strict_types=1);

use BarberQueue\Notification\NotificationService;
use BarberQueue\Notification\SubscriptionService;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

$bootstrap = require dirname(__DIR__) . '/src/bootstrap.php';
$db = $bootstrap['db'];
$storage = $bootstrap['storage'];

if (!class_exists(WebPush::class)) {
    fwrite(STDERR, "Composer dependencies are missing. Run composer install first.\n");
    exit(1);
}

$vapidPublic = getenv('VAPID_PUBLIC_KEY') ?: '';
$vapidPrivate = getenv('VAPID_PRIVATE_KEY') ?: '';
$vapidSubject = getenv('VAPID_SUBJECT') ?: '';
if (NotificationService::setting($db, 'web_push_enabled', '0') !== '1' || $vapidPublic === '' || $vapidPrivate === '' || $vapidSubject === '') {
    NotificationService::setSetting($db, 'push_worker_last_run', date('Y-m-d H:i:s') . ' (Web Push disabled or VAPID missing)');
    fwrite(STDOUT, "Web Push is disabled or VAPID is not configured; no notifications were processed.\n");
    exit(0);
}

$now = date('Y-m-d H:i:s');
NotificationService::setSetting($db, 'push_worker_last_run', $now);
$db->prepare('DELETE FROM notification_rate_limits WHERE window_start < ?')->execute([time() - 604800]);
$webPush = new WebPush(
    ['VAPID' => ['subject' => $vapidSubject, 'publicKey' => $vapidPublic, 'privateKey' => $vapidPrivate]],
    ['TTL' => 3600, 'urgency' => 'normal', 'contentType' => 'application/json']
);
$webPush->setReuseVAPIDHeaders(true);
$encryptionKey = NotificationService::encryptionKey($storage);
$processed = 0;

function finalizeTerminalOwnerSubscriptions(PDO $db, array $log): void
{
    if ($log['notification_type'] === 'appointment_cancelled' && $log['appointment_id'] !== null) {
        $column = 'appointment_id';
        $ownerId = (int) $log['appointment_id'];
        $type = 'appointment';
    } elseif ($log['notification_type'] === 'queue_cancelled' && $log['queue_id'] !== null) {
        $column = 'queue_id';
        $ownerId = (int) $log['queue_id'];
        $type = 'queue';
    } else {
        return;
    }
    $query = $db->prepare("SELECT COUNT(*) FROM push_notification_logs WHERE {$column} = ? AND notification_type = ? AND delivery_status IN ('pending','retry','processing')");
    $query->execute([$ownerId, $log['notification_type']]);
    if ((int) $query->fetchColumn() === 0) {
        SubscriptionService::deactivateOwner($db, $type, $ownerId);
    }
}

$candidateQuery = $db->prepare(
    "SELECT id FROM push_notification_logs
     WHERE scheduled_at <= ?
       AND (delivery_status IN ('pending','retry') OR (delivery_status = 'processing' AND locked_at < ?))
     ORDER BY scheduled_at, id LIMIT 50"
);
$candidateQuery->execute([$now, date('Y-m-d H:i:s', time() - 300)]);
$candidateIds = $candidateQuery->fetchAll(PDO::FETCH_COLUMN);

foreach ($candidateIds as $candidateId) {
    $claimedAt = date('Y-m-d H:i:s');
    $claim = $db->prepare(
        "UPDATE push_notification_logs
         SET delivery_status = 'processing', locked_at = ?, attempts = attempts + 1, updated_at = ?
         WHERE id = ? AND scheduled_at <= ?
           AND (delivery_status IN ('pending','retry') OR (delivery_status = 'processing' AND locked_at < ?))"
    );
    $claim->execute([$claimedAt, $claimedAt, $candidateId, $claimedAt, date('Y-m-d H:i:s', time() - 300)]);
    if ($claim->rowCount() !== 1) {
        continue;
    }

    $logQuery = $db->prepare('SELECT * FROM push_notification_logs WHERE id = ?');
    $logQuery->execute([$candidateId]);
    $log = $logQuery->fetch(PDO::FETCH_ASSOC);
    if (!$log) {
        continue;
    }

    if ($log['appointment_id'] !== null) {
        $recordQuery = $db->prepare('SELECT status, public_reference, appointment_date, starts_at FROM appointments WHERE id = ?');
        $recordQuery->execute([$log['appointment_id']]);
        $record = $recordQuery->fetch(PDO::FETCH_ASSOC);
        $terminalAppointment = in_array($record['status'] ?? '', ['cancelled', 'completed', 'no_show'], true);
        $appointmentStart = $record
            ? new DateTimeImmutable($record['appointment_date'] . ' ' . substr((string) $record['starts_at'], 0, 5), new DateTimeZone(getenv('APP_TIMEZONE') ?: 'Asia/Manila'))
            : null;
        if (!$record || ($terminalAppointment && $log['notification_type'] !== 'appointment_cancelled') || (str_contains($log['notification_type'], 'reminder') && $appointmentStart <= new DateTimeImmutable('now', new DateTimeZone(getenv('APP_TIMEZONE') ?: 'Asia/Manila')))) {
            $db->prepare("UPDATE push_notification_logs SET delivery_status = 'cancelled', locked_at = NULL, updated_at = ? WHERE id = ?")
                ->execute([date('Y-m-d H:i:s'), $candidateId]);
            continue;
        }
        $statusUrl = '/appointment/' . rawurlencode($record['public_reference']);
        $ownerColumn = 'appointment_id';
        $ownerId = (int) $log['appointment_id'];
    } elseif ($log['queue_id'] !== null) {
        $recordQuery = $db->prepare('SELECT status, public_reference FROM queue_entries WHERE id = ?');
        $recordQuery->execute([$log['queue_id']]);
        $record = $recordQuery->fetch(PDO::FETCH_ASSOC);
        $queuePositionEvent = in_array($log['notification_type'], ['queue_registered', 'queue_two_ahead', 'queue_next'], true);
        $staleQueueEvent = $queuePositionEvent && ($record['status'] ?? '') !== 'waiting';
        $notReadyEvent = $log['notification_type'] === 'queue_barber_ready' && !in_array($record['status'] ?? '', ['called', 'in_service'], true);
        if (!$record || (in_array($record['status'], ['completed', 'cancelled', 'no_show'], true) && $log['notification_type'] !== 'queue_cancelled') || $staleQueueEvent || $notReadyEvent) {
            $db->prepare("UPDATE push_notification_logs SET delivery_status = 'cancelled', locked_at = NULL, updated_at = ? WHERE id = ?")
                ->execute([date('Y-m-d H:i:s'), $candidateId]);
            continue;
        }
        $statusUrl = '/queue/' . rawurlencode($record['public_reference']);
        $ownerColumn = 'queue_id';
        $ownerId = (int) $log['queue_id'];
    } else {
        $statusUrl = '/';
        $ownerColumn = null;
        $ownerId = null;
    }

    if ($log['subscription_id'] !== null) {
        $subscriptionsQuery = $db->prepare(
            "SELECT s.* FROM push_subscriptions s
             JOIN notification_preferences p
               ON (p.appointment_id = s.appointment_id OR p.queue_id = s.queue_id)
              AND p.web_push_enabled = 1
             WHERE s.id = ? AND s.status = 'active'"
        );
        $subscriptionsQuery->execute([$log['subscription_id']]);
    } elseif ($ownerColumn !== null) {
        $subscriptionsQuery = $db->prepare(
            "SELECT s.* FROM push_subscriptions s
             JOIN notification_preferences p ON p.{$ownerColumn} = s.{$ownerColumn} AND p.web_push_enabled = 1
             WHERE s.{$ownerColumn} = ? AND s.status = 'active'"
        );
        $subscriptionsQuery->execute([$ownerId]);
    } else {
        $subscriptionsQuery = $db->query(
            "SELECT s.* FROM push_subscriptions s
             JOIN notification_preferences p
               ON (p.appointment_id = s.appointment_id OR p.queue_id = s.queue_id)
              AND p.web_push_enabled = 1
             WHERE s.status = 'active'"
        );
    }
    $subscriptions = $subscriptionsQuery->fetchAll(PDO::FETCH_ASSOC);
    if (!$subscriptions) {
        $db->prepare("UPDATE push_notification_logs SET delivery_status = 'skipped', error_message = ?, locked_at = NULL, updated_at = ? WHERE id = ?")
            ->execute(['No active opted-in subscription.', date('Y-m-d H:i:s'), $candidateId]);
        finalizeTerminalOwnerSubscriptions($db, $log);
        continue;
    }

    $payload = json_encode([
        'title' => $log['title'],
        'message' => $log['message'],
        'url' => $statusUrl,
        'tag' => 'bq-' . substr(hash('sha256', $log['idempotency_key']), 0, 32),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $endpointToSubscription = [];
    $hadConstructionError = false;
    foreach ($subscriptions as $subscriptionRow) {
        try {
            $endpoint = NotificationService::decrypt($subscriptionRow['endpoint_ciphertext'], $encryptionKey);
            if (!NotificationService::isAllowedPushEndpoint($endpoint)) {
                $db->prepare("UPDATE push_subscriptions SET status = 'expired', updated_at = ? WHERE id = ?")
                    ->execute([date('Y-m-d H:i:s'), $subscriptionRow['id']]);
                continue;
            }
            $endpointToSubscription[hash('sha256', $endpoint)] = $subscriptionRow;
            $webPush->queueNotification(
                Subscription::create([
                    'endpoint' => $endpoint,
                    'keys' => [
                        'p256dh' => NotificationService::decrypt($subscriptionRow['p256dh_ciphertext'], $encryptionKey),
                        'auth' => NotificationService::decrypt($subscriptionRow['auth_ciphertext'], $encryptionKey),
                    ],
                ]),
                $payload
            );
        } catch (Throwable $error) {
            $hadConstructionError = true;
            $temporaryFailures[] = (int) $subscriptionRow['id'];
            error_log('Push subscription could not be prepared; subscription id ' . (int) $subscriptionRow['id']);
        }
    }

    $sentCount = 0;
    $temporaryFailures = [];
    try {
        foreach ($webPush->flush() as $report) {
            $endpoint = $report->getEndpoint();
            $subscriptionRow = $endpointToSubscription[hash('sha256', $endpoint)] ?? null;
            if (!$subscriptionRow) {
                continue;
            }
            if ($report->isSuccess()) {
                $sentCount++;
                $db->prepare('UPDATE push_subscriptions SET last_used_at = ?, updated_at = ? WHERE id = ?')
                    ->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $subscriptionRow['id']]);
            } elseif ($report->isSubscriptionExpired()) {
                $db->prepare("UPDATE push_subscriptions SET status = 'expired', updated_at = ? WHERE id = ?")
                    ->execute([date('Y-m-d H:i:s'), $subscriptionRow['id']]);
            } else {
                $temporaryFailures[] = (int) $subscriptionRow['id'];
            }
        }
    } catch (Throwable $error) {
        error_log('Web Push batch failed: ' . get_class($error));
        $temporaryFailures = array_values(array_unique(array_merge($temporaryFailures, array_map(static fn(array $row): int => (int) $row['id'], $subscriptions))));
    }

    $updatedAt = date('Y-m-d H:i:s');
    if ($sentCount > 0) {
        $db->prepare("UPDATE push_notification_logs SET delivery_status = 'sent', sent_at = ?, locked_at = NULL, error_message = ?, updated_at = ? WHERE id = ?")
            ->execute([$updatedAt, $temporaryFailures ? 'Some devices will be retried.' : null, $updatedAt, $candidateId]);
        foreach (array_unique($temporaryFailures) as $failedSubscriptionId) {
            $targetQuery = $db->prepare('SELECT endpoint_ciphertext FROM push_subscriptions WHERE id = ?');
            $targetQuery->execute([$failedSubscriptionId]);
            if (!$targetQuery->fetchColumn()) continue;
            $suffix = ':retry-device:' . $failedSubscriptionId;
            $check = $db->prepare('SELECT id FROM push_notification_logs WHERE idempotency_key = ?');
            $retryKey = $log['idempotency_key'] . $suffix;
            $check->execute([$retryKey]);
            if (!$check->fetchColumn()) {
                $db->prepare('INSERT INTO push_notification_logs (appointment_id, queue_id, subscription_id, notification_type, title, message, delivery_status, attempts, scheduled_at, idempotency_key, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)')
                    ->execute([$log['appointment_id'], $log['queue_id'], $failedSubscriptionId, $log['notification_type'], $log['title'], $log['message'], 'retry', date('Y-m-d H:i:s', time() + 120), $retryKey, $updatedAt, $updatedAt]);
            }
        }
    } elseif ($temporaryFailures || $hadConstructionError) {
        $attempts = (int) $log['attempts'];
        $status = NotificationService::retryStatus($attempts);
        $delaySeconds = NotificationService::retryDelaySeconds($attempts);
        $db->prepare('UPDATE push_notification_logs SET delivery_status = ?, scheduled_at = ?, error_message = ?, locked_at = NULL, updated_at = ? WHERE id = ?')
            ->execute([$status, date('Y-m-d H:i:s', time() + $delaySeconds), 'Temporary push delivery failure.', $updatedAt, $candidateId]);
    } else {
        $db->prepare("UPDATE push_notification_logs SET delivery_status = 'failed', error_message = ?, locked_at = NULL, updated_at = ? WHERE id = ?")
            ->execute(['Push delivery failed.', $updatedAt, $candidateId]);
    }
    finalizeTerminalOwnerSubscriptions($db, $log);
    $processed++;
}

NotificationService::setSetting($db, 'push_worker_last_run', date('Y-m-d H:i:s'));
fwrite(STDOUT, 'Processed ' . $processed . ' notification job(s).' . PHP_EOL);
