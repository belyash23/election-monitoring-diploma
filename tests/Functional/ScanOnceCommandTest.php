<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Integration\Command\ScanOnceCommand;
use App\Integration\Service\IntegrationControl;
use App\Integration\Service\SearchPlanner;
use App\Integration\Service\VkConfiguration;
use App\Search\Service\ActiveSearchResolver;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ScanOnceCommandTest extends ApplicationTestCase
{
    use SourceFixtures;

    private function command(string $token = 'mock-token'): CommandTester
    {
        $db = $this->em()->getConnection();
        $control = new IntegrationControl($db, new VkConfiguration($token, '5.199', 'mock-secret'));
        $planner = new SearchPlanner($db, static::getContainer()->get(ActiveSearchResolver::class), $control);
        return new CommandTester(new ScanOnceCommand($control, $planner));
    }

    public function testRequestsAllFutureSourcesAndReusesSharedActiveChecks(): void
    {
        $db = $this->em()->getConnection();
        $user = $this->createUser();
        $alias = $this->alias($this->watchEntity($user));
        $alias->getSubscription()->setAllSources(true);
        $this->em()->flush();
        for ($id = 1000; $id < 1101; ++$id) { $this->source($user, $id); }
        $other = $this->createUser('other@example.test');
        $shared = $this->source($other, 1000);
        $otherAlias = $this->alias($this->watchEntity($other));
        $otherAlias->getSubscription()->addSource($shared);
        $this->em()->flush();
        $db->executeStatement('UPDATE integration_settings SET enabled = TRUE');
        $db->executeStatement("UPDATE sources SET next_check_at = '2040-01-01', verified = TRUE, verified_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");

        $command = $this->command();
        $command->execute([]);
        $command->assertCommandIsSuccessful();
        self::assertStringContainsString('101', $command->getDisplay());
        self::assertSame(101, $db->fetchOne('SELECT COUNT(*) FROM search_tasks'));
        self::assertSame(102, $db->fetchOne('SELECT COUNT(*) FROM search_runs'));
        self::assertSame(101, $db->fetchOne("SELECT COUNT(*) FROM search_tasks WHERE kind = 'search' AND state = 'queued'"));
        self::assertSame(101, $db->fetchOne('SELECT COUNT(*) FROM search_runs WHERE manual'));
        $schedule = $db->fetchAllAssociative('SELECT id, next_check_at FROM sources ORDER BY id');
        self::assertGreaterThan(time() + 86000, strtotime($schedule[0]['next_check_at'].' UTC'));

        $command->execute([]);
        $command->assertCommandIsSuccessful();
        self::assertSame(101, $db->fetchOne('SELECT COUNT(*) FROM search_tasks'));
        self::assertSame(102, $db->fetchOne('SELECT COUNT(*) FROM search_runs'));
        self::assertSame($schedule, $db->fetchAllAssociative('SELECT id, next_check_at FROM sources ORDER BY id'));

        $db->executeStatement("UPDATE search_tasks SET state = 'done'");
        $db->executeStatement("UPDATE search_runs SET state = 'done'");
        $command->execute([]);
        $command->assertCommandIsSuccessful();
        self::assertSame(202, $db->fetchOne('SELECT COUNT(*) FROM search_tasks'));
        self::assertSame(204, $db->fetchOne('SELECT COUNT(*) FROM search_runs'));
    }

    public function testSkipsIneligibleSourcesAndFindsAnEligibleSharedObserver(): void
    {
        $db = $this->em()->getConnection();
        $user = $this->createUser();
        $this->source($user);
        $this->source($user, 124);
        $observer = $this->createUser('observer@example.test');
        $eligible = $this->source($observer);
        $this->source($observer, 125)->setMonitoringEnabled(false);
        $demo = $this->source($observer, 126);
        $canonical = $this->source($observer, 127);
        $alias = $this->alias($this->watchEntity($observer));
        $alias->getSubscription()->setAllSources(true);
        $inactive = $this->createUser('inactive@example.test', active: false);
        $this->source($inactive, 128);
        $inactiveAlias = $this->alias($this->watchEntity($inactive));
        $inactiveAlias->getSubscription()->setAllSources(true);
        $this->em()->flush();
        $db->executeStatement('UPDATE integration_settings SET enabled = TRUE');
        $db->executeStatement("UPDATE sources SET identity_key = 'demo:test' WHERE id = :id", ['id' => $demo->getSource()->getId()]);
        $db->executeStatement('UPDATE sources SET canonical_source_id = :target WHERE id = :id', ['target' => $eligible->getSource()->getId(), 'id' => $canonical->getSource()->getId()]);
        $before = $db->fetchAllAssociative('SELECT id, next_check_at FROM sources WHERE id <> :id ORDER BY id', ['id' => $eligible->getSource()->getId()]);

        $command = $this->command();
        $command->execute([]);
        $command->assertCommandIsSuccessful();
        self::assertStringContainsString('источников: 1', $command->getDisplay());
        self::assertSame([$eligible->getId()], $db->fetchFirstColumn('SELECT user_source_id FROM search_runs'));
        self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM search_tasks'));
        self::assertSame($before, $db->fetchAllAssociative('SELECT id, next_check_at FROM sources WHERE id <> :id ORDER BY id', ['id' => $eligible->getSource()->getId()]));
    }

    public function testUnavailableIntegrationDoesNotChangeRunsOrSchedule(): void
    {
        $db = $this->em()->getConnection();
        $source = $this->source($this->createUser());
        $alias = $this->alias($this->watchEntity($source->getWorkspace()->getOwner()));
        $alias->getSubscription()->addSource($source);
        $this->em()->flush();
        $db->executeStatement("UPDATE sources SET next_check_at = '2040-01-01'");

        // Missing token, disabled integration, and an authorization stop each reject the request.
        foreach (['token', 'disabled', 'blocked'] as $reason) {
            $db->executeStatement('UPDATE integration_settings SET enabled = :enabled, blocked_reason = :blocked', [
                'enabled' => $reason !== 'disabled', 'blocked' => $reason === 'blocked' ? 'authorization' : null,
            ], ['enabled' => \Doctrine\DBAL\ParameterType::BOOLEAN]);
            $command = $reason === 'token'
                ? new CommandTester(static::getContainer()->get(ScanOnceCommand::class))
                : $this->command();
            self::assertSame(Command::FAILURE, $command->execute([]));
            self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM search_tasks'));
            self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM search_runs'));
            self::assertSame('2040-01-01 00:00:00', $db->fetchOne('SELECT next_check_at FROM sources'));
        }
    }

    public function testEmptyRegistrySucceedsWithoutCreatingTasks(): void
    {
        $this->em()->getConnection()->executeStatement('UPDATE integration_settings SET enabled = TRUE');
        $command = $this->command();
        $command->execute([]);
        $command->assertCommandIsSuccessful();
        self::assertStringContainsString('источников: 0', $command->getDisplay());
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM search_tasks'));
    }
}
