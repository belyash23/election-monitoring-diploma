<?php

declare(strict_types=1);
namespace App\Integration\Handler;

use App\Integration\Message\ExecuteVkSearchBatch;
use App\Integration\Provider\SourceProviderInterface;
use App\Integration\Service\CanonicalSourceResolver;
use App\Integration\Service\IntegrationControl;
use App\Integration\Service\SearchPlanner;
use App\Integration\Value\SearchOutcome;
use App\Integration\Value\SourceFetch;
use App\Integration\Value\WallSnapshot;
use App\Integration\Value\VkFailure;
use App\Publications\Service\PublicationStore;
use Doctrine\DBAL\Connection;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final class ExecuteVkSearchBatchHandler
{
    public function __construct(private Connection $db, private SourceProviderInterface $provider, private IntegrationControl $control, private SearchPlanner $planner, private CanonicalSourceResolver $canonical, private PublicationStore $store, private LockFactory $locks) {}

    public function __invoke(ExecuteVkSearchBatch $message): void
    {
        if (!$this->control->ready()) { return; }
        $lock = $this->locks->createLock('vk-integration-worker', 120);
        if (!$lock->acquire()) { return; } // Durable outbox will reclaim this delivery.
        $failed = false;
        try {
            $queries = [];
            foreach (array_slice(array_unique($message->taskIds), 0, 25) as $id) {
                $task = $this->db->fetchAssociative("SELECT t.*, COALESCE(s.canonical_source_id, s.id) AS canonical_id, COALESCE(c.vk_id, s.vk_id) AS vk_id, s.screen_name FROM search_tasks t JOIN sources s ON s.id = t.source_id LEFT JOIN sources c ON c.id = s.canonical_source_id WHERE t.id = :id AND t.state IN ('dispatched','running')", ['id' => (int) $id]);
                if (!$task) { continue; }
                if ((int) $task['attempts'] >= 5) { $failed = $this->failure($task, new VkFailure('internal_failure')) || $failed; continue; }
                $this->db->executeStatement("UPDATE search_tasks SET state = 'running', lease_until = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') + INTERVAL '2 minutes' WHERE id = :id", ['id' => $task['id']]);
                if ($task['kind'] === 'verify') {
                    if (!$this->db->fetchOne("SELECT 1 FROM search_run_tasks rt JOIN search_runs r ON r.id = rt.run_id JOIN user_sources us ON us.id = r.user_source_id JOIN workspaces w ON w.id = us.workspace_id JOIN users u ON u.id = w.owner_id AND u.active WHERE rt.task_id = :id AND r.state = 'pending' AND us.monitoring_enabled", ['id' => $task['id']])) { $this->cancel((int) $task['id']); continue; }
                    try {
                        $this->attempt((int) $task['id']);
                        $community = $this->provider->community($task['vk_id'] ? (string) $task['vk_id'] : $task['screen_name']);
                        $this->db->transactional(function () use ($task, $community): void {
                            $id = $this->canonical->resolve((int) $task['source_id'], $community);
                            $this->done((int) $task['id'], 0);
                            foreach ($this->db->fetchFirstColumn("SELECT r.id FROM search_runs r JOIN user_sources us ON us.id = r.user_source_id WHERE r.state = 'pending' AND us.source_id = :id", ['id' => $id]) as $run) { $this->planner->expand((int) $run); }
                        });
                    } catch (VkFailure $error) { $failed = $this->failure($task, $error) || $failed; }
                } elseif ($this->store->audience((int) $task['id']) === [] || !$task['vk_id']) { $this->cancel((int) $task['id']); }
                else { $queries[(int) $task['id']] = new SourceFetch((int) $task['id'], (int) $task['vk_id']); $this->attempt((int) $task['id']); }
            }
            if ($queries !== []) {
                foreach ($this->provider->fetch(array_values($queries)) as $outcome) {
                    $lock->refresh();
                    $task = $this->db->fetchAssociative('SELECT * FROM search_tasks WHERE id = :id', ['id' => $outcome->queryId]);
                    if (!$task || !isset($queries[$outcome->queryId])) { continue; }
                    --$task['attempts']; // failure() works from the count before this call.
                    if ($outcome->failure) { $failed = $this->failure($task, $outcome->failure) || $failed; }
                    else {
                        $this->db->transactional(function () use ($outcome, $queries): void {
                            $this->db->fetchOne('SELECT id FROM search_tasks WHERE id = :id FOR UPDATE', ['id' => $outcome->queryId]);
                            $snapshot = $outcome->snapshot ?? new WallSnapshot($queries[$outcome->queryId]->communityId, $outcome->posts);
                            $found = $this->store->storeSnapshot($outcome->queryId, $snapshot);
                            $this->done($outcome->queryId, $found);
                        });
                    }
                }
            }
            $this->planner->settleRuns();
        } catch (\Throwable) {
            // Messenger stores exception messages; never attach a DB/HTTP exception
            // that might include text, expressions or credentials.
            throw new \RuntimeException('VK: internal_failure');
        } finally { $lock->release(); }
        if ($failed) { throw new UnrecoverableMessageHandlingException('VK: task_failed; see technical task identifiers.'); }
    }

    private function failure(array $task, VkFailure $error): bool
    {
        if (in_array($error->kind, ['authorization', 'action_required', 'paid_access_required', 'method_restricted'], true)) { $this->control->block($error->kind); }
        $attempts = min(5, (int) $task['attempts'] + (in_array($error->kind, ['rate_wait', 'direct_retry'], true) ? 0 : 1));
        $retry = $error->retryable && $attempts < 5;
        $delay = $error->retryAfter > 0 ? $error->retryAfter : min(3600, 30 * (2 ** min($attempts, 6)));
        $this->db->executeStatement("UPDATE search_tasks SET state = :state, attempts = :attempts, error_kind = :error, api_code = :code, lease_until = NULL, available_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') + (:delay * INTERVAL '1 second'), completed_at = CASE WHEN :state = 'failed' THEN CURRENT_TIMESTAMP AT TIME ZONE 'UTC' ELSE NULL END WHERE id = :id", ['state' => $retry ? 'queued' : 'failed', 'attempts' => $attempts, 'error' => $error->kind, 'code' => $error->apiCode, 'delay' => $delay, 'id' => $task['id']]);
        if (!$retry) {
            $this->db->executeStatement("UPDATE user_sources SET technical_status = :status, technical_error = :error WHERE id IN (SELECT r.user_source_id FROM search_runs r JOIN search_run_tasks rt ON rt.run_id = r.id WHERE rt.task_id = :task)", ['status' => in_array($error->kind, ['access_denied', 'unavailable'], true) ? $error->kind : 'error', 'error' => 'VK: '.$error->kind, 'task' => $task['id']]);
            if ($task['kind'] === 'verify') { $this->db->executeStatement("UPDATE search_runs SET state = 'failed', error_kind = :error, completed_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE state = 'pending' AND id IN (SELECT run_id FROM search_run_tasks WHERE task_id = :task)", ['error' => $error->kind, 'task' => $task['id']]); }
        }
        return !$retry;
    }

    private function attempt(int $id): void { $this->db->executeStatement('UPDATE search_tasks SET attempts = attempts + 1 WHERE id = :id', ['id' => $id]); }
    private function done(int $id, int $found): void { $this->db->executeStatement("UPDATE search_tasks SET state = 'done', found_count = :found, completed_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC', lease_until = NULL, error_kind = NULL, api_code = NULL WHERE id = :id", ['found' => $found, 'id' => $id]); }
    private function cancel(int $id): void
    {
        $this->db->executeStatement("UPDATE search_tasks SET state = 'cancelled', completed_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC', lease_until = NULL WHERE id = :id", ['id' => $id]);
        $this->db->executeStatement("UPDATE search_runs SET state = 'cancelled', completed_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE state = 'pending' AND id IN (SELECT run_id FROM search_run_tasks WHERE task_id = :task)", ['task' => $id]);
    }
}
