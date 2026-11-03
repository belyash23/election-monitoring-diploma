<?php

declare(strict_types=1);
namespace App\Integration\Service;

use App\Integration\Message\ExecuteVkSearchBatch;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;

final class SearchDispatcher
{
    public function __construct(private Connection $db, private IntegrationControl $control, private MessageBusInterface $bus) {}

    public function dispatch(): void
    {
        if (!$this->control->ready()) { return; }
        // The DB is the durable outbox. If sending/processing crashes, the lease expires.
        $this->db->executeStatement("UPDATE search_tasks SET state = 'queued', lease_until = NULL WHERE state IN ('dispatched','running') AND lease_until < CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");
        $ids = $this->db->transactional(function (): array {
            $first = $this->db->fetchAssociative("SELECT kind, source_id FROM search_tasks WHERE state = 'queued' AND available_at <= CURRENT_TIMESTAMP AT TIME ZONE 'UTC' ORDER BY available_at, id LIMIT 1 FOR UPDATE SKIP LOCKED");
            if (!$first) { return []; }
            // A search task is one source snapshot, regardless of expression count.
            $ids = $this->db->fetchFirstColumn("SELECT id FROM search_tasks WHERE state = 'queued' AND kind = :kind AND available_at <= CURRENT_TIMESTAMP AT TIME ZONE 'UTC' ORDER BY available_at, id LIMIT ".($first['kind'] === 'verify' ? 1 : 25).' FOR UPDATE SKIP LOCKED', ['kind' => $first['kind']]);
            foreach ($ids as $id) { $this->db->executeStatement("UPDATE search_tasks SET state = 'dispatched', lease_until = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') + INTERVAL '2 minutes' WHERE id = :id", ['id' => $id]); }
            return array_map('intval', $ids);
        });
        if ($ids !== []) { $this->bus->dispatch(new ExecuteVkSearchBatch($ids)); }
    }
}
