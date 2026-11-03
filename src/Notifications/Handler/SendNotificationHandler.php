<?php

declare(strict_types=1);
namespace App\Notifications\Handler;

use App\Notifications\Channel\NotificationChannelInterface;
use App\Notifications\Message\SendNotification;
use App\Notifications\Service\TelegramConfiguration;
use App\Notifications\Service\TelegramSubscriptions;
use App\Notifications\Service\TechnicalDigest;
use App\Notifications\Value\TelegramFailure;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final class SendNotificationHandler
{
    public function __construct(private Connection $db, private TelegramConfiguration $config, private TelegramSubscriptions $subscriptions, private TechnicalDigest $digest, private NotificationChannelInterface $channel) {}
    public function __invoke(SendNotification $message): void
    {
        $workspace = $this->db->fetchOne('SELECT workspace_id FROM notification_deliveries WHERE id = :id', ['id' => $message->deliveryId]);
        if (!$workspace) { return; }
        try { $this->subscriptions->locked((int) $workspace, fn () => $this->send($message->deliveryId)); }
        catch (UnrecoverableMessageHandlingException $error) { throw $error; }
        catch (\Throwable) {
            // An upstream URL contains the bot token; never retain the original exception.
            $this->db->executeStatement("UPDATE notification_deliveries SET state = CASE WHEN state = 'sending' THEN 'uncertain' ELSE 'failed' END, last_error = 'internal_failure', lease_until = NULL WHERE id = :id AND state IN ('dispatched','sending')", ['id' => $message->deliveryId]);
            throw new UnrecoverableMessageHandlingException('Telegram: internal_failure');
        }
    }
    private function send(int $id): void
    {
        $row = $this->db->fetchAssociative('SELECT d.*, u.active FROM notification_deliveries d JOIN workspaces w ON w.id = d.workspace_id JOIN users u ON u.id = w.owner_id WHERE d.id = :id', ['id' => $id]);
        if (!$row || $row['state'] !== 'dispatched') { return; }
        $subscription = $this->db->fetchAssociative('SELECT * FROM telegram_subscriptions WHERE workspace_id = :workspace', ['workspace' => $row['workspace_id']]);
        $now = gmdate('Y-m-d H:i:s');
        if (!$row['active'] || !$subscription || $row['expires_at'] <= $now || $row['binding_version'] !== $subscription['binding_version'] || !hash_equals($row['bot_signature'], $this->config->signature()) || !$this->subscriptions->connected($subscription) || ($row['kind'] === 'daily' && !$subscription['enabled'])) {
            $this->db->executeStatement("UPDATE notification_deliveries SET state = 'cancelled', lease_until = NULL WHERE id = :id", ['id' => $id]); return;
        }
        if ($row['kind'] === 'daily') {
            $local = new \DateTimeImmutable('now', new \DateTimeZone($subscription['timezone']));
            if ($local->format('H:i') < $subscription['delivery_time']) {
                [$hour,$minute] = array_map('intval', explode(':', $subscription['delivery_time']));
                $due = $local->setTime($hour,$minute)->setTimezone(new \DateTimeZone('UTC'));
                $this->db->executeStatement("UPDATE notification_deliveries SET state = 'queued', available_at = :due, lease_until = NULL WHERE id = :id", ['id' => $id, 'due' => $due->format('Y-m-d H:i:s')]);
                return;
            }
        }
        $text = $this->digest->render($row);
        // Commit sending before the external call: crash recovery must not resend ambiguously.
        $attemptId = $this->db->transactional(function () use ($id): int {
            $this->db->executeStatement("UPDATE notification_deliveries SET state = 'sending', attempts = attempts + 1, lease_until = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') + INTERVAL '2 minutes' WHERE id = :id", ['id' => $id]);
            return (int) $this->db->fetchOne("INSERT INTO notification_attempts (delivery_id, number, started_at, result) SELECT :id, COALESCE(MAX(number), 0) + 1, CURRENT_TIMESTAMP AT TIME ZONE 'UTC', 'sending' FROM notification_attempts WHERE delivery_id = :id RETURNING id", ['id' => $id]);
        });
        try {
            $messageId = $this->channel->send($subscription['chat_id'], $text);
            $this->db->transactional(function () use ($id, $attemptId, $messageId) {
                $this->db->executeStatement("UPDATE notification_deliveries SET state = 'sent', message_id = :message, sent_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC', lease_until = NULL, last_error = NULL WHERE id = :id", ['id' => $id, 'message' => $messageId]);
                $this->db->executeStatement("UPDATE notification_attempts SET result = 'sent', finished_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE id = :id", ['id' => $attemptId]);
            });
        } catch (TelegramFailure $failure) {
            $attempts = (int) $row['attempts'] + 1;
            $retry = $failure->retryable && !$failure->uncertain && $attempts < 5;
            $state = $failure->uncertain ? 'uncertain' : ($retry ? 'queued' : 'failed');
            $delay = max($failure->retryAfter, min(3600, 30 * (2 ** min($attempts, 6))));
            $this->db->transactional(function () use ($id, $row, $attemptId, $failure, $state, $delay) {
                $this->db->executeStatement("UPDATE notification_deliveries SET state = :state, last_error = :error, lease_until = NULL, available_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') + (:delay * INTERVAL '1 second') WHERE id = :id", ['id' => $id, 'state' => $state, 'error' => $failure->kind, 'delay' => $delay]);
                $this->db->executeStatement("UPDATE notification_attempts SET result = :result, finished_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE id = :id", ['id' => $attemptId, 'result' => $failure->kind]);
                if ($failure->kind === 'forbidden') {
                    $this->db->executeStatement('UPDATE telegram_subscriptions SET enabled = FALSE WHERE workspace_id = :workspace', ['workspace' => $row['workspace_id']]);
                    $this->db->executeStatement("UPDATE notification_deliveries SET state = 'cancelled' WHERE workspace_id = :workspace AND state IN ('queued','dispatched') AND id <> :id", ['workspace' => $row['workspace_id'], 'id' => $id]);
                }
            });
            if ($state === 'failed') { throw new UnrecoverableMessageHandlingException('Telegram: '.$failure->kind); }
        }
    }
}
