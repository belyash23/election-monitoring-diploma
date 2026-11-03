<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Entity\User;

final class ProfileTest extends ApplicationTestCase
{
    public function testUserCanSetTheirNameAndTimezone(): void
    {
        $user = $this->createUser();
        $id = $user->getId();
        $this->client->loginUser($user);
        $this->client->request('GET', '/profile');
        $this->client->submitForm('Сохранить', ['form[displayName]' => 'Наблюдатель', 'form[timezone]' => 'Asia/Yekaterinburg']);
        self::assertResponseRedirects('/profile', 303);
        $this->em()->clear();
        $updated = $this->em()->find(User::class, $id);
        self::assertSame('Наблюдатель', $updated->getDisplayName());
        self::assertSame('Asia/Yekaterinburg', $updated->getTimezone());
    }

    public function testProfileCannotBeUsedToChangeRoles(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/profile');
        $values = $crawler->selectButton('Сохранить')->form()->getPhpValues();
        $values['form']['roles'] = ['ROLE_USER', 'ROLE_ADMIN'];
        $this->client->request('POST', '/profile', $values);
        self::assertResponseStatusCodeSame(422);
        $this->em()->clear();
        self::assertSame(['ROLE_USER'], $this->em()->find(User::class, $user->getId())->getRoles());
    }
}
