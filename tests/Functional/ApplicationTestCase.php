<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

abstract class ApplicationTestCase extends WebTestCase
{
    protected KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $db = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        if (!str_ends_with((string) $db->fetchOne('SELECT current_database()'), '_test')) {
            throw new \RuntimeException('Tests may only reset the dedicated _test database.');
        }
        $db->executeStatement('TRUNCATE TABLE sources, audit_logs, workspaces, users, posts, post_contents, fingerprints, api_request_logs, telegram_bot_state RESTART IDENTITY CASCADE');
        $db->executeStatement('UPDATE integration_settings SET enabled = FALSE, interval_seconds = 86400, retention_days = 7, execute_enabled = FALSE, execute_signature = NULL, execute_verified_at = NULL, quota_accounting = NULL, observed_quota_units = NULL, blocked_reason = NULL, similarity_distance = 3, similarity_min_chars = 100, similarity_min_tokens = 12, similarity_length_ratio = 80');
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    protected function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function createUser(string $email = 'reader@example.test', array $roles = ['ROLE_USER'], bool $active = true): User
    {
        $user = (new User())->setEmail($email)->setDisplayName('Пользователь '.$email)->setRoles($roles)->setActive($active);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'test-password-1234'));
        $this->em()->persist($user);
        $this->em()->flush();
        return $user;
    }

    protected function logInThroughForm(string $email, string $password = 'test-password-1234'): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Войти', ['_username' => $email, '_password' => $password]);
    }
}
