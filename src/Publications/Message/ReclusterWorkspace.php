<?php

declare(strict_types=1);
namespace App\Publications\Message;

use App\Shared\Message\AsyncMessageInterface;

final readonly class ReclusterWorkspace implements AsyncMessageInterface
{
    public function __construct(public int $workspaceId, public int $afterId = 0) {}
}
