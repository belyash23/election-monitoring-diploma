<?php

declare(strict_types=1);

namespace App\Workspace\Security;

use App\Identity\Entity\User;
use App\Workspace\Entity\Workspace;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

final class WorkspaceVoter extends Voter
{
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === 'WORKSPACE_ACCESS' && $subject instanceof Workspace;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();

        return $user instanceof User && $user->isActive()
            && $user->getId() !== null && $user->getId() === $subject->getOwner()->getId();
    }
}
