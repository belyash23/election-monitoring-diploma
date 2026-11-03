<?php

declare(strict_types=1);
namespace App\Search\Service;

use App\Integration\Value\SearchQuery;
use App\Integration\Value\Publication;
use App\Publications\Service\TextNormalizer;
use Doctrine\DBAL\Connection;

/** Transient matching only: neither normalized texts nor tsvectors are persisted. */
final class KeywordMatcher
{
    public function __construct(private Connection $db, private TextNormalizer $normalizer) {}
    /** @param list<Publication> $posts @param list<SearchQuery> $queries */
    public function match(array $posts, array $queries): array
    {
        $documents = []; $byId = []; $found = []; $morphology = [];
        foreach ($posts as $i => $post) { $documents[] = ['id'=>$i, 'text'=>$this->normalizer->normalize($post->text)]; $byId[$i] = $post; }
        foreach ($queries as $query) {
            $found[$query->id] = []; $needle = $this->normalizer->normalize($query->expression);
            if ($needle === '') { continue; }
            if (!$query->exactMatch) { $morphology[] = ['id'=>$query->id, 'text'=>$needle]; continue; }
            foreach ($documents as $document) { if (str_contains($document['text'], $needle)) { $found[$query->id][] = $byId[$document['id']]; } }
        }
        if ($documents && $morphology) {
            $rows = $this->db->fetchAllAssociative(<<<'SQL'
                WITH documents AS MATERIALIZED (
                    SELECT id, to_tsvector('public.keyword_russian', text) AS words, to_tsvector('simple', text) AS literal
                    FROM jsonb_to_recordset(CAST(:documents AS jsonb)) AS d(id int, text text)
                ), keywords AS MATERIALIZED (
                    SELECT id, phraseto_tsquery('public.keyword_russian', text) AS words, phraseto_tsquery('simple', text) AS literal
                    FROM jsonb_to_recordset(CAST(:keywords AS jsonb)) AS k(id int, text text)
                ) SELECT d.id AS post_id, k.id AS query_id FROM documents d CROSS JOIN keywords k
                WHERE CASE WHEN numnode(k.words) = 0 THEN d.literal @@ k.literal ELSE d.words @@ k.words END
                ORDER BY d.id
                SQL, ['documents'=>json_encode($documents, JSON_THROW_ON_ERROR), 'keywords'=>json_encode($morphology, JSON_THROW_ON_ERROR)]);
            foreach ($rows as $row) { $found[(int)$row['query_id']][] = $byId[(int)$row['post_id']]; }
        }
        return $found;
    }
    public static function signature(string $text, bool $exact): string { return hash('sha256', $exact ? $text : "morphology:v1\0".$text); }
}
