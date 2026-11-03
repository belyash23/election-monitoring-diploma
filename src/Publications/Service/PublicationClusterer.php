<?php

declare(strict_types=1);
namespace App\Publications\Service;

use App\Integration\Service\IntegrationControl;
use Doctrine\DBAL\Connection;

/** Incremental nearest-anchor grouping; an anchor never changes with the text of a post. */
final class PublicationClusterer
{
    public function __construct(private Connection $db, private TextFingerprinter $fingerprinter, private IntegrationControl $control) {}

    public function assign(int $userPost): void
    {
        $this->db->transactional(function () use ($userPost): void {
            $workspace = $this->db->fetchOne('SELECT workspace_id FROM user_posts WHERE id = :id', ['id' => $userPost]);
            if (!$workspace) { return; }
            $this->db->executeQuery('SELECT pg_advisory_xact_lock(7303, :workspace)', ['workspace' => $workspace]);
            $entry = $this->db->fetchAssociative(<<<'SQL'
                SELECT up.id AS user_post_id, up.workspace_id, up.cluster_id, up.grouping_locked, f.*
                FROM user_posts up JOIN posts p ON p.id = up.post_id JOIN post_versions v ON v.id = p.latest_version_id
                JOIN fingerprints f ON f.id = v.fingerprint_id WHERE up.id = :id
                SQL, ['id' => $userPost]);
            if (!$entry || $entry['grouping_locked']) { return; }
            $settings = $this->control->settings();
            if ($entry['cluster_id']) {
                $cluster = $this->db->fetchAssociative('SELECT (c.manual_protected OR EXISTS (SELECT 1 FROM user_posts locked WHERE locked.cluster_id = c.id AND locked.grouping_locked = TRUE)) AS manual_protected, f.* FROM publication_clusters c JOIN fingerprints f ON f.id = c.anchor_fingerprint_id WHERE c.id = :id AND c.workspace_id = :workspace', ['id' => $entry['cluster_id'], 'workspace' => $workspace]);
                if ($cluster && ($cluster['manual_protected'] || $this->score($entry, $cluster, $settings) !== null)) { return; }
                $this->db->executeStatement('UPDATE user_posts SET cluster_id = NULL WHERE id = :id', ['id' => $userPost]);
                $this->repair((int) $entry['cluster_id']);
            }
            if ($entry['char_count'] === 0) { return; }
            [$predicate, $params] = $this->candidateQuery($entry, (int) $workspace);
            $clusters = $this->db->iterateAssociative('SELECT c.id AS cluster_id, f.* FROM publication_clusters c JOIN fingerprints f ON f.id = c.anchor_fingerprint_id WHERE c.workspace_id = :workspace AND c.archived_at IS NULL AND c.manual_protected = FALSE AND NOT EXISTS (SELECT 1 FROM user_posts locked WHERE locked.cluster_id = c.id AND locked.grouping_locked = TRUE) AND '.$predicate, $params);
            $best = null; $bestScore = PHP_INT_MAX;
            foreach ($clusters as $candidate) {
                $score = $this->score($entry, $candidate, $settings);
                if ($score !== null && ($score < $bestScore || ($score === $bestScore && $candidate['cluster_id'] < $best))) { $bestScore = $score; $best = (int) $candidate['cluster_id']; }
            }
            if ($best !== null) {
                $this->db->executeStatement('UPDATE user_posts SET cluster_id = :cluster WHERE id = :id', ['cluster' => $best, 'id' => $userPost]);
                $this->repair($best); return;
            }
            $params['id'] = $userPost;
            $singletons = $this->db->iterateAssociative(<<<'SQL'
                SELECT up.id AS candidate_id, f.* FROM user_posts up JOIN posts p ON p.id = up.post_id
                JOIN post_versions v ON v.id = p.latest_version_id JOIN fingerprints f ON f.id = v.fingerprint_id
                WHERE up.workspace_id = :workspace AND up.cluster_id IS NULL AND up.grouping_locked = FALSE AND up.id <> :id AND
                SQL.' '.$predicate, $params);
            $candidatePost = null; $candidateFingerprint = null; $bestScore = PHP_INT_MAX;
            foreach ($singletons as $candidate) {
                $score = $this->score($entry, $candidate, $settings);
                if ($score !== null && ($score < $bestScore || ($score === $bestScore && $candidate['candidate_id'] < $candidatePost))) {
                    $bestScore = $score; $candidatePost = (int) $candidate['candidate_id']; $candidateFingerprint = (int) $candidate['id'];
                }
            }
            if ($candidatePost === null) { return; }
            $cluster = $this->db->fetchOne(<<<'SQL'
                INSERT INTO publication_clusters (workspace_id, anchor_fingerprint_id, representative_user_post_id, manual_protected, created_at, updated_at)
                VALUES (:workspace, :anchor, :representative, FALSE, CURRENT_TIMESTAMP AT TIME ZONE 'UTC', CURRENT_TIMESTAMP AT TIME ZONE 'UTC') RETURNING id
                SQL, ['workspace' => $workspace, 'anchor' => $candidateFingerprint, 'representative' => $candidatePost]);
            $this->db->executeStatement('UPDATE user_posts SET cluster_id = :cluster WHERE id IN (:a, :b) AND workspace_id = :workspace', ['cluster' => $cluster, 'a' => $candidatePost, 'b' => $userPost, 'workspace' => $workspace]);
        });
    }

    /** Exposed for controlled per-workspace rebuilds; manual decisions are immutable here. */
    public function resetAutomatic(int $workspace): void
    {
        $this->db->transactional(function () use ($workspace): void {
            $this->db->executeQuery('SELECT pg_advisory_xact_lock(7303, :workspace)', ['workspace' => $workspace]);
            $this->db->executeStatement('UPDATE user_posts SET cluster_id = NULL WHERE workspace_id = :workspace AND grouping_locked = FALSE AND cluster_id IN (SELECT c.id FROM publication_clusters c WHERE c.workspace_id = :workspace AND c.archived_at IS NULL AND c.manual_protected = FALSE AND NOT EXISTS (SELECT 1 FROM user_posts locked WHERE locked.cluster_id = c.id AND locked.grouping_locked = TRUE))', ['workspace' => $workspace]);
            $this->db->executeStatement('DELETE FROM publication_clusters c WHERE c.workspace_id = :workspace AND c.archived_at IS NULL AND c.manual_protected = FALSE AND NOT EXISTS (SELECT 1 FROM user_posts up WHERE up.cluster_id = c.id)', ['workspace' => $workspace]);
        });
    }

    private function score(array $a, array $b, array $s): ?int
    {
        if ($a['algorithm_version'] !== $b['algorithm_version'] || $a['char_count'] === 0 || $b['char_count'] === 0) { return null; }
        if (hash_equals($a['sha256'], $b['sha256'])) { return -1; }
        if (min($a['char_count'], $b['char_count']) < $s['similarity_min_chars'] || min($a['token_count'], $b['token_count']) < $s['similarity_min_tokens']
            || min($a['char_count'], $b['char_count']) * 100 < max($a['char_count'], $b['char_count']) * $s['similarity_length_ratio']) { return null; }
        $distance = $this->fingerprinter->distance($a['sim_hash'], $b['sim_hash']);
        return $distance <= $s['similarity_distance'] ? $distance : null;
    }

    private function candidateQuery(array $entry, int $workspace): array
    {
        $parts = []; $params = ['workspace' => $workspace, 'version' => $entry['algorithm_version'], 'sha' => $entry['sha256']];
        for ($i = 0; $i < 8; ++$i) { $parts[] = 'f.band'.$i.' = :b'.$i; $params['b'.$i] = $entry['band'.$i]; }
        return ['f.algorithm_version = :version AND (f.sha256 = :sha OR ('.implode(' OR ', $parts).'))', $params];
    }

    private function repair(int $cluster): void
    {
        $members = $this->db->fetchFirstColumn('SELECT id FROM user_posts WHERE cluster_id = :id ORDER BY id LIMIT 2', ['id' => $cluster]);
        if (count($members) < 2) {
            $this->db->executeStatement('UPDATE user_posts SET cluster_id = NULL WHERE cluster_id = :id', ['id' => $cluster]);
            $this->db->executeStatement('DELETE FROM publication_clusters WHERE id = :id AND manual_protected = FALSE', ['id' => $cluster]);
        } else { $this->db->executeStatement("UPDATE publication_clusters SET representative_user_post_id = :representative, updated_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE id = :id AND manual_protected = FALSE", ['representative' => $members[0], 'id' => $cluster]); }
    }
}
