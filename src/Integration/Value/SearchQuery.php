<?php

declare(strict_types=1);

namespace App\Integration\Value;

final readonly class SearchQuery
{
    public function __construct(public int $id, public int $communityId, public string $expression, public bool $exactMatch = true)
    {
        if ($id < 1 || $communityId < 1 || trim($expression) === '') { throw new \InvalidArgumentException('Invalid search query.'); }
    }
    public function parameters(): array { return ['owner_id' => -$this->communityId, 'filter' => 'owner', 'count' => 100, 'offset' => 0, 'extended' => 0]; }
}
