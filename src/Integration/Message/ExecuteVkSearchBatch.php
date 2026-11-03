<?php

declare(strict_types=1);
namespace App\Integration\Message;

use App\Shared\Message\AsyncMessageInterface;

final readonly class ExecuteVkSearchBatch implements AsyncMessageInterface
{
    /** Only database identifiers cross the queue boundary. */
    public function __construct(public array $taskIds) {}
}
