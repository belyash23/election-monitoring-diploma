<?php

declare(strict_types=1);

namespace App\Integration\Value;

final readonly class SearchOutcome
{
    /** @param list<Publication> $posts */
    public function __construct(public int $queryId, public array $posts = [], public ?VkFailure $failure = null, public ?WallSnapshot $snapshot = null) {}
}
