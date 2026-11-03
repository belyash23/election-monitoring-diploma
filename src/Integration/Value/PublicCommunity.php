<?php

declare(strict_types=1);

namespace App\Integration\Value;

final readonly class PublicCommunity
{
    public function __construct(public int $id, public string $name, public string $screenName) {}
}
