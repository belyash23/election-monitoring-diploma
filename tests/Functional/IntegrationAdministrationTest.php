<?php

declare(strict_types=1);
namespace App\Tests\Functional;

use App\Integration\Service\ApiStatistics;
use App\Integration\Service\VkConfiguration;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class IntegrationAdministrationTest extends ApplicationTestCase
{
    use SourceFixtures;

    public function testUserCannotReadTechnicalStatisticsOrChangeSettings(): void
    {
        $user = $this->createUser(); $this->client->loginUser($user);
        $this->client->request('GET', '/admin/integration'); self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/integration', ['form' => ['enabled' => '1']]); self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/integration/failed/1/retry'); self::assertResponseStatusCodeSame(403);
    }

    public function testStatisticsAndTasksDoNotExposeWorkspaceContent(): void
    {
        $owner = $this->createUser(); $source = $this->source($owner); $alias = $this->alias($this->watchEntity($owner), 'PRIVATE_EXPRESSION');
        $source->setName('PRIVATE_SOURCE'); $alias->getSubscription()->addSource($source); $this->em()->flush();
        static::getContainer()->get(\App\Integration\Service\SearchPlanner::class)->request($source->getId());
        $statistics = static::getContainer()->get(ApiStatistics::class);
        $statistics->record('wall.search', 15, 200, 'success', null, 0);
        $log = $statistics->record('execute', 20, 200, 'success', null, 25); $statistics->nested($log, [6], 1);
        $admin = $this->createUser('admin@example.test', ['ROLE_ADMIN']); $this->client->loginUser($admin); $this->client->request('GET', '/admin/integration');
        self::assertResponseIsSuccessful(); self::assertSelectorTextContains('h1', 'Интеграция VK');
        $body = $this->client->getResponse()->getContent(); self::assertStringContainsString('wall.search', $body); self::assertStringContainsString('25', $body);
        self::assertStringNotContainsString('PRIVATE_EXPRESSION', $body); self::assertStringNotContainsString('PRIVATE_SOURCE', $body); self::assertStringNotContainsString($owner->getEmail(), $body);
    }

    public function testSettingsAreValidatedAuditedAndCannotEnableWithoutToken(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_ADMIN']); $this->client->loginUser($admin);
        $this->client->request('GET', '/admin/integration');
        $this->client->submitForm('Сохранить настройки', ['form[interval]' => 43200, 'form[retention]' => 5]);
        self::assertResponseRedirects('/admin/integration', 303);
        self::assertSame(43200, $this->em()->getConnection()->fetchOne('SELECT interval_seconds FROM integration_settings'));
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_logs WHERE action = 'integration.settings'"));
        $this->client->followRedirect(); self::assertSelectorNotExists('input[name="form[enabled]"]');
        $control = new CommandTester((new Application(static::$kernel))->find('app:vk:control'));
        self::assertSame(2, $control->execute(['--enable' => true])); self::assertFalse($this->em()->getConnection()->fetchOne('SELECT enabled FROM integration_settings'));
        $this->client->request('GET', '/admin/integration'); $this->client->submitForm('Сохранить настройки', ['form[interval]' => 1]); self::assertResponseStatusCodeSame(422);
    }

    public function testDatePeriodRejectsMalformedAndOversizedRanges(): void
    {
        $admin = $this->createUser('admin@example.test', ['ROLE_ADMIN']); $this->client->loginUser($admin);
        foreach (['from=2026-02-30', 'from=2026-01-01&to=2025-01-01', 'from=2020-01-01&to=2026-01-01'] as $query) { $this->client->request('GET', '/admin/integration?'.$query); self::assertResponseStatusCodeSame(404); }
        $this->client->request('GET', '/admin/integration?from=2026-10-01&to=2026-10-31'); self::assertResponseIsSuccessful();
    }

    public function testManualCheckIsProtectedByOwnershipAndCsrf(): void
    {
        $owner = $this->createUser(); $other = $this->createUser('other@example.test'); $source = $this->source($owner); $foreign = $this->source($other);
        $this->client->loginUser($owner);
        $this->client->request('POST', '/sources/'.$foreign->getId().'/check'); self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/sources/'.$source->getId().'/check'); self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM search_runs'));
    }

    public function testExecuteCannotBeConfirmedWithoutRealSuccessfulProbe(): void
    {
        $tester = new CommandTester((new Application(static::$kernel))->find('app:vk:confirm-execute'));
        self::assertSame(1, $tester->execute(['--accounting' => 'nested', '--units' => 25]));
        self::assertStringContainsString('Сначала выполните успешную пробу', $tester->getDisplay());
        self::assertFalse($this->em()->getConnection()->fetchOne('SELECT execute_enabled FROM integration_settings'));
    }

    public function testExecuteProbeWithoutTokenMakesNoCalls(): void
    {
        $tester = new CommandTester((new Application(static::$kernel))->find('app:vk:probe-execute'));
        self::assertSame(1, $tester->execute(['community' => '123', '--expression' => 'test']));
        self::assertStringContainsString('not_configured', $tester->getDisplay());
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM api_request_logs'));
    }
    public function testDirectProbeWithoutTokenMakesNoCalls(): void
    {
        $tester = new CommandTester((new Application(static::$kernel))->find('app:vk:probe-search'));
        self::assertSame(1, $tester->execute(['community' => '147550220', '--expression' => ['Бречалов'], '--expect-post' => '7476']));
        self::assertStringContainsString('not_configured', $tester->getDisplay());
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM api_request_logs'));
    }

    public function testConnectionControlsAreConsoleOnlyAndSettingsPreserveTheirState(): void
    {
        $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE integration_settings SET enabled = TRUE, blocked_reason = 'auth', execute_enabled = TRUE");
        $this->client->loginUser($this->createUser('admin@example.test', ['ROLE_ADMIN']));
        $this->client->request('GET', '/admin/integration');
        self::assertSelectorNotExists('input[name="form[resume]"]'); self::assertSelectorNotExists('input[name="form[disableExecute]"]');
        $this->client->submitForm('Сохранить настройки', ['form[interval]' => 43200]); self::assertResponseStatusCodeSame(303);
        self::assertTrue($db->fetchOne('SELECT enabled FROM integration_settings'));
        self::assertSame('auth', $db->fetchOne('SELECT blocked_reason FROM integration_settings'));
        $control = new CommandTester((new Application(static::$kernel))->find('app:vk:control'));
        self::assertSame(0, $control->execute(['--disable' => true, '--resume' => true, '--disable-execute' => true]));
        self::assertFalse($db->fetchOne('SELECT enabled FROM integration_settings')); self::assertNull($db->fetchOne('SELECT blocked_reason FROM integration_settings'));
        self::assertFalse($db->fetchOne('SELECT execute_enabled FROM integration_settings'));
        self::assertSame(1, $db->fetchOne("SELECT COUNT(*) FROM audit_logs WHERE action = 'integration.control'"));
    }

}
