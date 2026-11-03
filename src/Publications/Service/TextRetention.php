<?php

declare(strict_types=1);
namespace App\Publications\Service;

use App\Integration\Service\IntegrationControl;
use App\Workspace\Entity\Workspace;
use Doctrine\DBAL\Connection;

final class TextRetention
{
    public function __construct(private Connection $db, private IntegrationControl $control) {}

    public function clean(): int
    {
        return $this->db->transactional(function (): int {
            $this->db->executeQuery('SELECT pg_advisory_xact_lock(7302, 1)');
            $this->db->executeStatement(<<<'SQL'
                UPDATE user_posts SET expires_at = (
                  (first_seen_at AT TIME ZONE 'UTC' AT TIME ZONE retention_timezone + (:days * INTERVAL '1 day'))
                  AT TIME ZONE retention_timezone AT TIME ZONE 'UTC')
                SQL, ['days' => $this->control->retentionDays()]);
            // Lock each blob before checking grants; concurrent ingestion obtains the same lock.
            $count = 0;
            foreach ($this->db->fetchFirstColumn('SELECT id FROM post_contents WHERE body IS NOT NULL ORDER BY id') as $id) {
                $this->db->fetchOne('SELECT id FROM post_contents WHERE id = :id FOR UPDATE', ['id' => $id]);
                $count += $this->db->executeStatement(<<<'SQL'
                    UPDATE post_contents c SET body = NULL WHERE c.id = :id AND c.body IS NOT NULL
                    AND NOT EXISTS (SELECT 1 FROM post_versions v JOIN user_posts up ON up.post_id = v.post_id
                      WHERE v.content_id = c.id AND up.expires_at > CURRENT_TIMESTAMP AT TIME ZONE 'UTC')
                    SQL, ['id' => $id]);
            }
            $count += $this->db->executeStatement("UPDATE publication_clusters c SET edited_text=NULL, edited_text_user_post_id=NULL WHERE edited_text IS NOT NULL AND NOT EXISTS (SELECT 1 FROM user_posts up WHERE up.id=c.edited_text_user_post_id AND up.workspace_id=c.workspace_id AND up.cluster_id=c.id AND up.expires_at > CURRENT_TIMESTAMP AT TIME ZONE 'UTC')");
            return $count;
        });
    }

    public function clusterDisplay(Workspace $workspace, int $cluster): array
    {
        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT c.edited_text AS text, up.id AS source_id FROM publication_clusters c
            JOIN user_posts up ON up.id=c.edited_text_user_post_id AND up.workspace_id=c.workspace_id AND up.cluster_id=c.id
            WHERE c.id=:id AND c.workspace_id=:workspace AND c.edited_text IS NOT NULL
            AND up.expires_at > CURRENT_TIMESTAMP AT TIME ZONE 'UTC'
            SQL, ['id'=>$cluster,'workspace'=>$workspace->getId()]);
        if ($row) { return $row; }
        return $this->db->fetchAssociative(<<<'SQL'
            SELECT content.body AS text, up.id AS source_id FROM publication_clusters c
            JOIN user_posts up ON up.cluster_id=c.id AND up.workspace_id=c.workspace_id
            JOIN posts p ON p.id=up.post_id JOIN post_versions v ON v.id=p.latest_version_id
            JOIN post_contents content ON content.id=v.content_id
            WHERE c.id=:id AND c.workspace_id=:workspace
            AND up.expires_at > CURRENT_TIMESTAMP AT TIME ZONE 'UTC' AND content.body IS NOT NULL
            ORDER BY up.first_seen_at, up.id LIMIT 1
            SQL, ['id'=>$cluster,'workspace'=>$workspace->getId()]) ?: ['text'=>null,'source_id'=>null];
    }
    public function clusterText(Workspace $workspace, int $cluster): ?string { return $this->clusterDisplay($workspace,$cluster)['text']; }

    /** No ORM body getters: every text read passes the current workspace and deadline. */
    public function versions(Workspace $workspace, int $postId): array
    {
        return $this->db->fetchAllAssociative(<<<'SQL'
            SELECT v.id, v.previous_version_id, v.observed_at,
              CASE WHEN up.expires_at > CURRENT_TIMESTAMP AT TIME ZONE 'UTC' THEN c.body ELSE NULL END AS body
            FROM user_posts up JOIN post_versions v ON v.post_id = up.post_id JOIN post_contents c ON c.id = v.content_id
            WHERE up.workspace_id = :workspace AND up.post_id = :post ORDER BY v.id
            SQL, ['workspace' => $workspace->getId(), 'post' => $postId]);
    }
}
