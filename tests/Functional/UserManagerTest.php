<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Entity\User;
use App\Identity\Service\UserManager;

final class UserManagerTest extends ApplicationTestCase
{
    public function testLastActiveAdministratorCannotBeDeactivated(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $admin->setActive(false);
        $this->expectException(\DomainException::class);
        static::getContainer()->get(UserManager::class)->save($admin);
    }

    public function testLastActiveAdministratorCannotBeDemoted(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $admin->setRoles(['ROLE_USER']);
        $this->expectException(\DomainException::class);
        static::getContainer()->get(UserManager::class)->save($admin);
    }

    public function testLastActiveAdministratorCannotBeDeleted(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $this->expectException(\DomainException::class);
        static::getContainer()->get(UserManager::class)->delete($admin);
    }

    public function testUserDeletionRemovesWorkspaceAndKeepsSafeAuditRecord(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $user = $this->createUser();
        $id = $user->getId();
        $workspaceId = $user->getWorkspace()->getId();
        static::getContainer()->get(UserManager::class)->delete($user, $admin);
        self::assertFalse($this->em()->getConnection()->fetchOne('SELECT id FROM users WHERE id = :id', ['id' => $id]));
        self::assertFalse($this->em()->getConnection()->fetchOne('SELECT id FROM workspaces WHERE id = :id', ['id' => $workspaceId]));
        self::assertSame('user.deleted', $this->em()->getConnection()->fetchOne('SELECT action FROM audit_logs WHERE subject_id = :id', ['id' => $id]));
    }

    public function testDuplicateEmailCannotCreateAnotherAccount(): void
    {
        $this->createUser();
        $new = (new User())->setEmail('READER@example.test')->setDisplayName('Повтор')->setPlainPassword('test-password-1234');
        $this->expectException(\Symfony\Component\Validator\Exception\ValidationFailedException::class);
        static::getContainer()->get(UserManager::class)->save($new);
    }
}
