<?php

declare(strict_types=1);
namespace App\Sources\Service;
use App\Shared\Text\TextKey;
use App\Sources\Value\SourceTags;
use Doctrine\DBAL\Connection;
final class SourceTagCatalog
{
    public function __construct(private Connection $db) {}
    public function choices(int $workspace): array
    {
        return $this->db->fetchFirstColumn('SELECT name FROM source_tags WHERE workspace_id = :workspace UNION SELECT tag FROM user_sources us, jsonb_array_elements_text(us.tags) tag WHERE us.workspace_id = :workspace ORDER BY name', ['workspace'=>$workspace]);
    }
    public function add(int $workspace, string $name): string
    {
        $tags = SourceTags::parse($name);
        if (count($tags)!==1) { throw new \DomainException('Введите один тег длиной до 120 символов.'); }
        return $this->db->fetchOne('INSERT INTO source_tags (workspace_id,name,name_key) VALUES (:workspace,:name,:key) ON CONFLICT (workspace_id,name_key) DO UPDATE SET name_key=EXCLUDED.name_key RETURNING name', ['workspace'=>$workspace,'name'=>$tags[0],'key'=>TextKey::of($tags[0])]);
    }
}
