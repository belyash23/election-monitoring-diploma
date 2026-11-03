<?php

declare(strict_types=1);
namespace App\Integration\Service;

use App\Integration\Message\ExecuteVkSearchBatch;
use App\Publications\Message\ReclusterWorkspace;
use App\Notifications\Message\SendNotification;
use App\Notifications\Service\NotificationOutbox;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

final class FailedSearches
{
    public function __construct(#[Autowire(service: 'messenger.transport.failed')] private ReceiverInterface $receiver, private Connection $db, private MessageBusInterface $bus, private NotificationOutbox $notifications) {}

    public function listing(): array
    {
        if (!$this->receiver instanceof ListableReceiverInterface) { return []; }
        $rows = [];
        foreach ($this->receiver->all(50) as $envelope) {
            $message = $envelope->getMessage();
            $rows[] = ['id' => $envelope->last(TransportMessageIdStamp::class)?->getId(), 'tasks' => $message instanceof ExecuteVkSearchBatch ? $message->taskIds : [], 'kind' => $message instanceof SendNotification ? 'Telegram' : ($message instanceof ReclusterWorkspace ? 'Кластеризация' : 'VK'), 'retryable' => $message instanceof ExecuteVkSearchBatch || $message instanceof ReclusterWorkspace || $message instanceof SendNotification];
        }
        return $rows;
    }

    public function retry(string $id): bool
    {
        if (!$this->receiver instanceof ListableReceiverInterface) { return false; }
        $envelope = $this->receiver->find($id);
        if ($envelope && ($message = $envelope->getMessage()) instanceof SendNotification) {
            if (!$this->notifications->retryFailed($message->deliveryId)) { return false; }
            $this->receiver->ack($envelope);
            return true;
        }
        if ($envelope && ($message = $envelope->getMessage()) instanceof ReclusterWorkspace) {
            $this->bus->dispatch(new ReclusterWorkspace($message->workspaceId, $message->afterId));
            $this->receiver->ack($envelope);
            return true;
        }
        if (!$envelope || !($message = $envelope->getMessage()) instanceof ExecuteVkSearchBatch) { return false; }
        // A fresh outbox delivery has no stale Messenger exception stamps or payload copies.
        $this->db->transactional(function () use ($message): void {
            foreach ($message->taskIds as $taskId) {
                $task = $this->db->fetchAssociative("SELECT * FROM search_tasks WHERE id = :id AND state = 'failed' FOR UPDATE", ['id' => $taskId]);
                if (!$task) { continue; }
                // A newer active snapshot can already be serving the same source.
                if ($this->db->fetchOne("SELECT 1 FROM search_tasks WHERE source_id = :source AND kind = :kind AND state IN ('queued','dispatched','running')", ['source' => $task['source_id'], 'kind' => $task['kind']])) { continue; }
                $this->db->executeStatement("UPDATE search_tasks SET state = 'queued', attempts = 0, available_at = date_trunc('second', CURRENT_TIMESTAMP AT TIME ZONE 'UTC'), completed_at = NULL, lease_until = NULL, error_kind = NULL, api_code = NULL WHERE id = :id", ['id' => $taskId]);
                foreach ($this->db->fetchAllAssociative('SELECT r.id, r.user_source_id FROM search_runs r JOIN search_run_tasks rt ON rt.run_id = r.id WHERE rt.task_id = :id AND r.state = \'failed\'', ['id' => $taskId]) as $run) {
                    if (!$this->db->fetchOne("SELECT 1 FROM search_runs WHERE user_source_id = :source AND id <> :id AND state IN ('pending','searching')", ['source' => $run['user_source_id'], 'id' => $run['id']])) {
                        $this->db->executeStatement("UPDATE search_runs SET state = :state, completed_at = NULL, error_kind = NULL WHERE id = :id", ['id' => $run['id'], 'state' => $task['kind'] === 'verify' ? 'pending' : 'searching']);
                    }
                }
            }
        });
        $this->receiver->ack($envelope);
        return true;
    }
}
