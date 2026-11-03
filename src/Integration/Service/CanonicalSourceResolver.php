<?php

declare(strict_types=1);
namespace App\Integration\Service;

use App\Integration\Value\PublicCommunity;
use Doctrine\DBAL\Connection;

final class CanonicalSourceResolver
{
    public function __construct(private Connection $db) {}

    public function resolve(int $sourceId, PublicCommunity $community): int
    {
        return $this->db->transactional(function () use ($sourceId, $community): int {
            $this->db->executeQuery('SELECT pg_advisory_xact_lock(7301, :id)', ['id' => $community->id]);
            $canonical = (int) $this->db->fetchOne(<<<'SQL'
                INSERT INTO sources (identity_key, url, vk_id, screen_name, verified, verified_at, official_name)
                VALUES (:key, :url, :vk, :screen, TRUE, CURRENT_TIMESTAMP AT TIME ZONE 'UTC', :name)
                ON CONFLICT (identity_key) DO UPDATE SET verified = TRUE, verified_at = EXCLUDED.verified_at,
                  official_name = EXCLUDED.official_name, screen_name = EXCLUDED.screen_name
                RETURNING id
                SQL, ['key' => 'group:'.$community->id, 'url' => 'https://vk.com/club'.$community->id, 'vk' => $community->id, 'screen' => $community->screenName, 'name' => $community->name]);
            if ($sourceId === $canonical) { return $canonical; }
            $this->db->executeStatement('UPDATE sources canonical SET next_check_at = GREATEST(canonical.next_check_at, old.next_check_at) FROM sources old WHERE canonical.id = :canonical AND old.id = :old', ['canonical' => $canonical, 'old' => $sourceId]);
            foreach ($this->db->fetchAllAssociative('SELECT id, workspace_id FROM user_sources WHERE source_id = :old ORDER BY id FOR UPDATE', ['old' => $sourceId]) as $entry) {
                $existing = $this->db->fetchOne('SELECT id FROM user_sources WHERE source_id = :canonical AND workspace_id = :workspace FOR UPDATE', ['canonical' => $canonical, 'workspace' => $entry['workspace_id']]);
                if (!$existing) {
                    $this->db->executeStatement('UPDATE user_sources SET source_id = :source WHERE id = :id', ['source' => $canonical, 'id' => $entry['id']]);
                    continue;
                }
                $params = ['old' => $entry['id'], 'new' => $existing];
                $this->db->executeStatement('INSERT INTO source_group_members (user_source_id, source_group_id) SELECT :new, source_group_id FROM source_group_members WHERE user_source_id = :old ON CONFLICT DO NOTHING', $params);
                $this->db->executeStatement('INSERT INTO search_subscription_sources (subscription_id, user_source_id) SELECT subscription_id, :new FROM search_subscription_sources WHERE user_source_id = :old ON CONFLICT DO NOTHING', $params);
                // Keep both histories, but only one active run for the merged registry entry.
                if ($this->db->fetchOne("SELECT 1 FROM search_runs WHERE user_source_id = :new AND state IN ('pending','searching')", ['new' => $existing])) {
                    $this->db->executeStatement("UPDATE search_runs SET state = 'superseded', completed_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE user_source_id = :old AND state IN ('pending','searching')", ['old' => $entry['id']]);
                }
                $this->db->executeStatement('UPDATE search_runs SET user_source_id = :new WHERE user_source_id = :old', $params);
                $this->db->executeStatement('DELETE FROM user_sources WHERE id = :old', ['old' => $entry['id']]);
            }
            $this->db->executeStatement('UPDATE sources SET canonical_source_id = :canonical, vk_id = NULL, verified = FALSE WHERE id = :old', ['canonical' => $canonical, 'old' => $sourceId]);
            return $canonical;
        });
    }
}
