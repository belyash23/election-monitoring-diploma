<?php

declare(strict_types=1);
namespace App\Notifications\Service;

use App\Notifications\Value\TelegramFailure;
use Doctrine\DBAL\Connection;
use Symfony\Component\Lock\LockFactory;

final class TelegramPoller
{
    public function __construct(private Connection $db, private TelegramConfiguration $config, private TelegramApiClient $api, private TelegramSubscriptions $subscriptions, private NotificationOutbox $outbox, private LockFactory $locks) {}
    public function poll(): void
    {
        if (!$this->config->ready()) { return; }
        $lock = $this->locks->createLock('telegram-poller', 60);
        if (!$lock->acquire()) { return; }
        try {
            $this->db->executeStatement('INSERT INTO telegram_bot_state (id) VALUES (1) ON CONFLICT DO NOTHING');
            $state = $this->db->fetchAssociative('SELECT * FROM telegram_bot_state WHERE id = 1');
            if (!hash_equals($this->config->signature(), $state['signature'] ?? '')) {
                $this->db->executeStatement('UPDATE telegram_bot_state SET signature = :signature, next_offset = 0, last_error = NULL, next_poll_at = NULL WHERE id = 1', ['signature' => $this->config->signature()]); $state['next_offset'] = 0; $state['next_poll_at'] = null;
            }
            if ($state['next_poll_at'] !== null && $state['next_poll_at'] > gmdate('Y-m-d H:i:s')) { return; }
            // No incoming messages are needed before anyone explicitly starts linking.
            if (!$this->db->fetchOne("SELECT 1 FROM telegram_subscriptions t JOIN workspaces w ON w.id = t.workspace_id JOIN users u ON u.id = w.owner_id AND u.active WHERE (t.chat_id IS NOT NULL AND t.bot_signature = :signature) OR (t.link_expires_at > CURRENT_TIMESTAMP AT TIME ZONE 'UTC' AND t.link_hash IS NOT NULL) LIMIT 1", ['signature' => $this->config->signature()])) { return; }
            $updates = $this->api->call('getUpdates', ['offset' => $state['next_offset'], 'limit' => 100, 'timeout' => 5, 'allowed_updates' => '["message"]']);
            if (!array_is_list($updates) || count($updates) > 100) { throw new TelegramFailure('invalid_response', true); }
            foreach ($updates as $update) { if (!is_array($update) || !is_int($update['update_id'] ?? null) || $update['update_id'] < 0) { throw new TelegramFailure('invalid_response', true); } }
            usort($updates, fn ($a,$b) => $a['update_id'] <=> $b['update_id']);
            foreach ($updates as $update) {
                $lock->refresh();
                if ($update['update_id'] < (int) $state['next_offset']) { continue; }
                $this->process($update);
                $state['next_offset'] = $update['update_id'] + 1;
                $this->db->executeStatement('UPDATE telegram_bot_state SET next_offset = :offset WHERE id = 1', ['offset' => $state['next_offset']]);
            }
            $this->db->executeStatement("UPDATE telegram_bot_state SET last_poll_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC', last_error = NULL, next_poll_at = NULL WHERE id = 1");
        } catch (TelegramFailure $failure) { $this->error($failure->kind, $failure->retryAfter); }
        catch (\Throwable) { $this->error('internal_failure'); }
        finally { $lock->release(); }
    }
    private function error(string $kind, int $retryAfter = 0): void { $this->db->executeStatement("UPDATE telegram_bot_state SET last_poll_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC', last_error = :error, next_poll_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') + (:delay * INTERVAL '1 second') WHERE id = 1", ['error' => $kind, 'delay' => max($retryAfter, in_array($kind, ['authorization','poll_conflict'], true) ? 300 : 30)]); }
    private function process(array $update): void
    {
        $message = $update['message'] ?? null;
        if (!is_array($message) || ($message['chat']['type'] ?? null) !== 'private' || !is_int($message['chat']['id'] ?? null) || $message['chat']['id'] < 1 || ($message['from']['id'] ?? null) !== $message['chat']['id'] || ($message['from']['is_bot'] ?? true) !== false || !is_string($message['text'] ?? null) || strlen($message['text']) > 200) { return; }
        $chat = (string) $message['chat']['id']; $text = trim($message['text']);
        if (preg_match('/^\/start(?:@[A-Za-z0-9_]+)? ([a-f0-9]{48})$/D', $text, $matches)) { try { $this->subscriptions->connectFromLink($matches[1],$chat); } catch (\DomainException) {} return; }
        if (!in_array($text, ['/summary','/stop'], true) || !is_int($message['date'] ?? null)) { return; }
        $subscription = $this->db->fetchAssociative('SELECT t.* FROM telegram_subscriptions t JOIN workspaces w ON w.id = t.workspace_id JOIN users u ON u.id = w.owner_id AND u.active WHERE t.chat_id = :chat AND t.bot_signature = :signature', ['chat' => $chat, 'signature' => $this->config->signature()]);
        if (!$subscription || !$subscription['confirmed_at'] || $message['date'] < strtotime($subscription['confirmed_at'].' UTC')) { return; }
        if ($text === '/stop') { $this->subscriptions->disconnect((int) $subscription['workspace_id']); return; }
        try { $this->outbox->manual((int) $subscription['workspace_id'], 'update:'.$update['update_id'].':'.substr($this->config->signature(), 0, 12)); }
        catch (\DomainException) {} // Cooldown or revocation; never persist incoming message text.
    }
}
