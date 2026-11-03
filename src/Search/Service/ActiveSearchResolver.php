<?php

declare(strict_types=1);

namespace App\Search\Service;

use App\Sources\Entity\UserSource;
use Doctrine\DBAL\Connection;

final class ActiveSearchResolver
{
    public function __construct(private Connection $db) {}

    /**
     * Configured active matches, one row per alias despite overlapping targets.
     * Source verification is an additional prerequisite for executing VK requests.
     * @return list<array{id: int, expression: string, expression_key: string, entity_id: int}>
     */
    public function forSource(UserSource $source): array
    {
        if (!$source->isMonitoringEnabled() || $source->getId() === null) {
            return [];
        }
        return $this->forSourceId($source->getId());
    }

    public function forSourceId(int $sourceId, bool $monitoring = true): array
    {
        return $this->db->fetchAllAssociative(<<<'SQL'
            SELECT a.id, a.expression, a.expression_key, a.entity_id, e.name AS entity_name, a.exact_match
            FROM watch_aliases a
            JOIN watch_entities e ON e.id = a.entity_id
            JOIN search_subscriptions r ON r.alias_id = a.id
            JOIN user_sources us ON us.id = :source AND us.workspace_id = e.workspace_id
            JOIN workspaces w ON w.id = us.workspace_id
            JOIN users u ON u.id = w.owner_id AND u.active = TRUE
            WHERE (:include_paused = TRUE OR us.monitoring_enabled = TRUE) AND e.active = TRUE AND a.active = TRUE
              AND (r.all_sources = TRUE
                OR EXISTS (SELECT 1 FROM search_subscription_sources d WHERE d.subscription_id = r.id AND d.user_source_id = :source)
                OR EXISTS (
                  SELECT 1 FROM search_subscription_groups t
                  JOIN source_groups g ON g.id = t.source_group_id AND g.workspace_id = us.workspace_id
                  JOIN source_group_members m ON m.source_group_id = g.id AND m.user_source_id = :source
                  WHERE t.subscription_id = r.id))
            ORDER BY a.id
            SQL, ['source' => $sourceId, 'include_paused'=>$monitoring?'false':'true']);
    }
}
