<?php

declare(strict_types=1);

namespace App\Workspace\Security;

use App\Workspace\Entity\Workspace;

interface OwnedByWorkspace
{
    public function getWorkspace(): Workspace;
}
