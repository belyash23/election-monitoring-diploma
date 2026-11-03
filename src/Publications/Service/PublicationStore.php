<?php

declare(strict_types=1);
namespace App\Publications\Service;

use App\Integration\Service\IntegrationControl;
use App\Integration\Value\Publication;
use App\Integration\Value\WallSnapshot;
use Doctrine\DBAL\ArrayParameterType;
use App\Search\Service\ActiveSearchResolver;
use Doctrine\DBAL\Connection;

final class PublicationStore
{
    public function __construct(private Connection $db, private ActiveSearchResolver $aliases, private IntegrationControl $control, private FingerprintRegistry $fingerprints, private PublicationClusterer $clusterer, private \App\Search\Service\KeywordMatcher $matcher) {}

    /** Re-evaluate tenant permissions at delivery, never trust an old queue snapshot. */
    public function audience(int $task): array
    {
        $matches = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT m.alias_id, m.expression_hash, us.id AS user_source_id, us.workspace_id, u.timezone
            FROM search_task_matches m JOIN search_runs r ON r.id = m.run_id AND r.state = 'searching'
            JOIN user_sources us ON us.id = r.user_source_id
            JOIN workspaces w ON w.id = us.workspace_id JOIN users u ON u.id = w.owner_id AND u.active
            WHERE m.task_id = :task ORDER BY us.id, m.alias_id
            SQL, ['task' => $task]);
        $active = []; $audience = [];
        foreach ($matches as $match) {
            $id = (int) $match['user_source_id'];
            $active[$id] ??= array_column($this->aliases->forSourceId($id), null, 'id');
            $expression = $active[$id][$match['alias_id']] ?? null;
            if ($expression !== null && hash_equals($match['expression_hash'], \App\Search\Service\KeywordMatcher::signature($expression['expression'], (bool)$expression['exact_match']))) { $audience[] = $match + ['expression' => $expression['expression'], 'exact_match' => (bool) $expression['exact_match']]; }
        }
        return $audience;
    }

    /** Caller holds the task row lock so a concurrent subscriber cannot miss delivery. */
    public function store(int $task, array $publications): void
    {
        $this->db->executeQuery('SELECT pg_advisory_xact_lock(7302, 1)');
        $audience = $this->audience($task);
        if ($audience === []) { return; }
        foreach ($publications as $publication) { $this->storeOne($publication, $audience); }
    }

    /** Match one fetched page against every current recipient, with per-post delivery. */
    public function storeSnapshot(int $task, WallSnapshot $snapshot): int
    {
        $this->db->executeQuery('SELECT pg_advisory_xact_lock(7302, 1)');
        $audience = $this->audience($task);
        if ($audience === []) { return 0; }
        $queries = [];
        foreach ($audience as $match) {
            $queries[$match['alias_id']] = new \App\Integration\Value\SearchQuery((int) $match['alias_id'], $snapshot->communityId, $match['expression'], $match['exact_match']);
        }
        $matched = $this->matcher->match($snapshot->posts, array_values($queries));
        $recipients = [];
        foreach ($audience as $match) {
            foreach ($matched[$match['alias_id']] ?? [] as $post) { $recipients[$post->postId][] = $match; }
        }
        $this->observe($task, $snapshot);
        foreach ($snapshot->posts as $post) {
            if (isset($recipients[$post->postId])) { $this->storeOne($post, $recipients[$post->postId]); }
        }
        return count($recipients);
    }

    /** Inspect known posts even when their latest text no longer matches an expression. */
    public function observe(int $task, WallSnapshot $snapshot): void
    {
        $this->db->executeQuery('SELECT pg_advisory_xact_lock(7302, 1)');
        $audience = $this->audience($task);
        if ($audience === []) { return; }
        $workspaces = array_values(array_unique(array_map('intval', array_column($audience, 'workspace_id'))));
        $known = $this->db->fetchAllAssociative("SELECT p.* FROM posts p WHERE p.platform = 'vk' AND p.owner_id = :owner AND EXISTS (SELECT 1 FROM user_posts up WHERE up.post_id = p.id AND up.workspace_id IN (:workspaces))", ['owner' => -$snapshot->communityId, 'workspaces' => $workspaces], ['workspaces' => ArrayParameterType::INTEGER]);
        $byExternal = [];
        foreach ($known as $row) { $byExternal[(int) $row['external_id']] = $row; }
        $seen = []; $dates = [];
        foreach ($snapshot->posts as $publication) {
            $seen[$publication->postId] = true;
            if (!$publication->pinned) { $dates[] = $publication->publishedAt->format('Y-m-d H:i:s'); }
            if (isset($byExternal[$publication->postId])) { $this->storeOne($publication, []); }
        }
        $oldest = $dates !== [] ? min($dates) : null; $newest = $dates !== [] ? max($dates) : null;
        foreach ($known as $row) {
            $id = (int) $row['external_id'];
            if (isset($seen[$id])) { continue; }
            if (in_array($id, $snapshot->deletedIds, true)) { $this->availability((int) $row['id'], 'deleted'); }
            elseif ($snapshot->complete || ($oldest !== null && $row['published_at'] > $oldest && $row['published_at'] < $newest)) {
                // Strict time bounds avoid false deletion at a truncated timestamp boundary.
                // Absence within the covered range is treated as deletion by the product rule.
                if ($row['availability'] !== 'deleted') { $this->availability((int) $row['id'], 'deleted'); }
            }
        }
    }

    private function availability(int $post, string $state): void
    {
        $old = $this->db->fetchOne('SELECT availability FROM posts WHERE id = :id', ['id' => $post]);
        $this->db->executeStatement("UPDATE posts SET availability = :state, last_checked_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC', missing_since = CASE WHEN :state = 'available' THEN NULL ELSE COALESCE(missing_since, CURRENT_TIMESTAMP AT TIME ZONE 'UTC') END WHERE id = :id", ['state' => $state, 'id' => $post]);
        if ($old !== $state) { $this->event($post, $state === 'available' ? 'restored' : $state); }
    }
    private function event(int $post, string $kind): void
    {
        $this->db->executeStatement("INSERT INTO post_observations (post_id, kind, observed_at) VALUES (:post, :kind, CURRENT_TIMESTAMP AT TIME ZONE 'UTC')", ['post' => $post, 'kind' => $kind]);
    }

    private function storeOne(Publication $publication, array $audience): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $stamp = $now->format('Y-m-d H:i:s');
        $post = (int) $this->db->fetchOne(<<<'SQL'
            INSERT INTO posts (platform, owner_id, external_id, url, published_at, first_seen_at, last_seen_at)
            VALUES ('vk', :owner, :external, :url, :published, :now, :now)
            ON CONFLICT (platform, owner_id, external_id) DO UPDATE SET last_seen_at = EXCLUDED.last_seen_at RETURNING id
            SQL, ['owner' => $publication->ownerId, 'external' => $publication->postId, 'url' => $publication->url(), 'published' => $publication->publishedAt->format('Y-m-d H:i:s'), 'now' => $stamp]);
        $this->availability($post, 'available');
        $workspaces = array_unique([...$this->db->fetchFirstColumn('SELECT workspace_id FROM user_posts WHERE post_id = :post', ['post' => $post]), ...array_column($audience, 'workspace_id')]);
        sort($workspaces, SORT_NUMERIC);
        foreach ($workspaces as $workspace) { $this->db->executeQuery('SELECT pg_advisory_xact_lock(7303, :workspace)', ['workspace' => $workspace]); }
        $readable = false;
        foreach ($audience as $match) {
            $expires = $now->setTimezone(new \DateTimeZone($match['timezone']))->modify('+'.$this->control->retentionDays().' days')->setTimezone(new \DateTimeZone('UTC'));
            $userPost = $this->db->fetchAssociative(<<<'SQL'
                INSERT INTO user_posts (workspace_id, post_id, first_seen_at, expires_at, retention_timezone, grouping_locked)
                VALUES (:workspace, :post, :now, :expires, :timezone, FALSE)
                ON CONFLICT (workspace_id, post_id) DO UPDATE SET post_id = EXCLUDED.post_id RETURNING id, expires_at
                SQL, ['workspace' => $match['workspace_id'], 'post' => $post, 'now' => $stamp, 'expires' => $expires->format('Y-m-d H:i:s'), 'timezone' => $match['timezone']]);
            $readable = $readable || $userPost['expires_at'] > $stamp;
            $this->db->executeStatement('INSERT INTO post_search_matches (user_post_id, alias_id) VALUES (:post, :alias) ON CONFLICT DO NOTHING', ['post' => $userPost['id'], 'alias' => $match['alias_id']]);
        }
        $readable = $readable || (bool) $this->db->fetchOne("SELECT 1 FROM user_posts WHERE post_id = :post AND expires_at > CURRENT_TIMESTAMP AT TIME ZONE 'UTC' LIMIT 1", ['post' => $post]);
        $fingerprint = $this->fingerprints->register($publication->text);
        $hash = hash('sha256', $publication->text);
        // Locks on post and content serialize ingestion with retention cleanup.
        $content = (int) $this->db->fetchOne(<<<'SQL'
            INSERT INTO post_contents (raw_hash, body) VALUES (:hash, :body)
            ON CONFLICT (raw_hash) DO UPDATE SET body = COALESCE(EXCLUDED.body, post_contents.body) RETURNING id
            SQL, ['hash' => $hash, 'body' => $readable ? $publication->text : null]);
        $latest = $this->db->fetchAssociative('SELECT p.latest_version_id, v.content_id FROM posts p LEFT JOIN post_versions v ON v.id = p.latest_version_id WHERE p.id = :id', ['id' => $post]);
        if ((int) ($latest['content_id'] ?? 0) !== $content) {
            if ($latest['latest_version_id'] !== null) {
                $this->db->executeStatement("UPDATE posts SET edited_at = COALESCE(:edited, CURRENT_TIMESTAMP AT TIME ZONE 'UTC') WHERE id = :id", ['edited' => $publication->editedAt?->format('Y-m-d H:i:s'), 'id' => $post]);
                $this->event($post, 'edited');
            }
            $version = $this->db->fetchOne('INSERT INTO post_versions (post_id, content_id, previous_version_id, observed_at, fingerprint_id) VALUES (:post, :content, :previous, :now, :fingerprint) RETURNING id', ['post' => $post, 'content' => $content, 'previous' => $latest['latest_version_id'], 'now' => $stamp, 'fingerprint' => $fingerprint]);
            $this->db->executeStatement('UPDATE posts SET latest_version_id = :version WHERE id = :post', ['version' => $version, 'post' => $post]);
        } else { $this->db->executeStatement('UPDATE post_versions SET fingerprint_id = :fingerprint WHERE id = :id AND fingerprint_id IS NULL', ['fingerprint' => $fingerprint, 'id' => $latest['latest_version_id']]); }
        if ($publication->editedAt !== null) {
            $reported = $publication->editedAt->format('Y-m-d H:i:s');
            $previousEdit = $this->db->fetchOne('SELECT edited_at FROM posts WHERE id = :id', ['id' => $post]);
            if ($previousEdit === null || $reported > $previousEdit) { $this->event($post, 'edited_metadata'); }
            $this->db->executeStatement('UPDATE posts SET edited_at = GREATEST(edited_at, :edited) WHERE id = :id', ['edited' => $reported, 'id' => $post]);
        }
        $this->fingerprints->archive($post, $fingerprint);
        foreach ($this->db->fetchFirstColumn('SELECT id FROM user_posts WHERE post_id = :post ORDER BY workspace_id, id', ['post' => $post]) as $userPost) { $this->clusterer->assign((int) $userPost); }
        foreach ($publication->reposts as $reference) {
            $this->db->executeStatement('INSERT INTO post_repost_relations (post_id, owner_id, external_id) VALUES (:post, :owner, :external) ON CONFLICT DO NOTHING', ['post' => $post, 'owner' => $reference['owner_id'], 'external' => $reference['post_id']]);
        }
    }
}
