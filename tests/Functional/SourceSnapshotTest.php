<?php

declare(strict_types=1);
namespace App\Tests\Functional;

use App\Integration\Handler\ExecuteVkSearchBatchHandler;
use App\Integration\Message\ExecuteVkSearchBatch;
use App\Integration\Provider\VkSourceProvider;
use App\Integration\Service\{ApiStatistics, CanonicalSourceResolver, IntegrationControl, SearchDispatcher, SearchPlanner, VkApiClient, VkConfiguration};
use App\Publications\Service\{PublicationStore, TextNormalizer};
use App\Search\Service\{ActiveSearchResolver, KeywordMatcher};
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class SourceSnapshotTest extends ApplicationTestCase
{
    use SourceFixtures;

    private function setupPipeline(mixed $responses): array
    {
        $db = $this->em()->getConnection();
        $db->executeStatement('UPDATE integration_settings SET enabled = TRUE');
        $config = new VkConfiguration('mock-source-token', '5.199', 'test-secret');
        $control = new IntegrationControl($db, $config);
        $planner = new SearchPlanner($db, static::getContainer()->get(ActiveSearchResolver::class), $control);
        $http = new MockHttpClient($responses);
        $stats = static::getContainer()->get(ApiStatistics::class);
        $client = new VkApiClient($http, $config, $stats, new RateLimiterFactory(['id' => 'source-snapshot-test', 'policy' => 'fixed_window', 'limit' => 100, 'interval' => '1 second'], new InMemoryStorage()));
        $provider = new VkSourceProvider($client, $control, $stats, new TextNormalizer(), static::getContainer()->get(KeywordMatcher::class));
        $handler = new ExecuteVkSearchBatchHandler($db, $provider, $control, $planner, static::getContainer()->get(CanonicalSourceResolver::class), static::getContainer()->get(PublicationStore::class), new LockFactory(new InMemoryStore()));
        $dispatcher = new SearchDispatcher($db, $control, static::getContainer()->get(MessageBusInterface::class));
        return [$planner, $dispatcher, $handler, $http];
    }

    private function page(): MockResponse
    {
        $items = [];
        foreach ([1 => 'alpha', 2 => 'beta', 3 => 'не подходит никому'] as $id => $text) {
            $items[] = ['id' => $id, 'owner_id' => -123, 'from_id' => -123, 'date' => 1700000000, 'text' => $text];
        }
        return new MockResponse(json_encode(['response' => ['count' => 3, 'items' => $items]], JSON_THROW_ON_ERROR));
    }

    private function binding($source, string $expression, bool $exact = true): void
    {
        $alias = $this->alias($this->watchEntity($source->getWorkspace()->getOwner()), $expression);
        $alias->setExactMatch($exact); $alias->getSubscription()->addSource($source); $this->em()->flush();
    }

    private function execute($dispatcher, $handler): ExecuteVkSearchBatch
    {
        $dispatcher->dispatch();
        $ids = $this->em()->getConnection()->fetchFirstColumn("SELECT id FROM search_tasks WHERE state = 'dispatched' ORDER BY id");
        $message = new ExecuteVkSearchBatch(array_map('intval', $ids)); $handler($message); return $message;
    }

    public function testOverOneHundredExpressionsAndTwoWorkspacesUseOneWallRequestWithIsolatedMatches(): void
    {
        $a = $this->source($this->createUser()); $b = $this->source($this->createUser('second@example.test'));
        $this->em()->getConnection()->executeStatement("UPDATE sources SET verified = TRUE, verified_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");
        $this->binding($a, 'alpha'); $this->binding($b, 'beta', false);
        for ($i = 0; $i < 60; ++$i) { $this->binding($a, 'отсутствует'.$i); $this->binding($b, 'нетслова'.$i, false); }
        [$planner, $dispatcher, $handler, $http] = $this->setupPipeline([$this->page()]);
        $planner->request($a->getId()); $planner->request($b->getId());
        $db = $this->em()->getConnection();
        self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM search_tasks'));
        self::assertSame(122, $db->fetchOne('SELECT COUNT(*) FROM search_task_matches'));
        $message = $this->execute($dispatcher, $handler); $handler($message);
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame([1], $db->fetchFirstColumn('SELECT p.external_id FROM user_posts up JOIN posts p ON p.id = up.post_id WHERE up.workspace_id = :w', ['w' => $a->getWorkspace()->getId()]));
        self::assertSame([2], $db->fetchFirstColumn('SELECT p.external_id FROM user_posts up JOIN posts p ON p.id = up.post_id WHERE up.workspace_id = :w', ['w' => $b->getWorkspace()->getId()]));
        self::assertSame(2, $db->fetchOne('SELECT COUNT(*) FROM post_search_matches'));
        self::assertSame(2, $db->fetchOne("SELECT COUNT(*) FROM search_runs WHERE state = 'done'"));
        self::assertSame(1, $db->fetchOne('SELECT COUNT(DISTINCT next_check_at) FROM user_sources'));
        // A workspace's own overdue timestamp cannot start a second shared cycle.
        $db->executeStatement("UPDATE user_sources SET next_check_at = CURRENT_TIMESTAMP - INTERVAL '1 hour'");
        $planner->tick(); $this->execute($dispatcher, $handler);
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM search_tasks'));
    }

    public function testNextScheduledCycleAndExplicitManualRefreshEachFetchSourceOnce(): void
    {
        $a = $this->source($this->createUser()); $b = $this->source($this->createUser('second@example.test'));
        $this->binding($a, 'alpha'); $this->binding($b, 'beta');
        $db = $this->em()->getConnection(); $db->executeStatement("UPDATE sources SET verified = TRUE, verified_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");
        [$planner, $dispatcher, $handler, $http] = $this->setupPipeline([$this->page(), $this->page(), $this->page()]);
        $planner->request($a->getId()); $this->execute($dispatcher, $handler);
        self::assertNull($planner->request($b->getId(), false));
        $late = $this->source($this->createUser('late@example.test')); $this->binding($late, 'alpha');
        self::assertNull($planner->request($late->getId(), false));
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM user_posts WHERE workspace_id = :w', ['w' => $late->getWorkspace()->getId()]));
        $db->executeStatement("UPDATE sources SET next_check_at = CURRENT_TIMESTAMP - INTERVAL '1 second'");
        $planner->tick(); $this->execute($dispatcher, $handler);
        self::assertSame(2, $http->getRequestsCount());
        self::assertSame(5, $db->fetchOne("SELECT COUNT(*) FROM search_runs WHERE state = 'done'"));
        $planner->request($a->getId(), true); $this->execute($dispatcher, $handler);
        self::assertSame(3, $http->getRequestsCount());
        self::assertSame(3, $db->fetchOne('SELECT COUNT(*) FROM search_tasks'));
    }

    public function testTemporaryErrorRetriesSameSourceTaskWithoutCreatingPerExpressionRequests(): void
    {
        $source = $this->source($this->createUser()); $this->binding($source, 'alpha'); $this->binding($source, 'beta');
        $db = $this->em()->getConnection(); $db->executeStatement("UPDATE sources SET verified = TRUE, verified_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");
        [$planner, $dispatcher, $handler, $http] = $this->setupPipeline([new MockResponse('{"error":{"error_code":6}}'), $this->page()]);
        $planner->request($source->getId()); $this->execute($dispatcher, $handler);
        self::assertSame('queued', $db->fetchOne('SELECT state FROM search_tasks'));
        $db->executeStatement("UPDATE search_tasks SET available_at = CURRENT_TIMESTAMP - INTERVAL '1 second'");
        $this->execute($dispatcher, $handler);
        self::assertSame(2, $http->getRequestsCount());
        self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM search_tasks'));
        self::assertSame('done', $db->fetchOne('SELECT state FROM search_tasks'));
        self::assertSame(2, $db->fetchOne('SELECT COUNT(*) FROM user_posts'));
    }
    public function testSharedSnapshotKeepsExactAndMorphologicalMatchesSeparate(): void
    {
        $a = $this->source($this->createUser()); $b = $this->source($this->createUser('second@example.test'));
        $this->binding($a, 'кот', true); $this->binding($b, 'кот', false);
        $db = $this->em()->getConnection(); $db->executeStatement("UPDATE sources SET verified = TRUE, verified_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");
        $items = [];
        foreach ([1 => 'Работа котельной', 2 => 'Рассказываем о котах'] as $id => $text) { $items[] = ['id' => $id, 'owner_id' => -123, 'from_id' => -123, 'date' => 1700000000, 'text' => $text]; }
        [$planner, $dispatcher, $handler, $http] = $this->setupPipeline([new MockResponse(json_encode(['response' => ['count' => 2, 'items' => $items]], JSON_THROW_ON_ERROR))]);
        $planner->request($a->getId()); $this->execute($dispatcher, $handler);
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame([1,2], $db->fetchFirstColumn('SELECT p.external_id FROM user_posts up JOIN posts p ON p.id = up.post_id WHERE up.workspace_id = :w ORDER BY p.external_id', ['w' => $a->getWorkspace()->getId()]));
        self::assertSame([2], $db->fetchFirstColumn('SELECT p.external_id FROM user_posts up JOIN posts p ON p.id = up.post_id WHERE up.workspace_id = :w', ['w' => $b->getWorkspace()->getId()]));
        self::assertSame(3, $db->fetchOne('SELECT COUNT(*) FROM post_search_matches'));
    }

    public function testExpressionChangedDuringHttpRequestCannotReceiveStaleMatch(): void
    {
        $source = $this->source($this->createUser()); $this->binding($source, 'alpha');
        $db = $this->em()->getConnection(); $db->executeStatement("UPDATE sources SET verified = TRUE, verified_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");
        [$planner, $dispatcher, $handler, $http] = $this->setupPipeline(function () use ($db) {
            $db->executeStatement("UPDATE watch_aliases SET expression = 'изменено' WHERE expression = 'alpha'");
            return $this->page();
        });
        $planner->request($source->getId()); $this->execute($dispatcher, $handler);
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM user_posts'));
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM post_search_matches'));
    }

}
