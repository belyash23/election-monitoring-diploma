<?php

declare(strict_types=1);
namespace App\Integration\Value;

/** One wall snapshot request, independent of users and keyword expressions. */
final readonly class SourceFetch
{
    public function __construct(public int $id, public int $communityId)
    {
        if ($id < 1 || $communityId < 1) { throw new \InvalidArgumentException('Invalid source fetch.'); }
    }

    public function parameters(): array
    {
        return ['owner_id' => -$this->communityId, 'filter' => 'owner', 'count' => 100, 'offset' => 0, 'extended' => 0];
    }
}
