<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Command\CreateAdminCommand;
use App\Identity\Entity\User;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class CreateAdminCommandTest extends ApplicationTestCase
{
    public function testCommandCreatesAnAdministratorWithWorkspaceAndAudit(): void
    {
        $command = new CommandTester(static::getContainer()->get(CreateAdminCommand::class));
        $command->setInputs(['bootstrap-password-1234']);
        $command->execute(['email' => 'admin@example.test', '--name' => 'Администратор']);
        $command->assertCommandIsSuccessful();
        self::assertStringNotContainsString('bootstrap-password-1234', $command->getDisplay());
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => 'admin@example.test']);
        self::assertNotNull($user);
        self::assertContains('ROLE_ADMIN', $user->getRoles());
        self::assertNotNull($user->getWorkspace()->getId());
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'bootstrap-password-1234'));
        self::assertSame('console', $this->em()->getConnection()->fetchOne('SELECT actor_label FROM audit_logs'));
    }

    public function testNonInteractiveCommandRequiresExplicitStdinOption(): void
    {
        $command = new CommandTester(static::getContainer()->get(CreateAdminCommand::class));
        $exitCode = $command->execute(['email' => 'admin@example.test'], ['interactive' => false]);
        self::assertSame(Command::INVALID, $exitCode);
        self::assertSame(0, $this->em()->getRepository(User::class)->count([]));
    }
}
