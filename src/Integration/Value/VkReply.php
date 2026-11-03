<?php

declare(strict_types=1);

namespace App\Integration\Value;

final readonly class VkReply
{
    /** @param list<int> $errorCodes */
    public function __construct(public mixed $data, public array $errorCodes, public int $logId, public int $bytes) {}
}
