<?php

declare(strict_types=1);
namespace App\Notifications\Service;

use App\Notifications\Message\SendNotification;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;

final class NotificationOutbox
{
    public function __construct(private Connection $db, private TelegramConfiguration $config, private TelegramSubscriptions $subscriptions, private MessageBusInterface $bus) {}
    public function schedule(?\DateTimeImmutable $now = null): void
    {
        if (!$this->config->ready()) { return; }
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach ($this->db->iterateAssociative('SELECT t.* FROM telegram_subscriptions t JOIN workspaces w ON w.id = t.workspace_id JOIN users u ON u.id = w.owner_id AND u.active WHERE t.enabled AND t.chat_id IS NOT NULL ORDER BY t.id') as $subscription) {
            if (!$this->subscriptions->connected($subscription)) { continue; }
            $local = $now->setTimezone(new \DateTimeZone($subscription['timezone']));
            if ($local->format('H:i') < $subscription['delivery_time']) { continue; }
            $this->subscriptions->locked((int) $subscription['workspace_id'], function () use ($subscription, $local) {
                $current = $this->db->fetchAssociative('SELECT * FROM telegram_subscriptions WHERE id = :id', ['id' => $subscription['id']]);
                if (!$current || !$current['enabled'] || !$this->subscriptions->connected($current) || $current['binding_version'] !== $subscription['binding_version'] || $current['timezone'] !== $subscription['timezone'] || $current['delivery_time'] !== $subscription['delivery_time']) { return; }
                $midnight = $local->setTime(0,0);
                $this->enqueue($current, 'daily', 'daily:'.$local->format('Y-m-d'), $midnight->modify('-1 day'), $midnight, $midnight->modify('+1 day'));
            });
        }
    }
    public function manual(int $workspace, string $key): int
    {
        if (!preg_match('/^[a-z0-9:_-]{1,90}$/Di', $key)) { throw new \DomainException('Некорректный запрос сводки.'); }
        return $this->subscriptions->locked($workspace, function () use ($workspace, $key): int {
            $subscription = $this->db->fetchAssociative('SELECT t.* FROM telegram_subscriptions t JOIN workspaces w ON w.id = t.workspace_id JOIN users u ON u.id = w.owner_id AND u.active WHERE t.workspace_id = :workspace', ['workspace' => $workspace]);
            if (!$subscription || !$this->subscriptions->connected($subscription)) { throw new \DomainException('Сначала подключите Telegram-чат.'); }
            $existing = $this->db->fetchOne("SELECT id FROM notification_deliveries WHERE workspace_id = :workspace AND channel = 'telegram' AND dedupe_key = :key", ['workspace' => $workspace, 'key' => 'manual:'.$key]);
            if ($existing) { return (int) $existing; }
            if ($this->db->fetchOne("SELECT 1 FROM notification_deliveries WHERE workspace_id = :workspace AND kind = 'manual' AND created_at > (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '1 minute'", ['workspace' => $workspace])) { throw new \DomainException('Сводку можно запрашивать не чаще одного раза в минуту.'); }
            $now = new \DateTimeImmutable('now', new \DateTimeZone($subscription['timezone']));
            return $this->enqueue($subscription, 'manual', 'manual:'.$key, $now->setTime(0,0), $now->modify('+1 second'), $now->modify('+1 hour'));
        });
    }
    private function enqueue(array $subscription, string $kind, string $key, \DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeImmutable $expires): int
    {
        $utc = new \DateTimeZone('UTC');
        $id = $this->db->fetchOne("INSERT INTO notification_deliveries (workspace_id, channel, kind, dedupe_key, binding_version, bot_signature, state, period_start, period_end, timezone, report_date, available_at, expires_at, created_at) VALUES (:workspace, 'telegram', :kind, :key, :version, :signature, 'queued', :start, :end, :timezone, :date, date_trunc('second', CURRENT_TIMESTAMP AT TIME ZONE 'UTC'), :expires, CURRENT_TIMESTAMP AT TIME ZONE 'UTC') ON CONFLICT (workspace_id, channel, dedupe_key) DO NOTHING RETURNING id", ['workspace' => $subscription['workspace_id'], 'kind' => $kind, 'key' => $key, 'version' => $subscription['binding_version'], 'signature' => $this->config->signature(), 'start' => $start->setTimezone($utc)->format('Y-m-d H:i:s'), 'end' => $end->setTimezone($utc)->format('Y-m-d H:i:s'), 'timezone' => $subscription['timezone'], 'date' => $start->format('Y-m-d'), 'expires' => $expires->setTimezone($utc)->format('Y-m-d H:i:s')]);
        return $id ? (int) $id : 0;
    }
    public function dispatch(): void
    {
        if (!$this->config->ready()) { return; }
        // A crash after send starts is ambiguous: never automatically send that delivery again.
        $this->db->executeStatement("UPDATE notification_deliveries SET state = 'uncertain', last_error = 'worker_interrupted', lease_until = NULL WHERE state = 'sending' AND lease_until < CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");
        $this->db->executeStatement("UPDATE notification_attempts a SET result = 'worker_interrupted', finished_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' FROM notification_deliveries d WHERE a.delivery_id = d.id AND a.finished_at IS NULL AND d.state = 'uncertain'");
        $this->db->executeStatement("UPDATE notification_deliveries SET state = 'queued', lease_until = NULL WHERE state = 'dispatched' AND lease_until < CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");
        $this->db->executeStatement("UPDATE notification_deliveries SET state = 'cancelled', lease_until = NULL WHERE state IN ('queued','dispatched') AND expires_at <= CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");
        $ids = $this->db->transactional(function (): array {
            $ids = $this->db->fetchFirstColumn("SELECT id FROM notification_deliveries WHERE state = 'queued' AND available_at <= CURRENT_TIMESTAMP AT TIME ZONE 'UTC' ORDER BY available_at, id LIMIT 100 FOR UPDATE SKIP LOCKED");
            foreach ($ids as $id) { $this->db->executeStatement("UPDATE notification_deliveries SET state = 'dispatched', lease_until = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') + INTERVAL '2 minutes' WHERE id = :id", ['id' => $id]); }
            return $ids;
        });
        foreach ($ids as $id) { $this->bus->dispatch(new SendNotification((int) $id)); }
    }
    /** Only known failed sends may be retried by an administrator. */
    public function retryFailed(int $id): bool
    {
        $row = $this->db->fetchAssociative('SELECT workspace_id, state FROM notification_deliveries WHERE id = :id', ['id' => $id]);
        if (!$row) { return true; } // Deleted owner: acknowledge stale failed message.
        if (in_array($row['state'], ['sent','cancelled','queued','dispatched'], true)) { return true; }
        if ($row['state'] !== 'failed') { return false; }
        return $this->subscriptions->locked((int) $row['workspace_id'], function () use ($id): bool {
            return $this->db->executeStatement("UPDATE notification_deliveries SET state = 'queued', attempts = 0, last_error = NULL, lease_until = NULL, available_at = date_trunc('second', CURRENT_TIMESTAMP AT TIME ZONE 'UTC') WHERE id = :id AND state = 'failed' AND expires_at > CURRENT_TIMESTAMP AT TIME ZONE 'UTC'", ['id' => $id]) > 0;
        });
    }
}
