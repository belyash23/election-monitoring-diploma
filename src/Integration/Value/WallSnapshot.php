<?php

declare(strict_types=1);
namespace App\Integration\Value;

/** Transient API page. Never serialize this value into Messenger or logs. */
final readonly class WallSnapshot
{
    /** @param list<Publication> $posts @param list<int> $deletedIds */
    public function __construct(public int $communityId, public array $posts, public array $deletedIds = [], public bool $complete = false) {}
}
