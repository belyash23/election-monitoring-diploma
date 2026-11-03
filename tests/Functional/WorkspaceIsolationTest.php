<?php

declare(strict_types=1);

namespace App\Tests\Functional;

final class WorkspaceIsolationTest extends ApplicationTestCase
{
    public function testUserCannotReadOrChangeAnotherWorkspace(): void
    {
        $owner = $this->createUser('owner@example.test');
        $other = $this->createUser('other@example.test');
        $this->client->loginUser($other);
        $url = '/workspace/'.$owner->getWorkspace()->getId();
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', $url, ['form' => ['name' => 'Hijacked']]);
        self::assertResponseStatusCodeSame(404);
        $this->em()->clear();
        self::assertSame('Моё рабочее пространство', $this->em()->find(\App\Identity\Entity\User::class, $owner->getId())->getWorkspace()->getName());
    }

    public function testAdministratorCannotReadAnotherWorkspace(): void
    {
        $owner = $this->createUser('owner@example.test');
        $admin = $this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $this->client->loginUser($admin);
        $this->client->request('GET', '/workspace/'.$owner->getWorkspace()->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testHomeRedirectsToFeedAndWorkspacePageIsRemoved(): void
    {
        $user = $this->createUser(); $this->client->loginUser($user);
        $this->client->request('GET', '/'); self::assertResponseRedirects('/publications');
        $this->client->request('GET', '/workspace/'.$user->getWorkspace()->getId()); self::assertResponseStatusCodeSame(404);
    }

    public function testWorkspaceUpdateWithoutCsrfDoesNotSave(): void
    {
        $user = $this->createUser();
        $id = $user->getWorkspace()->getId();
        $this->client->loginUser($user);
        $this->client->request('POST', '/workspace/'.$id, ['form' => ['name' => 'Changed']]);
        self::assertResponseStatusCodeSame(404);
        $this->em()->clear();
        self::assertSame('Моё рабочее пространство', $this->em()->find(\App\Workspace\Entity\Workspace::class, $id)->getName());
    }

    public function testRegularUserCannotAccessAdministrativeActions(): void
    {
        $this->client->loginUser($this->createUser());
        foreach (['/admin', '/admin/user', '/admin/user/new', '/admin/audit-log'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403);
        }
    }
}
