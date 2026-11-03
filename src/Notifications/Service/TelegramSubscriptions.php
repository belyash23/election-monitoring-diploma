<?php

declare(strict_types=1);
namespace App\Notifications\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\Lock\LockFactory;

final class TelegramSubscriptions
{
    public function __construct(private Connection $db, private TelegramConfiguration $config, private LockFactory $locks) {}
    public function locked(int $workspace, callable $action): mixed
    {
        $lock = $this->locks->createLock('telegram-workspace-'.$workspace, 30);
        if (!$lock->acquire(true)) { throw new \RuntimeException('Telegram: busy'); }
        try { return $action(); } finally { $lock->release(); }
    }
    public function get(int $workspace, string $timezone): array
    {
        $this->db->executeStatement("INSERT INTO telegram_subscriptions (workspace_id, timezone) VALUES (:workspace, :timezone) ON CONFLICT (workspace_id) DO NOTHING", ['workspace' => $workspace, 'timezone' => $timezone]);
        return $this->db->fetchAssociative('SELECT * FROM telegram_subscriptions WHERE workspace_id = :workspace', ['workspace' => $workspace]);
    }
    public function connected(array $subscription): bool { return $this->config->ready() && $subscription['chat_id'] !== null && hash_equals($this->config->signature(), $subscription['bot_signature'] ?? ''); }
    /** Raw code appears once in the no-store response, never in DB, sessions or logs. */
    public function begin(int $workspace, string $timezone): string
    {
        if (!$this->config->ready()) { throw new \DomainException('Администратор ещё не настроил Telegram-бота.'); }
        return $this->locked($workspace, function () use ($workspace, $timezone): string {
            $this->get($workspace, $timezone); $code = bin2hex(random_bytes(24));
            $this->db->executeStatement("UPDATE telegram_subscriptions SET link_hash = :hash, link_expires_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') + INTERVAL '10 minutes', pending_chat_id = NULL WHERE workspace_id = :workspace", ['hash' => hash('sha256', $code), 'workspace' => $workspace]);
            return $code;
        });
    }
    public function claim(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $chat): void
    {
        if (!preg_match('/^[a-f0-9]{48}$/D', $code) || !preg_match('/^[1-9][0-9]{0,18}$/D', $chat)) { return; }
        $workspace = $this->db->fetchOne("SELECT workspace_id FROM telegram_subscriptions WHERE link_hash = :hash AND link_expires_at > CURRENT_TIMESTAMP AT TIME ZONE 'UTC'", ['hash' => hash('sha256', $code)]);
        if (!$workspace) { return; }
        $this->locked((int) $workspace, function () use ($workspace, $code, $chat) {
            // One atomic claim; a repeated Telegram update cannot reuse the code.
            $this->db->executeStatement("UPDATE telegram_subscriptions t SET pending_chat_id = :chat, link_hash = NULL WHERE workspace_id = :workspace AND link_hash = :hash AND link_expires_at > CURRENT_TIMESTAMP AT TIME ZONE 'UTC' AND EXISTS (SELECT 1 FROM workspaces w JOIN users u ON u.id = w.owner_id AND u.active WHERE w.id = t.workspace_id)", ['workspace' => $workspace, 'hash' => hash('sha256', $code), 'chat' => $chat]);
        });
    }
    /** A valid one-time link and Telegram's private sender identity complete linking atomically. */
    public function connectFromLink(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $chat): void
    {
        if (!$this->config->ready() || !preg_match('/^[a-f0-9]{48}$/D',$code) || !preg_match('/^[1-9][0-9]{0,18}$/D',$chat)) { return; }
        $hash=hash('sha256',$code);
        $workspace=$this->db->fetchOne("SELECT workspace_id FROM telegram_subscriptions WHERE link_hash=:hash AND link_expires_at>CURRENT_TIMESTAMP AT TIME ZONE 'UTC'",['hash'=>$hash]);
        if (!$workspace) { return; }
        $this->locked((int)$workspace,function () use ($workspace,$hash,$chat) {
            $this->db->transactional(function () use ($workspace,$hash,$chat) {
                $this->db->executeQuery('SELECT pg_advisory_xact_lock(7311,1)');
                $row=$this->db->fetchAssociative("SELECT t.* FROM telegram_subscriptions t JOIN workspaces w ON w.id=t.workspace_id JOIN users u ON u.id=w.owner_id AND u.active WHERE t.workspace_id=:workspace AND t.link_hash=:hash AND t.link_expires_at>CURRENT_TIMESTAMP AT TIME ZONE 'UTC' FOR UPDATE OF t",['workspace'=>$workspace,'hash'=>$hash]);
                if (!$row) { return; }
                if ($this->db->fetchOne('SELECT 1 FROM telegram_subscriptions WHERE chat_id=:chat AND workspace_id<>:workspace',['chat'=>$chat,'workspace'=>$workspace])) { throw new \DomainException('Этот чат уже подключён к другой учётной записи.'); }
                $this->db->executeStatement("UPDATE telegram_subscriptions SET chat_id=:chat,bot_signature=:signature,enabled=TRUE,binding_version=binding_version+1,confirmed_at=CURRENT_TIMESTAMP AT TIME ZONE 'UTC',link_hash=NULL,link_expires_at=NULL,pending_chat_id=NULL WHERE workspace_id=:workspace",['chat'=>$chat,'signature'=>$this->config->signature(),'workspace'=>$workspace]);
                $this->cancel((int)$workspace);
            });
        });
    }
    public function confirm(int $workspace): void
    {
        if (!$this->config->ready()) { throw new \DomainException('Telegram-бот не настроен.'); }
        $this->locked($workspace, function () use ($workspace) {
            $this->db->transactional(function () use ($workspace) {
                // Serialize a private chat's assignment across different workspaces too.
                $this->db->executeQuery('SELECT pg_advisory_xact_lock(7311, 1)');
                $row = $this->db->fetchAssociative("SELECT * FROM telegram_subscriptions WHERE workspace_id = :workspace AND pending_chat_id IS NOT NULL AND link_expires_at > CURRENT_TIMESTAMP AT TIME ZONE 'UTC' FOR UPDATE", ['workspace' => $workspace]);
                if (!$row) { throw new \DomainException('Подтверждение не найдено или истекло. Создайте новую ссылку.'); }
                if ($this->db->fetchOne('SELECT 1 FROM telegram_subscriptions WHERE chat_id = :chat AND workspace_id <> :workspace', ['chat' => $row['pending_chat_id'], 'workspace' => $workspace])) { throw new \DomainException('Этот чат уже подключён к другой учётной записи.'); }
                $this->db->executeStatement("UPDATE telegram_subscriptions SET chat_id = pending_chat_id, bot_signature = :signature, enabled = TRUE, binding_version = binding_version + 1, confirmed_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC', link_hash = NULL, link_expires_at = NULL, pending_chat_id = NULL WHERE workspace_id = :workspace", ['signature' => $this->config->signature(), 'workspace' => $workspace]);
                $this->cancel($workspace);
            });
        });
    }
    public function settings(int $workspace, bool $enabled, string $time, string $timezone): void
    {
        if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time) || !in_array($timezone, \DateTimeZone::listIdentifiers(), true)) { throw new \DomainException('Укажите корректное время и часовой пояс.'); }
        $this->locked($workspace, function () use ($workspace, $enabled, $time, $timezone) {
            $subscription = $this->get($workspace, $timezone);
            if ($enabled && !$this->connected($subscription)) { throw new \DomainException('Сначала подтвердите Telegram-чат.'); }
            $this->db->executeStatement('UPDATE telegram_subscriptions SET enabled = :enabled, delivery_time = :time, timezone = :timezone WHERE workspace_id = :workspace', ['enabled' => $enabled, 'time' => $time, 'timezone' => $timezone, 'workspace' => $workspace], ['enabled' => \Doctrine\DBAL\ParameterType::BOOLEAN]);
            if (!$enabled) { $this->db->executeStatement("UPDATE notification_deliveries SET state = 'cancelled', lease_until = NULL WHERE workspace_id = :workspace AND kind = 'daily' AND state IN ('queued','dispatched')", ['workspace' => $workspace]); }
        });
    }
    public function disconnect(int $workspace): void
    {
        $this->locked($workspace, function () use ($workspace) {
            $this->db->transactional(function () use ($workspace) {
                $this->db->executeStatement('UPDATE telegram_subscriptions SET enabled = FALSE, chat_id = NULL, bot_signature = NULL, binding_version = binding_version + 1, pending_chat_id = NULL, link_hash = NULL, link_expires_at = NULL, confirmed_at = NULL WHERE workspace_id = :workspace', ['workspace' => $workspace]);
                $this->cancel($workspace);
            });
        });
    }
    private function cancel(int $workspace): void { $this->db->executeStatement("UPDATE notification_deliveries SET state = 'cancelled', lease_until = NULL WHERE workspace_id = :workspace AND state IN ('queued','dispatched')", ['workspace' => $workspace]); }
}
