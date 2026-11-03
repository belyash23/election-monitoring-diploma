<?php

declare(strict_types=1);

namespace App\Integration\Value;

final readonly class Publication
{
    /** @param list<array{owner_id: int, post_id: int}> $reposts */
    public function __construct(public int $ownerId, public int $postId, public \DateTimeImmutable $publishedAt, public string $text, public array $reposts = [], public ?\DateTimeImmutable $editedAt = null, public bool $pinned = false) {}
    public function url(): string { return 'https://vk.com/wall'.$this->ownerId.'_'.$this->postId; }
}
