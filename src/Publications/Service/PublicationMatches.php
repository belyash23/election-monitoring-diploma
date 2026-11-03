<?php

declare(strict_types=1);

namespace App\Publications\Service;

use Doctrine\DBAL\Connection;

final class PublicationMatches
{
    public function __construct(private Connection $db) {}

    public function forMaterial(int $workspace, string $kind, int $id): array
    {
        $target = match ($kind) {
            'post' => 'up.id',
            'cluster' => 'up.cluster_id',
            default => throw new \InvalidArgumentException('Неизвестный вид материала.'),
        };
        return $this->db->fetchAllAssociative(<<<'SQL'
            SELECT DISTINCT wa.id AS alias_id, wa.expression, we.id AS entity_id, we.name AS entity_name
            FROM post_search_matches pm
            JOIN user_posts up ON up.id = pm.user_post_id
            JOIN watch_aliases wa ON wa.id = pm.alias_id
            JOIN watch_entities we ON we.id = wa.entity_id
            WHERE up.workspace_id = :workspace AND we.workspace_id = :workspace AND
            SQL.' '.$target.' = :id ORDER BY we.name, we.id, wa.expression, wa.id', ['workspace' => $workspace, 'id' => $id]);
    }
}
