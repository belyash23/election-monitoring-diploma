<?php

declare(strict_types=1);
namespace App\Crm\Service;

use Doctrine\DBAL\Connection;

final class ClusterActions
{
    public function __construct(private Connection $db, private MaterialActions $actions) {}
    private function posts(int $workspace, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === [] || count($ids) > 100 || min($ids) < 1) { throw new \DomainException('Выберите от 1 до 100 публикаций.'); }
        $rows = [];
        foreach ($ids as $id) { $rows[] = $this->actions->target($workspace, 'post', $id); }
        return $rows;
    }
    public function create(int $workspace, array $ids): int
    {
        return $this->actions->transaction($workspace, function () use ($workspace, $ids): int {
            $posts = $this->posts($workspace, $ids);
            $anchor = $this->db->fetchOne('SELECT v.fingerprint_id FROM posts p JOIN post_versions v ON v.id = p.latest_version_id WHERE p.id = :id', ['id' => $posts[0]['post_id']]);
            if (!$anchor) { throw new \DomainException('Сначала постройте отпечатки публикации.'); }
            $id = (int) $this->db->fetchOne("INSERT INTO publication_clusters (workspace_id, anchor_fingerprint_id, manual_protected, created_at, updated_at) VALUES (:workspace, :anchor, TRUE, CURRENT_TIMESTAMP AT TIME ZONE 'UTC', CURRENT_TIMESTAMP AT TIME ZONE 'UTC') RETURNING id", ['workspace' => $workspace, 'anchor' => $anchor]);
            $this->moveRows($workspace, $posts, $id);
            $this->actions->log($workspace, 'cluster', $id, 'cluster.created', ['posts' => array_column($posts, 'id')]);
            return $id;
        });
    }
    public function move(int $workspace, array $ids, ?int $cluster): void
    {
        $this->actions->transaction($workspace, function () use ($workspace, $ids, $cluster) {
            $posts = $this->posts($workspace, $ids);
            if ($cluster !== null) { $this->actions->target($workspace, 'cluster', $cluster, true); }
            $this->moveRows($workspace, $posts, $cluster);
        });
    }
    private function moveRows(int $workspace, array $posts, ?int $cluster): void
    {
        $affected = $cluster ? [$cluster] : [];
        foreach ($posts as $post) {
            if ($post['cluster_id']) { $affected[] = (int) $post['cluster_id']; }
            $this->db->executeStatement('UPDATE user_posts SET cluster_id = :cluster, grouping_locked = TRUE WHERE id = :id AND workspace_id = :workspace', ['cluster' => $cluster, 'id' => $post['id'], 'workspace' => $workspace]);
            $details = ['post' => $post['id'], 'from' => $post['cluster_id'], 'to' => $cluster];
            $this->actions->log($workspace, 'post', (int) $post['id'], 'post.moved', $details);
            foreach (array_unique(array_filter([$post['cluster_id'], $cluster])) as $group) { $this->actions->log($workspace, 'cluster', (int) $group, 'post.moved', $details); }
        }
        foreach (array_unique($affected) as $id) {
            $this->actions->protect($workspace, $id);
            $this->repair($workspace, $id);
        }
    }
    private function repair(int $workspace, int $id): void
    {
        $current = $this->actions->target($workspace, 'cluster', $id);
        $representative = $this->db->fetchOne('SELECT id FROM user_posts WHERE workspace_id = :workspace AND cluster_id = :id ORDER BY (id = :current) DESC, id LIMIT 1', ['workspace' => $workspace, 'id' => $id, 'current' => $current['representative_user_post_id'] ?? 0]);
        $this->db->executeStatement('UPDATE publication_clusters SET representative_user_post_id = :post WHERE id = :id AND workspace_id = :workspace', ['post' => $representative ?: null, 'id' => $id, 'workspace' => $workspace]);
    }
    public function merge(int $workspace, int $source, int $target): void
    {
        if ($source === $target) { throw new \DomainException('Выберите другой кластер.'); }
        $this->actions->transaction($workspace, function () use ($workspace, $source, $target) {
            $this->actions->target($workspace, 'cluster', $source, true); $this->actions->target($workspace, 'cluster', $target, true);
            // No 100-member cap for a whole-cluster merge.
            $this->actions->protect($workspace, $source); $this->actions->protect($workspace, $target);
            $this->logMembers($workspace, $source, $target);
            $this->db->executeStatement('UPDATE user_posts SET cluster_id = :target, grouping_locked = TRUE WHERE cluster_id = :source AND workspace_id = :workspace', ['target' => $target, 'source' => $source, 'workspace' => $workspace]);
            $this->archive($workspace, $source);
            $this->repair($workspace, $target);
            foreach ([$source, $target] as $id) { $this->actions->log($workspace, 'cluster', $id, 'cluster.merged', ['from' => $source, 'to' => $target]); }
        });
    }
    public function representative(int $workspace, int $cluster, int $post): void
    {
        $this->actions->transaction($workspace, function () use ($workspace, $cluster, $post) {
            $this->actions->target($workspace, 'cluster', $cluster, true);
            $entry = $this->actions->target($workspace, 'post', $post);
            if ($entry['cluster_id'] !== $cluster) { throw new \DomainException('Публикация не входит в этот кластер.'); }
            $this->actions->protect($workspace, $cluster);
            $this->db->executeStatement('UPDATE publication_clusters SET representative_user_post_id = :post WHERE id = :id AND workspace_id = :workspace', ['post' => $post, 'id' => $cluster, 'workspace' => $workspace]);
            $this->actions->log($workspace, 'cluster', $cluster, 'representative.changed', ['post' => $post]);
        });
    }
    public function remove(int $workspace, int $cluster): void
    {
        $this->actions->transaction($workspace, function () use ($workspace, $cluster) {
            $this->actions->target($workspace, 'cluster', $cluster, true);
            $this->logMembers($workspace, $cluster, null);
            $this->db->executeStatement('UPDATE user_posts SET cluster_id = NULL, grouping_locked = TRUE WHERE cluster_id = :id AND workspace_id = :workspace', ['id' => $cluster, 'workspace' => $workspace]);
            $this->actions->protect($workspace, $cluster); $this->archive($workspace, $cluster);
            $this->actions->log($workspace, 'cluster', $cluster, 'cluster.deleted');
        });
    }
    public function deletePost(int $workspace, int $post): void
    {
        $this->db->transactional(function () use ($workspace, $post): void {
            // Use the same lock order as publication storage and retention cleanup.
            $this->db->executeQuery('SELECT pg_advisory_xact_lock(7302, 1)');
            $this->actions->transaction($workspace, function () use ($workspace, $post): void {
                $entry = $this->actions->target($workspace, 'post', $post);
                $this->db->executeStatement('UPDATE publication_clusters SET edited_text = NULL, edited_text_user_post_id = NULL WHERE workspace_id = :workspace AND edited_text_user_post_id = :post', ['workspace' => $workspace, 'post' => $post]);
                $this->db->executeStatement('DELETE FROM user_posts WHERE id = :id AND workspace_id = :workspace', ['id' => $post, 'workspace' => $workspace]);
                if ($entry['cluster_id'] !== null) {
                    $cluster = (int) $entry['cluster_id'];
                    $current = $this->actions->target($workspace, 'cluster', $cluster);
                    $members = $this->db->fetchFirstColumn('SELECT id FROM user_posts WHERE workspace_id = :workspace AND cluster_id = :id ORDER BY id LIMIT 2', ['workspace' => $workspace, 'id' => $cluster]);
                    if ($members === [] || (count($members) < 2 && !$current['manual_protected'])) {
                        $this->db->executeStatement('UPDATE user_posts SET cluster_id = NULL WHERE workspace_id = :workspace AND cluster_id = :id', ['workspace' => $workspace, 'id' => $cluster]);
                        $this->archive($workspace, $cluster);
                    } else { $this->repair($workspace, $cluster); }
                    $this->actions->log($workspace, 'cluster', $cluster, 'post.deleted', ['post' => $post]);
                }
                $this->actions->log($workspace, 'post', $post, 'post.deleted');
            });
        });
    }
    private function logMembers(int $workspace, int $source, ?int $target): void
    {
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO crm_operations (workspace_id, target_kind, target_id, action, details, created_at)
            SELECT workspace_id, 'post', id, 'post.moved',
              jsonb_build_object('post', id, 'from', cluster_id, 'to', CAST(:target AS INTEGER)), CURRENT_TIMESTAMP AT TIME ZONE 'UTC'
            FROM user_posts WHERE workspace_id = :workspace AND cluster_id = :source
            SQL, ['workspace' => $workspace, 'source' => $source, 'target' => $target]);
    }

    private function archive(int $workspace, int $id): void
    {
        $this->db->executeStatement("UPDATE publication_clusters SET archived_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC', representative_user_post_id = NULL WHERE id = :id AND workspace_id = :workspace", ['id' => $id, 'workspace' => $workspace]);
    }
}
