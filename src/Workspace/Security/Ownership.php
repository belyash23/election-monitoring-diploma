<?php

declare(strict_types=1);

namespace App\Workspace\Security;

use App\Workspace\Entity\Workspace;

final class Ownership
{
    public static function assert(Workspace $workspace, OwnedByWorkspace $resource): void
    {
        $owner = $resource->getWorkspace();
        if ($workspace !== $owner && ($workspace->getId() === null || $workspace->getId() !== $owner->getId())) {
            throw new \DomainException('Объект принадлежит другому рабочему пространству.');
        }
    }
}
