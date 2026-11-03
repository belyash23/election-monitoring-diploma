<?php

declare(strict_types=1);
namespace App\Tests\Functional;

use App\Integration\Handler\ExecuteVkSearchBatchHandler;
use App\Integration\Message\ExecuteVkSearchBatch;
use App\Integration\Provider\SourceProviderInterface;
use App\Integration\Service\CanonicalSourceResolver;
use App\Integration\Service\FailedSearches;
use App\Integration\Service\IntegrationControl;
use App\Integration\Service\SearchDispatcher;
use App\Integration\Service\SearchPlanner;
use App\Integration\Service\VkConfiguration;
use App\Integration\Value\Publication;
use App\Integration\Value\PublicCommunity;
use App\Integration\Value\SearchOutcome;
use App\Integration\Value\VkFailure;
use App\Publications\Service\PublicationStore;
use App\Publications\Service\TextRetention;
use App\Search\Entity\WatchAlias;
use App\Sources\Entity\Source;
use App\Sources\Entity\UserSource;
use App\Sources\Service\SourceRegistry;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

final class SearchPipelineTest extends ApplicationTestCase
{
    use SourceFixtures;

    private function control(): IntegrationControl { return new IntegrationControl($this->em()->getConnection(), new VkConfiguration('mock-token', '5.199', 'mock-secret')); }
    private function enable(): void { $this->em()->getConnection()->executeStatement('UPDATE integration_settings SET enabled = TRUE'); }
    private function verified(UserSource $source): void { $this->em()->getConnection()->executeStatement("UPDATE sources SET verified = TRUE, verified_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE id = :id", ['id' => $source->getSource()->getId()]); }
    private function bind(UserSource $source, string $expression = 'текст'): WatchAlias
    {
        $alias = $this->alias($this->watchEntity($source->getWorkspace()->getOwner()), $expression);
        $alias->getSubscription()->addSource($source); $this->em()->flush(); return $alias;
    }
    private function planner(): SearchPlanner { return static::getContainer()->get(SearchPlanner::class); }
    private function handler(SourceProviderInterface $provider): ExecuteVkSearchBatchHandler
    {
        return new ExecuteVkSearchBatchHandler($this->em()->getConnection(), $provider, $this->control(), $this->planner(), static::getContainer()->get(CanonicalSourceResolver::class), static::getContainer()->get(PublicationStore::class), new LockFactory(new InMemoryStore()));
    }
    private function dispatch(): ExecuteVkSearchBatch
    {
        (new SearchDispatcher($this->em()->getConnection(), $this->control(), static::getContainer()->get(MessageBusInterface::class)))->dispatch();
        return new ExecuteVkSearchBatch(array_map('intval', $this->em()->getConnection()->fetchFirstColumn("SELECT id FROM search_tasks WHERE state = 'dispatched' ORDER BY id")));
    }
    private function post(string $text = 'Первый текст'): Publication { return new Publication(-123, 77, new \DateTimeImmutable('2026-01-01 UTC'), $text, [['owner_id' => 55, 'post_id' => 88]]); }
    private function resultProvider(array $posts): SourceProviderInterface
    {
        $provider = $this->createStub(SourceProviderInterface::class);
        $provider->method('fetch')->willReturnCallback(fn (array $queries) => array_map(fn ($query) => new SearchOutcome($query->id, $posts), $queries));
        return $provider;
    }
    private function search(UserSource $source, array $posts): void { $this->planner()->request($source->getId()); ($this->handler($this->resultProvider($posts)))($this->dispatch()); }

    public function testVerificationThenSharedQueryAndTenantDelivery(): void
    {
        $this->enable();
        $a = $this->createUser(); $b = $this->createUser('second@example.test'); $c = $this->createUser('third@example.test');
        $sa = $this->source($a); $sb = $this->source($b); $this->source($c);
        $this->bind($sa); $this->bind($sb);
        $ra = $this->planner()->request($sa->getId()); $rb = $this->planner()->request($sb->getId());
        self::assertSame($ra, $this->planner()->request($sa->getId()));
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM search_tasks'));
        $provider = $this->createMock(SourceProviderInterface::class);
        $provider->expects(self::once())->method('community')->with('123')->willReturn(new PublicCommunity(123, 'Школа', 'school'));
        $provider->expects(self::once())->method('fetch')->willReturnCallback(function (array $queries) { self::assertCount(1, $queries); return [new SearchOutcome($queries[0]->id, [$this->post()])]; });
        $handler = $this->handler($provider);
        $handler($this->dispatch()); $message = $this->dispatch();
        self::assertStringNotContainsString('Выражение', serialize($message)); self::assertStringNotContainsString('Первый текст', serialize($message));
        $handler($message); $handler($message); // Duplicate delivery must not call API or store twice.
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM posts'));
        self::assertSame(2, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM user_posts'));
        self::assertSame(2, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM search_runs WHERE state = 'done'"));
        $retention = static::getContainer()->get(TextRetention::class);
        self::assertSame('Первый текст', $retention->versions($a->getWorkspace(), 1)[0]['body']); self::assertCount(1, $retention->versions($b->getWorkspace(), 1)); self::assertSame([], $retention->versions($c->getWorkspace(), 1));
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM post_repost_relations'));
    }

    public function testNoTokenOrPausedIntegrationDispatchesNothing(): void
    {
        $user = $this->createUser(); $source = $this->source($user); $this->bind($source); $this->planner()->request($source->getId());
        self::assertSame([], $this->dispatch()->taskIds);
        $this->enable();
        $control = new IntegrationControl($this->em()->getConnection(), new VkConfiguration('', '5.199', 'secret'));
        (new SearchDispatcher($this->em()->getConnection(), $control, static::getContainer()->get(MessageBusInterface::class)))->dispatch();
        self::assertSame(0, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM search_tasks WHERE state = 'dispatched'"));
    }

    public function testChangedBindingCancelsObsoleteTask(): void
    {
        $this->enable(); $source = $this->source($this->createUser()); $this->verified($source); $alias = $this->bind($source);
        $this->planner()->request($source->getId()); $message = $this->dispatch();
        self::assertNotEmpty($message->taskIds, 'Dispatcher returned no tasks: '.json_encode($this->em()->getConnection()->fetchAllAssociative('SELECT id,state,available_at FROM search_tasks')).' ready='.(int) $this->control()->ready());
        $alias->setExpression('Совсем другое'); $this->em()->flush();
        $provider = $this->createMock(SourceProviderInterface::class); $provider->expects(self::never())->method('fetch');
        ($this->handler($provider))($message);
        self::assertSame('cancelled', $this->em()->getConnection()->fetchOne('SELECT state FROM search_tasks'));
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM posts'));
    }

    public function testDisablingOneTenantDoesNotDiscardOtherTenantsSharedResults(): void
    {
        $this->enable(); $a = $this->source($this->createUser()); $b = $this->source($this->createUser('second@example.test')); $this->verified($a); $this->bind($a); $this->bind($b);
        $this->planner()->request($a->getId()); $this->planner()->request($b->getId());
        $a->setMonitoringEnabled(false); $this->em()->flush();
        ($this->handler($this->resultProvider([$this->post()])))($this->dispatch());
        self::assertSame([$b->getWorkspace()->getId()], $this->em()->getConnection()->fetchFirstColumn('SELECT workspace_id FROM user_posts'));
    }

    public function testDeletingSourceAfterDispatchDoesNotDeliverItsResult(): void
    {
        $this->enable(); $source = $this->source($this->createUser()); $this->verified($source); $this->bind($source); $this->planner()->request($source->getId()); $message = $this->dispatch();
        $this->em()->remove($source); $this->em()->flush();
        ($this->handler($this->resultProvider([$this->post()])))($message);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM user_posts'));
    }

    public function testTransientFailureUsesBackoffAndEventuallyFailsSafely(): void
    {
        $this->enable(); $source = $this->source($this->createUser()); $this->verified($source); $this->bind($source); $this->planner()->request($source->getId());
        $provider = $this->createStub(SourceProviderInterface::class); $provider->method('fetch')->willReturnCallback(fn ($queries) => [new SearchOutcome($queries[0]->id, failure: new VkFailure('network_error', true))]);
        $handler = $this->handler($provider);
        for ($i = 1; $i <= 5; ++$i) {
            try { $handler($this->dispatch()); if ($i === 5) { self::fail('Expected terminal failure.'); } }
            catch (UnrecoverableMessageHandlingException $error) { self::assertSame(5, $i); self::assertStringNotContainsString('Выражение', $error->getMessage()); }
            $task = $this->em()->getConnection()->fetchAssociative('SELECT * FROM search_tasks');
            self::assertSame($i, $task['attempts']); self::assertSame($i === 5 ? 'failed' : 'queued', $task['state']);
            if ($i < 5) { self::assertGreaterThanOrEqual(time() + 30, strtotime($task['available_at'].' UTC')); $this->em()->getConnection()->executeStatement("UPDATE search_tasks SET available_at = date_trunc('second', CURRENT_TIMESTAMP AT TIME ZONE 'UTC')"); }
        }
        self::assertSame('failed', $this->em()->getConnection()->fetchOne('SELECT state FROM search_runs'));
    }

    public function testRateWaitDoesNotConsumeAnAttempt(): void
    {
        $this->enable(); $source = $this->source($this->createUser()); $this->verified($source); $this->bind($source); $this->planner()->request($source->getId());
        $provider = $this->createStub(SourceProviderInterface::class); $provider->method('fetch')->willReturnCallback(fn ($queries) => [new SearchOutcome($queries[0]->id, failure: new VkFailure('rate_wait', true, retryAfter: 3))]);
        ($this->handler($provider))($this->dispatch());
        $task = $this->em()->getConnection()->fetchAssociative('SELECT * FROM search_tasks'); self::assertSame(0, $task['attempts']); self::assertSame('queued', $task['state']);
    }

    public function testAuthorizationBlocksIntegrationUntilAdministratorResumes(): void
    {
        $this->enable(); $source = $this->source($this->createUser()); $this->bind($source); $this->planner()->request($source->getId());
        $provider = $this->createStub(SourceProviderInterface::class); $provider->method('community')->willThrowException(VkFailure::api(5));
        try { ($this->handler($provider))($this->dispatch()); self::fail('Expected failed queue.'); } catch (UnrecoverableMessageHandlingException) {}
        self::assertSame('authorization', $this->em()->getConnection()->fetchOne('SELECT blocked_reason FROM integration_settings')); self::assertFalse($this->control()->ready());
        self::assertSame('failed', $this->em()->getConnection()->fetchOne('SELECT state FROM search_runs'));
    }

    public function testStaleOutboxDeliveryIsReclaimed(): void
    {
        $this->enable(); $source = $this->source($this->createUser()); $this->bind($source); $this->planner()->request($source->getId()); $first = $this->dispatch();
        $this->em()->getConnection()->executeStatement("UPDATE search_tasks SET lease_until = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '1 second'");
        self::assertSame($first->taskIds, $this->dispatch()->taskIds);
    }

    public function testSchedulerDistributesInitialChecksAndSkipsInactiveUsers(): void
    {
        $this->enable(); $source = $this->source($this->createUser()); $this->bind($source);
        $inactive = $this->createUser('disabled@example.test', active: false); $disabled = $this->source($inactive); $this->bind($disabled);
        $planner = new SearchPlanner($this->em()->getConnection(), static::getContainer()->get(\App\Search\Service\ActiveSearchResolver::class), $this->control());
        $planner->tick(); self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM search_runs'));
        $this->em()->getConnection()->executeStatement("UPDATE user_sources SET next_check_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '1 second'");
        $this->em()->getConnection()->executeStatement("UPDATE sources SET next_check_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '1 second'");
        $planner->tick(); self::assertSame([$source->getId()], $this->em()->getConnection()->fetchFirstColumn('SELECT user_source_id FROM search_runs'));
        self::assertGreaterThan(time() + 86000, strtotime($this->em()->getConnection()->fetchOne('SELECT next_check_at FROM user_sources WHERE id = :id', ['id' => $source->getId()]).' UTC'));
    }

    public function testCanonicalMergePreservesGroupsAndExplicitBindings(): void
    {
        $user = $this->createUser(); $numeric = $this->source($user); $input = $this->input(); $input->url = 'https://vk.com/school';
        static::getContainer()->get(SourceRegistry::class)->add($user->getWorkspace(), $input);
        $short = $this->em()->getRepository(Source::class)->findOneBy(['identityKey' => 'domain:school']);
        $entry = $this->em()->getRepository(UserSource::class)->findOneBy(['source' => $short]);
        $group = $this->group($user); $entry->addGroup($group); $alias = $this->bind($entry); $this->em()->flush();
        $this->planner()->request($entry->getId()); $this->planner()->request($numeric->getId());
        static::getContainer()->get(CanonicalSourceResolver::class)->resolve($short->getId(), new PublicCommunity(123, 'Школа', 'school'));
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM user_sources'));
        self::assertSame($numeric->getId(), $this->em()->getConnection()->fetchOne('SELECT user_source_id FROM source_group_members'));
        self::assertSame($numeric->getId(), $this->em()->getConnection()->fetchOne('SELECT user_source_id FROM search_subscription_sources'));
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM search_runs WHERE state = 'pending'"));
        self::assertFalse(static::getContainer()->get(SourceRegistry::class)->add($user->getWorkspace(), $input));
    }

    public function testRepeatedPostAndEditsKeepVersionsAndOriginalDeadline(): void
    {
        $this->enable(); $user = $this->createUser(); $source = $this->source($user); $this->verified($source); $this->bind($source);
        $this->search($source, [$this->post()]); $deadline = $this->em()->getConnection()->fetchOne('SELECT expires_at FROM user_posts');
        $this->search($source, [$this->post()]); self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM post_versions'));
        $this->search($source, [$this->post('Изменённый текст')]); $this->search($source, [$this->post()]);
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM posts')); self::assertSame(3, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM post_versions')); self::assertSame(2, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM post_contents'));
        self::assertSame($deadline, $this->em()->getConnection()->fetchOne('SELECT expires_at FROM user_posts'));
        $versions = static::getContainer()->get(TextRetention::class)->versions($user->getWorkspace(), 1);
        self::assertNull($versions[0]['previous_version_id']); self::assertSame($versions[0]['id'], $versions[1]['previous_version_id']);
    }

    public function testIndependentPersonalRetentionAndNoReimportAfterExpiration(): void
    {
        $this->enable(); $a = $this->createUser(); $b = $this->createUser('second@example.test'); $sa = $this->source($a); $sb = $this->source($b); $this->verified($sa); $this->bind($sa);
        $this->search($sa, [$this->post()]);
        $this->em()->getConnection()->executeStatement("UPDATE user_posts SET first_seen_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '8 days', expires_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '1 day'");
        $retention = static::getContainer()->get(TextRetention::class);
        self::assertNull($retention->versions($a->getWorkspace(), 1)[0]['body']); // Denied before cleanup.
        $this->bind($sb); $this->search($sb, [$this->post()]); self::assertSame(0, $retention->clean());
        self::assertNull($retention->versions($a->getWorkspace(), 1)[0]['body']); self::assertSame('Первый текст', $retention->versions($b->getWorkspace(), 1)[0]['body']);
        $this->em()->getConnection()->executeStatement("UPDATE user_posts SET first_seen_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '8 days', expires_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '1 day'");
        self::assertSame(1, $retention->clean()); self::assertNull($this->em()->getConnection()->fetchOne('SELECT body FROM post_contents'));
        $this->search($sa, [$this->post('Изменено после срока')]);
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM posts')); self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM post_contents WHERE body IS NOT NULL'));
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM post_repost_relations')); self::assertSame(2, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM post_search_matches'));
    }

    public function testFailedQueueRetryRestoresOnlyFailedTasks(): void
    {
        $this->enable(); $source = $this->source($this->createUser()); $this->verified($source); $this->bind($source); $this->planner()->request($source->getId()); $message = $this->dispatch();
        $provider = $this->createStub(SourceProviderInterface::class); $provider->method('fetch')->willReturnCallback(fn ($queries) => [new SearchOutcome($queries[0]->id, failure: VkFailure::api(15))]);
        try { ($this->handler($provider))($message); self::fail('Expected permanent failure.'); } catch (UnrecoverableMessageHandlingException) {}
        $transport = static::getContainer()->get('messenger.transport.failed');
        $envelope = $transport->send(new Envelope($message)); $id = (string) $envelope->last(TransportMessageIdStamp::class)->getId();
        $failed = static::getContainer()->get(FailedSearches::class); self::assertCount(1, $failed->listing()); self::assertTrue($failed->retry($id)); self::assertSame([], $failed->listing());
        self::assertSame('queued', $this->em()->getConnection()->fetchOne('SELECT state FROM search_tasks')); self::assertSame('searching', $this->em()->getConnection()->fetchOne('SELECT state FROM search_runs'));
        ($this->handler($this->resultProvider([$this->post()])))($this->dispatch());
        self::assertSame('done', $this->em()->getConnection()->fetchOne('SELECT state FROM search_runs'));
    }
    public function testPartialBatchRetriesOnlyFailedSource(): void
    {
        $this->enable();
        $a = $this->source($this->createUser()); $this->verified($a); $this->bind($a, 'текст');
        $input = $this->input(); $input->url = 'https://vk.com/club456';
        static::getContainer()->get(SourceRegistry::class)->add($a->getWorkspace(), $input);
        $b = $this->em()->getRepository(UserSource::class)->findOneBy(['workspace' => $a->getWorkspace(), 'source' => $this->em()->getRepository(Source::class)->findOneBy(['identityKey' => 'group:456'])]);
        $this->verified($b); $this->bind($b, 'текст');
        $this->planner()->request($a->getId()); $this->planner()->request($b->getId());
        $provider = $this->createMock(SourceProviderInterface::class);
        $provider->expects(self::exactly(2))->method('fetch')->willReturnCallback(function (array $sources) {
            if (count($sources) === 2) { return [new SearchOutcome($sources[0]->id, [$this->post()]), new SearchOutcome($sources[1]->id, failure: VkFailure::api(6))]; }
            self::assertCount(1, $sources); self::assertSame(456, $sources[0]->communityId);
            return [new SearchOutcome($sources[0]->id, [new Publication(-456, 77, new \DateTimeImmutable('2026-01-01 UTC'), 'Второй текст')])];
        });
        $handler = $this->handler($provider); $handler($this->dispatch());
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM search_tasks WHERE state = 'done'"));
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM search_runs WHERE state = 'searching'"));
        $this->em()->getConnection()->executeStatement("UPDATE search_tasks SET available_at = date_trunc('second', CURRENT_TIMESTAMP AT TIME ZONE 'UTC') WHERE state = 'queued'");
        $handler($this->dispatch());
        self::assertSame(2, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM search_runs WHERE state = 'done'"));
        self::assertSame(2, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM posts'));
        self::assertSame(2, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM post_search_matches'));
    }

    public function testUnexpectedFailureIsSanitizedAndCannotRetryForever(): void
    {
        $this->enable(); $source = $this->source($this->createUser()); $this->verified($source); $this->bind($source); $this->planner()->request($source->getId());
        $provider = $this->createMock(SourceProviderInterface::class);
        $provider->expects(self::exactly(5))->method('fetch')->willThrowException(new \RuntimeException('PRIVATE TEXT AND TOKEN'));
        $handler = $this->handler($provider); $message = $this->dispatch();
        for ($i = 0; $i < 5; ++$i) {
            try { $handler($message); self::fail('Expected safe internal failure.'); }
            catch (\RuntimeException $error) { self::assertSame('VK: internal_failure', $error->getMessage()); self::assertNull($error->getPrevious()); }
        }
        try { $handler($message); self::fail('Expected terminal failure.'); }
        catch (UnrecoverableMessageHandlingException) {}
        self::assertSame('failed', $this->em()->getConnection()->fetchOne('SELECT state FROM search_tasks'));
        self::assertSame(5, $this->em()->getConnection()->fetchOne('SELECT attempts FROM search_tasks'));
    }

    public function testCalendarRetentionUsesCapturedTimezoneAcrossDstChange(): void
    {
        $this->enable(); $source = $this->source($this->createUser()); $this->verified($source); $this->bind($source); $this->search($source, [$this->post()]);
        $this->em()->getConnection()->executeStatement("UPDATE user_posts SET first_seen_at = '2026-10-23 12:00:00', retention_timezone = 'Europe/Berlin'");
        static::getContainer()->get(TextRetention::class)->clean();
        self::assertSame('2026-10-30 13:00:00', $this->em()->getConnection()->fetchOne('SELECT expires_at FROM user_posts'));
    }

    public function testDispatcherBatchesDistinctSourcesRegardlessOfExpressionCount(): void
    {
        $this->enable(); $user = $this->createUser(); $source = $this->source($user); $this->verified($source);
        $this->bind($source, 'Бречалов'); $this->bind($source, 'народная программа'); $this->bind($source, 'единая россия');
        $other = $this->source($user, 456); $this->verified($other); $this->bind($other, 'другое');
        $this->planner()->request($source->getId()); $this->planner()->request($other->getId());
        $message = $this->dispatch(); self::assertCount(2, $message->taskIds);
        self::assertSame(0, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM search_tasks WHERE state = 'queued'"));
        $provider = $this->createMock(SourceProviderInterface::class);
        $provider->expects(self::once())->method('fetch')->willReturnCallback(function ($sources) {
            self::assertCount(2, $sources); self::assertSame([123, 456], array_column($sources, 'communityId'));
            return array_map(fn ($source) => new SearchOutcome($source->id, $source->communityId === 123 ? [$this->post('Бречалов')] : []), $sources);
        });
        ($this->handler($provider))($message);
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM post_search_matches'));
        self::assertSame(2, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM search_tasks WHERE state = 'done'"));
    }

    public function testHandlerObservesTrackedPostWhenNewTextDoesNotMatch(): void
    {
        $this->enable(); $user = $this->createUser(); $source = $this->source($user); $this->verified($source); $this->bind($source);
        $this->search($source, [$this->post()]);
        $this->planner()->request($source->getId());
        $provider = $this->createStub(SourceProviderInterface::class);
        $provider->method('fetch')->willReturnCallback(fn ($queries) => [new SearchOutcome($queries[0]->id, [], snapshot: new \App\Integration\Value\WallSnapshot(123, [$this->post('Редакция без исходного выражения')]))]);
        ($this->handler($provider))($this->dispatch());
        self::assertSame(2,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM post_versions'));
        self::assertSame('edited',$this->em()->getConnection()->fetchOne('SELECT kind FROM post_observations'));
    }

}
