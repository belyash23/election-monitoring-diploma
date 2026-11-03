<?php

declare(strict_types=1);

namespace App\Identity\Service;

use App\Audit\Entity\AuditLog;
use App\Identity\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class UserManager
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserPasswordHasherInterface $hasher,
        private ValidatorInterface $validator,
    ) {}

    public function save(User $user, ?User $actor = null): void
    {
        $violations = $this->validator->validate($user);
        if (count($violations) > 0) {
            throw new ValidationFailedException($user, $violations);
        }

        $this->em->wrapInTransaction(function () use ($user, $actor): void {
            $this->lockAdministrators();
            $this->protectLastAdministrator($user, false);
            $isNew = $user->getId() === null;
            if ($user->getPlainPassword() !== null && $user->getPlainPassword() !== '') {
                $user->setPassword($this->hasher->hashPassword($user, $user->getPlainPassword()));
            }
            $user->setPlainPassword(null);
            $this->em->persist($user);
            $this->em->flush();
            $this->em->persist(new AuditLog($actor, $isNew ? 'user.created' : 'user.updated', $user->getId(), [
                'active' => $user->isActive(), 'roles' => $user->getRoles(),
            ]));
        });
    }

    public function delete(User $user, ?User $actor = null): void
    {
        $this->em->wrapInTransaction(function () use ($user, $actor): void {
            $this->lockAdministrators();
            $this->protectLastAdministrator($user, true);
            if ($user->getId() === $actor?->getId()) {
                throw new \DomainException('Удаление текущей административной учётной записи запрещено.');
            }
            $this->em->persist(new AuditLog($actor, 'user.deleted', $user->getId()));
            $this->em->remove($user);
        });
    }

    private function lockAdministrators(): void
    {
        // Serialize changes to the administrator set across concurrent requests.
        $this->em->getConnection()->executeQuery('SELECT pg_advisory_xact_lock(735194, 1)');
    }

    private function protectLastAdministrator(User $user, bool $deleting): void
    {
        if ($user->getId() === null || (!$deleting && $user->isActive() && in_array('ROLE_ADMIN', $user->getRoles(), true))) {
            return;
        }

        $connection = $this->em->getConnection();
        $wasAdmin = $connection->fetchOne("SELECT COUNT(*) FROM users WHERE id = :id AND active = TRUE AND roles @> '[\"ROLE_ADMIN\"]'::jsonb", ['id' => $user->getId()]);
        $others = $connection->fetchOne("SELECT COUNT(*) FROM users WHERE id <> :id AND active = TRUE AND roles @> '[\"ROLE_ADMIN\"]'::jsonb", ['id' => $user->getId()]);
        if ((int) $wasAdmin > 0 && (int) $others === 0) {
            // Editing one's own account also mutates the User held by the security
            // token. Restore persisted state before rejecting the operation.
            $this->em->refresh($user);
            $user->setPlainPassword(null);
            throw new \DomainException('Нельзя удалить, отключить или понизить роль последнего активного администратора.');
        }
    }
}
