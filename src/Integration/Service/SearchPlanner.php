<?php

declare(strict_types=1);
namespace App\Integration\Service;

use App\Search\Service\ActiveSearchResolver;
use Doctrine\DBAL\Connection;

final class SearchPlanner
{
    public function __construct(private Connection $db, private ActiveSearchResolver $aliases, private IntegrationControl $control) {}

    /** Request one manual cycle per eligible technical source, including future checks. */
    public function requestAll(): int
    {
        $requested = [];
        $entries = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT us.id, us.source_id
            FROM user_sources us
            JOIN sources s ON s.id = us.source_id
            JOIN workspaces w ON w.id = us.workspace_id
            JOIN users u ON u.id = w.owner_id AND u.active
            WHERE us.monitoring_enabled AND s.canonical_source_id IS NULL AND s.identity_key NOT LIKE 'demo:%'
            ORDER BY us.source_id, us.id
            SQL);
        foreach ($entries as $entry) {
            $source = (int) $entry['source_id'];
            $id = (int) $entry['id'];
            if (isset($requested[$source]) || $this->aliases->forSourceId($id) === []) { continue; }
            if ($this->request($id) !== null) { $requested[$source] = true; }
        }
        return count($requested);
    }

    public function request(int $userSourceId, bool $manual = true): ?int
    {
        return $this->db->transactional(function () use ($userSourceId, $manual): ?int {
            $entry = $this->db->fetchAssociative('SELECT us.* FROM user_sources us JOIN workspaces w ON w.id = us.workspace_id JOIN users u ON u.id = w.owner_id WHERE us.id = :id AND us.monitoring_enabled AND u.active', ['id' => $userSourceId]);
            if (!$entry) { return null; }
            // Serialize cycle creation across every workspace observing this source.
            $source = $this->db->fetchAssociative('SELECT * FROM sources WHERE id = :id FOR UPDATE', ['id' => $entry['source_id']]);
            if (!$source || str_starts_with($source['identity_key'], 'demo:')) { return null; }
            $existing = $this->db->fetchOne("SELECT id FROM search_runs WHERE user_source_id = :id AND state IN ('pending','searching')", ['id' => $userSourceId]);
            if ($existing) {
                if ($manual) { $this->db->executeStatement('UPDATE search_runs SET manual = TRUE WHERE id = :id', ['id' => $existing]); }
                return (int) $existing;
            }
            if (!$manual && $source['next_check_at'] !== null && strtotime($source['next_check_at'].' UTC') > time()) {
                $this->syncSchedule((int) $source['id']);
                return null;
            }
            $requestedRun = null;
            $entries = $this->db->fetchFirstColumn('SELECT us.id FROM user_sources us JOIN workspaces w ON w.id = us.workspace_id JOIN users u ON u.id = w.owner_id WHERE us.source_id = :source AND us.monitoring_enabled AND u.active ORDER BY us.id', ['source' => $source['id']]);
            foreach ($entries as $id) {
                $isRequested = (int) $id === $userSourceId;
                if (!$isRequested && $this->aliases->forSourceId((int) $id) === []) { continue; }
                $run = $this->db->fetchOne("SELECT id FROM search_runs WHERE user_source_id = :id AND state IN ('pending','searching')", ['id' => $id]);
                if (!$run) {
                    $run = $this->db->fetchOne("INSERT INTO search_runs (user_source_id, state, manual, created_at) VALUES (:id, 'pending', :manual, CURRENT_TIMESTAMP AT TIME ZONE 'UTC') RETURNING id", ['id' => $id, 'manual' => $manual && $isRequested], ['manual' => \Doctrine\DBAL\ParameterType::BOOLEAN]);
                    if (!$source['verified'] || $source['verified_at'] === null || strtotime($source['verified_at'].' UTC') < time() - 86400) {
                        $this->attach((int) $run, $this->task((int) $source['id'], 'verify'));
                    } else { $this->expand((int) $run); }
                }
                if ($isRequested) { $requestedRun = (int) $run; }
            }
            $this->nextCheck((int) $source['id']);
            return $requestedRun;
        });
    }

    public function tick(): void
    {
        if (!$this->control->ready()) { return; }
        $this->db->executeStatement("UPDATE sources SET next_check_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') + ((id % 900) * INTERVAL '1 second') WHERE next_check_at IS NULL AND canonical_source_id IS NULL AND identity_key NOT LIKE 'demo:%'");
        $this->db->executeStatement('UPDATE user_sources us SET next_check_at = s.next_check_at FROM sources s WHERE s.id = us.source_id AND us.monitoring_enabled AND us.next_check_at IS DISTINCT FROM s.next_check_at');
        $sources = $this->db->fetchFirstColumn("SELECT s.id FROM sources s WHERE s.canonical_source_id IS NULL AND s.identity_key NOT LIKE 'demo:%' AND s.next_check_at <= CURRENT_TIMESTAMP AT TIME ZONE 'UTC' AND EXISTS (SELECT 1 FROM user_sources us JOIN workspaces w ON w.id = us.workspace_id JOIN users u ON u.id = w.owner_id AND u.active WHERE us.source_id = s.id AND us.monitoring_enabled) ORDER BY s.next_check_at, s.id LIMIT 100");
        foreach ($sources as $source) {
            $requested = false;
            foreach ($this->db->fetchFirstColumn('SELECT us.id FROM user_sources us JOIN workspaces w ON w.id = us.workspace_id JOIN users u ON u.id = w.owner_id AND u.active WHERE us.source_id = :source AND us.monitoring_enabled ORDER BY us.id', ['source' => $source]) as $id) {
                if ($this->aliases->forSourceId((int) $id) === []) { continue; }
                $this->request((int) $id, false); $requested = true; break;
            }
            if (!$requested) { $this->nextCheck((int) $source); }
        }
    }

    public function expand(int $runId): void
    {
        $run = $this->db->fetchAssociative("SELECT r.*, us.source_id FROM search_runs r JOIN user_sources us ON us.id = r.user_source_id WHERE r.id = :id AND r.state = 'pending'", ['id' => $runId]);
        if (!$run) { return; }
        $aliases = $this->aliases->forSourceId((int) $run['user_source_id']);
        if ($aliases !== []) {
            $task = $this->task((int) $run['source_id'], 'search');
            $this->attach($runId, $task);
            foreach ($aliases as $alias) {
                $this->db->executeStatement('INSERT INTO search_task_matches (task_id, run_id, alias_id, expression_hash) VALUES (:task, :run, :alias, :hash) ON CONFLICT DO NOTHING', ['task' => $task, 'run' => $runId, 'alias' => $alias['id'], 'hash' => \App\Search\Service\KeywordMatcher::signature($alias['expression'], (bool) $alias['exact_match'])]);
            }
        }
        $this->db->executeStatement('UPDATE search_runs SET state = :state, completed_at = CASE WHEN :state = \'no_queries\' THEN CURRENT_TIMESTAMP AT TIME ZONE \'UTC\' ELSE NULL END WHERE id = :id', ['state' => $aliases === [] ? 'no_queries' : 'searching', 'id' => $runId]);
    }

    public function task(int $source, string $kind): int
    {
        return (int) $this->db->fetchOne(<<<'SQL'
            INSERT INTO search_tasks (source_id, kind, state, attempts, available_at, created_at, found_count)
            VALUES (:source, :kind, 'queued', 0, date_trunc('second', CURRENT_TIMESTAMP AT TIME ZONE 'UTC'), CURRENT_TIMESTAMP AT TIME ZONE 'UTC', 0)
            ON CONFLICT (source_id, kind) WHERE state IN ('queued','dispatched','running')
            DO UPDATE SET source_id = EXCLUDED.source_id RETURNING id
            SQL, ['source' => $source, 'kind' => $kind]);
    }

    public function settleRuns(): void
    {
        foreach ($this->db->fetchAllAssociative(<<<'SQL'
            SELECT r.id, r.user_source_id,
              EXISTS (SELECT 1 FROM search_run_tasks rt JOIN search_tasks t ON t.id = rt.task_id WHERE rt.run_id = r.id AND t.state = 'failed') AS failed,
              NOT EXISTS (SELECT 1 FROM search_run_tasks rt JOIN search_tasks t ON t.id = rt.task_id WHERE rt.run_id = r.id AND t.kind = 'search' AND t.state = 'done') AS cancelled
            FROM search_runs r WHERE r.state = 'searching'
              AND NOT EXISTS (SELECT 1 FROM search_run_tasks rt JOIN search_tasks t ON t.id = rt.task_id WHERE rt.run_id = r.id AND t.state IN ('queued','dispatched','running'))
            SQL) as $run) {
            $state = $run['failed'] ? 'failed' : ($run['cancelled'] ? 'cancelled' : 'done');
            $this->db->executeStatement("UPDATE search_runs SET state = :state, error_kind = (SELECT t.error_kind FROM search_run_tasks rt JOIN search_tasks t ON t.id = rt.task_id WHERE rt.run_id = :id AND t.state = 'failed' ORDER BY t.id LIMIT 1), completed_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE id = :id", ['state' => $state, 'id' => $run['id']]);
            if ($state === 'done') { $this->db->executeStatement("UPDATE user_sources SET last_successful_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC', technical_status = 'active', technical_error = NULL WHERE id = :id", ['id' => $run['user_source_id']]); }
        }
    }

    private function attach(int $run, int $task): void { $this->db->executeStatement('INSERT INTO search_run_tasks (run_id, task_id) VALUES (:run, :task) ON CONFLICT DO NOTHING', ['run' => $run, 'task' => $task]); }
    private function nextCheck(int $source): void
    {
        $this->db->executeStatement("UPDATE sources SET next_check_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') + (:seconds * INTERVAL '1 second') WHERE id = :id", ['seconds' => $this->control->interval() + ($source % 301), 'id' => $source]);
        $this->syncSchedule($source);
    }
    private function syncSchedule(int $source): void
    {
        $this->db->executeStatement('UPDATE user_sources us SET next_check_at = s.next_check_at FROM sources s WHERE s.id = :source AND us.source_id = s.id AND us.monitoring_enabled', ['source' => $source]);
    }
}
