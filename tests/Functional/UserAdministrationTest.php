<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Entity\User;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class UserAdministrationTest extends ApplicationTestCase
{
    public function testAdministratorCreatesUserThroughFormWithHashedPasswordAndAudit(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/user/new');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="User"]')->form([
            'User[email]' => 'new@example.test', 'User[displayName]' => 'Новый пользователь',
            'User[roles]' => ['ROLE_USER'], 'User[timezone]' => 'Europe/Samara',
            'User[plainPassword]' => 'new-password-1234', 'User[active]' => true,
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects();
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => 'new@example.test']);
        self::assertNotNull($user);
        self::assertNotNull($user->getWorkspace()->getId());
        self::assertNotSame('new-password-1234', $user->getPassword());
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'new-password-1234'));
        $log = $this->em()->getConnection()->fetchAssociative("SELECT action, details::text FROM audit_logs WHERE subject_id = :id", ['id' => $user->getId()]);
        self::assertSame('user.created', $log['action']);
        self::assertStringNotContainsString('new-password', $log['details']);
    }

    public function testAdministratorCanDeactivateUserWithoutChangingPassword(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $user = $this->createUser();
        $hash = $user->getPassword();
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/user/'.$user->getId().'/edit');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="User"]')->form();
        $form['User[active]']->untick();
        self::assertSelectorNotExists('input[name="User[plainPassword]"]');
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->em()->clear();
        $updated = $this->em()->find(User::class, $user->getId());
        self::assertFalse($updated->isActive());
        self::assertSame($hash, $updated->getPassword());
    }

    public function testWeakPasswordIsRejectedByAdministrativeForm(): void
    {
        $this->client->loginUser($this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']));
        $crawler = $this->client->request('GET', '/admin/user/new');
        $form = $crawler->filter('form[name="User"]')->form([
            'User[email]' => 'new@example.test', 'User[displayName]' => 'Новый',
            'User[roles]' => ['ROLE_USER'], 'User[timezone]' => 'Europe/Samara',
            'User[plainPassword]' => 'short', 'User[active]' => true,
        ]);
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->em()->getRepository(User::class)->findOneBy(['email' => 'new@example.test']));
    }

    public function testAdminIndexDoesNotExposeWorkspacesOrPasswordHashes(): void
    {
        $owner = $this->createUser('owner@example.test');
        $owner->getWorkspace()->setName('PRIVATE WORKSPACE CONTENT');
        $this->em()->flush();
        $this->client->loginUser($this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']));
        $this->client->request('GET', '/admin/user');
        self::assertResponseIsSuccessful();
        $html = $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('PRIVATE WORKSPACE CONTENT', $html);
        self::assertStringNotContainsString($owner->getPassword(), $html);
        $this->client->request('GET', '/admin/audit-log');
        self::assertResponseIsSuccessful();
    }

    public function testAttemptToDisableLastAdministratorShowsAnErrorAndKeepsAccountActive(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $id = $admin->getId();
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/user/'.$id.'/edit');
        $form = $crawler->filter('form[name="User"]')->form();
        $form['User[active]']->untick();
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.notice.danger', 'последнего активного администратора');
        self::assertTrue($this->em()->find(User::class, $id)->isActive());
    }

    public function testAuditRecordsCannotBeEditedOrDeletedThroughAdministrativeRoutes(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $record = new \App\Audit\Entity\AuditLog($admin, 'test.action', $admin->getId());
        $this->em()->persist($record);
        $this->em()->flush();
        $id = $record->getId();
        $this->client->loginUser($admin);
        $this->client->request('GET', '/admin/audit-log/'.$id.'/edit');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/audit-log/'.$id.'/delete');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_logs WHERE id = :id', ['id' => $id]));
    }

    public function testAdministratorDemotingTheirOwnAccountLosesExistingAdministrativeSession(): void
    {
        $this->createUser('other-admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $admin = $this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/user/'.$admin->getId().'/edit');
        $form = $crawler->filter('form[name="User"]')->form();
        $form['User[roles][1]']->untick();
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/login');
        $this->em()->clear();
        self::assertSame(['ROLE_USER'], $this->em()->find(User::class, $admin->getId())->getRoles());
    }

    public function testAdministratorDisablingTheirOwnAccountLosesExistingSession(): void
    {
        $this->createUser('other-admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $admin = $this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/user/'.$admin->getId().'/edit');
        $form = $crawler->filter('form[name="User"]')->form();
        $form['User[active]']->untick();
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->client->request('GET', '/profile');
        self::assertResponseRedirects('/login');
        $this->em()->clear();
        self::assertFalse($this->em()->find(User::class, $admin->getId())->isActive());
    }
    public function testPasswordCannotBeChangedByForgingEditForm(): void
    {
        $user = $this->createUser(); $hash = $user->getPassword();
        $this->client->loginUser($this->createUser('admin@example.test', ['ROLE_ADMIN']));
        $crawler = $this->client->request('GET', '/admin/user/'.$user->getId().'/edit');
        $values = $crawler->filter('form[name="User"]')->form()->getPhpValues();
        $values['User']['plainPassword'] = 'unexpected-password-1234';
        $this->client->request('POST', '/admin/user/'.$user->getId().'/edit', $values);
        self::assertResponseStatusCodeSame(422);
        $this->em()->clear(); self::assertSame($hash, $this->em()->find(User::class, $user->getId())->getPassword());
    }

}
