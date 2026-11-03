<?php

declare(strict_types=1);

namespace App\Tests\Functional;

final class AuthenticationTest extends ApplicationTestCase
{
    public function testAnonymousRequestsRequireLogin(): void
    {
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/admin/user');
        self::assertResponseRedirects('/login');
    }

    public function testSuccessfulLoginWithCaseInsensitiveEmailAndCsrfProtectedLogout(): void
    {
        $user = $this->createUser();
        $this->logInThroughForm('READER@example.test');
        self::assertResponseRedirects('/publications');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Лента');
        $this->client->submitForm('Выйти');
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/profile');
        self::assertResponseRedirects('/login');
    }

    public function testIncorrectPasswordDoesNotAuthenticate(): void
    {
        $this->createUser();
        $this->logInThroughForm('reader@example.test', 'wrong-password');
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorExists('[role="alert"]');
        $this->client->request('GET', '/profile');
        self::assertResponseRedirects('/login');
    }

    public function testLoginWithoutCsrfTokenIsRejected(): void
    {
        $this->createUser();
        $this->client->request('POST', '/login', ['_username' => 'reader@example.test', '_password' => 'test-password-1234']);
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/profile');
        self::assertResponseRedirects('/login');
    }

    public function testInactiveUserCannotLogIn(): void
    {
        $this->createUser(active: false);
        $this->logInThroughForm('reader@example.test');
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/profile');
        self::assertResponseRedirects('/login');
    }

    public function testDeactivationRevokesExistingSession(): void
    {
        $user = $this->createUser();
        $this->logInThroughForm($user->getEmail());
        self::assertResponseRedirects('/publications');
        $this->em()->getConnection()->executeStatement('UPDATE users SET active = FALSE WHERE id = :id', ['id' => $user->getId()]);
        $this->client->request('GET', '/profile');
        self::assertResponseRedirects('/login');
    }

    public function testRoleChangeRevokesExistingAdministrativeSession(): void
    {
        $user = $this->createUser(roles: ['ROLE_USER', 'ROLE_ADMIN']);
        $this->logInThroughForm($user->getEmail());
        self::assertResponseRedirects('/publications');
        $this->em()->getConnection()->executeStatement("UPDATE users SET roles = '[\"ROLE_USER\"]'::jsonb WHERE id = :id", ['id' => $user->getId()]);
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/login');
    }

    public function testRepeatedFailedLoginIsThrottledEvenWithCorrectPassword(): void
    {
        $this->createUser();
        for ($attempt = 0; $attempt < 6; ++$attempt) {
            $this->logInThroughForm('reader@example.test', 'incorrect');
        }
        $this->logInThroughForm('reader@example.test');
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/profile');
        self::assertResponseRedirects('/login');
    }
}
