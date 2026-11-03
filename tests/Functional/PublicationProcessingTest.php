<?php

declare(strict_types=1);
namespace App\Tests\Functional;

use App\Identity\Entity\User;
use App\Integration\Service\SearchPlanner;
use App\Integration\Service\FailedSearches;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use App\Integration\Service\VkConfiguration;
use App\Integration\Value\Publication;
use App\Publications\Handler\ReclusterWorkspaceHandler;
use App\Publications\Message\ReclusterWorkspace;
use App\Publications\Service\PublicationClusterer;
use App\Publications\Service\PublicationStore;
use App\Publications\Service\TextRetention;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class PublicationProcessingTest extends ApplicationTestCase
{
    use SourceFixtures;
    private array $tasks = [];
    private function deliver(User $user, array $texts): void
    {
        $key = $user->getId(); $db = $this->em()->getConnection();
        if (!isset($this->tasks[$key])) {
            $source = $this->source($user);
            $db->executeStatement("UPDATE sources SET verified = TRUE, verified_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE id = :id", ['id' => $source->getSource()->getId()]);
            $alias = $this->alias($this->watchEntity($user), 'Фраза пользователя '.$key); $alias->getSubscription()->addSource($source); $this->em()->flush();
            $run = static::getContainer()->get(SearchPlanner::class)->request($source->getId());
            $this->tasks[$key] = (int) $db->fetchOne("SELECT t.id FROM search_run_tasks rt JOIN search_tasks t ON t.id = rt.task_id WHERE rt.run_id = :id AND t.kind = 'search'", ['id' => $run]);
        }
        $posts = [];
        foreach ($texts as $id => $text) { $posts[] = new Publication(-123, (int) $id, new \DateTimeImmutable('2026-01-01 UTC'), $text, [['owner_id' => 88, 'post_id' => 999]]); }
        $db->transactional(fn () => static::getContainer()->get(PublicationStore::class)->store($this->tasks[$key], $posts));
    }
    private function longText(): string { return implode(' ', array_map(fn ($i) => 'слово'.$i, range(0, 99))); }

    public function testTestEnvironmentCannotUseRealVkCredentialsOrHttpClient(): void
    {
        self::assertFalse(static::getContainer()->get(VkConfiguration::class)->hasToken());
        self::assertInstanceOf(MockHttpClient::class, static::getContainer()->get('vk.http'));
    }

    public function testExactNormalizedDuplicatesKeepOriginalsButShareFingerprintAndCluster(): void
    {
        $user = $this->createUser(); $this->deliver($user, [1 => 'НАРОДНАЯ программа!', 2 => 'народная программа']); $db = $this->em()->getConnection();
        self::assertSame(2, $db->fetchOne('SELECT COUNT(*) FROM posts')); self::assertSame(2, $db->fetchOne('SELECT COUNT(*) FROM post_versions'));
        self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM fingerprints')); self::assertSame(2, $db->fetchOne('SELECT COUNT(*) FROM fingerprint_archive_entries'));
        self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM publication_clusters')); self::assertSame(2, $db->fetchOne('SELECT COUNT(*) FROM user_posts WHERE cluster_id IS NOT NULL'));
        $this->deliver($user, [1 => 'народная программа']);
        self::assertSame(3, $db->fetchOne('SELECT COUNT(*) FROM post_versions')); self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM fingerprints')); self::assertSame(2, $db->fetchOne('SELECT COUNT(*) FROM fingerprint_archive_entries'));
    }

    public function testSimilarLongTextsJoinButUnrelatedAndShortTextsDoNot(): void
    {
        $this->em()->getConnection()->executeStatement('UPDATE integration_settings SET similarity_distance = 7');
        $user = $this->createUser(); $text = $this->longText();
        $this->deliver($user, [1 => $text, 2 => str_replace('слово50', 'изменение', $text), 3 => str_replace('слово', 'совсемдругое', $text), 4 => 'Народная программа', 5 => 'Народная программа школы', 6 => '', 7 => '...']);
        $db = $this->em()->getConnection();
        self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM publication_clusters'));
        self::assertSame([1, 2], $db->fetchFirstColumn('SELECT p.external_id FROM user_posts up JOIN posts p ON p.id = up.post_id WHERE up.cluster_id IS NOT NULL ORDER BY p.external_id'));
    }

    public function testMeaningfulEditReassignsAndDissolvesSingletonClusterWithoutExtendingTtl(): void
    {
        $user = $this->createUser(); $this->deliver($user, [1 => 'Исходный текст', 2 => 'Исходный текст']); $db = $this->em()->getConnection();
        $deadline = $db->fetchOne('SELECT expires_at FROM user_posts ORDER BY id LIMIT 1');
        $this->deliver($user, [1 => 'Другая публикация']);
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM publication_clusters')); self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM user_posts WHERE cluster_id IS NOT NULL'));
        self::assertSame($deadline, $db->fetchOne('SELECT expires_at FROM user_posts ORDER BY id LIMIT 1'));
        $this->deliver($user, [3 => 'Другая публикация']); self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM publication_clusters'));
    }

    public function testManualProtectedClusterAndExcludedSingletonSurviveAutomaticRebuild(): void
    {
        $user = $this->createUser(); $this->deliver($user, [1 => 'Одинаковый текст', 2 => 'Одинаковый текст', 3 => 'Исключённый текст']); $db = $this->em()->getConnection();
        $cluster = $db->fetchOne('SELECT id FROM publication_clusters');
        $db->executeStatement('UPDATE publication_clusters SET manual_protected = TRUE');
        $db->executeStatement('UPDATE user_posts SET grouping_locked = TRUE WHERE post_id IN (SELECT id FROM posts WHERE external_id IN (1,3))');
        $this->deliver($user, [1 => 'Изменено вручную', 4 => 'Одинаковый текст', 5 => 'Исключённый текст']);
        $service = static::getContainer()->get(PublicationClusterer::class); $service->resetAutomatic($user->getWorkspace()->getId());
        foreach ($db->fetchFirstColumn('SELECT id FROM user_posts') as $id) { $service->assign((int) $id); }
        self::assertSame($cluster, $db->fetchOne('SELECT cluster_id FROM user_posts WHERE post_id = (SELECT id FROM posts WHERE external_id = 1)'));
        self::assertSame(2, $db->fetchOne('SELECT COUNT(*) FROM user_posts WHERE cluster_id = :id', ['id' => $cluster]));
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM user_posts WHERE post_id IN (SELECT id FROM posts WHERE external_id IN (3,4,5)) AND cluster_id IS NOT NULL'));
    }

    public function testClustersAndArchiveNeverCrossWorkspaceEvenForAdministrator(): void
    {
        $a = $this->createUser(); $b = $this->createUser('admin@example.test', ['ROLE_ADMIN']);
        $this->deliver($a, [1 => 'Приватный текст', 2 => 'Приватный текст']); $this->deliver($b, [1 => 'Приватный текст']); $db = $this->em()->getConnection();
        $id = $db->fetchOne('SELECT id FROM publication_clusters'); $foreignPost = $db->fetchOne('SELECT id FROM user_posts WHERE workspace_id = :workspace ORDER BY id LIMIT 1', ['workspace' => $a->getWorkspace()->getId()]);
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM user_posts WHERE workspace_id = :workspace AND cluster_id IS NOT NULL', ['workspace' => $b->getWorkspace()->getId()]));
        $this->client->loginUser($b); $this->client->request('GET', '/clusters/'.$id); self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/publications/'.$foreignPost); self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/fingerprint-archive'); self::assertResponseStatusCodeSame(404);
    }

    public function testExpirationRemovesAllBodiesButKeepsArchiveVersionsAndClusters(): void
    {
        $user = $this->createUser(); $this->deliver($user, [1 => 'Секретный исходный текст', 2 => 'Секретный исходный текст']); $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE user_posts SET first_seen_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '9 days', expires_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '2 days'");
        static::getContainer()->get(TextRetention::class)->clean();
        $archive = $db->fetchAllAssociative('SELECT * FROM fingerprint_archive_entries'); self::assertCount(2, $archive);
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM post_contents WHERE body IS NOT NULL')); self::assertSame(2, $db->fetchOne('SELECT COUNT(*) FROM post_versions'));
        self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM publication_clusters'));
        $this->client->loginUser($user); $this->client->request('GET', '/clusters/1'); self::assertResponseIsSuccessful(); self::assertStringNotContainsString('Секретный исходный текст', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/fingerprint-archive/export'); self::assertResponseStatusCodeSame(404);
        $this->deliver($user, [1 => 'Секретный исходный текст']); self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM post_contents WHERE body IS NOT NULL'));
    }

    public function testPublicationDisplaysVersionHistoryAndTechnicalRepostLinkWithEscaping(): void
    {
        $user = $this->createUser(); $this->deliver($user, [1 => '<script>alert(1)</script>']); $this->deliver($user, [1 => 'Новая версия']);
        $this->client->loginUser($user); $this->client->request('GET', '/publications/1'); self::assertResponseIsSuccessful(); self::assertSelectorCount(2, 'article[data-version-id]');
        $content = $this->client->getResponse()->getContent(); self::assertStringContainsString('&lt;script&gt;', $content); self::assertStringNotContainsString('<script>', $content); self::assertStringContainsString('https://vk.com/wall88_999', $content);
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testRegroupingUsesIdsAndContinuesAfterHundredPublications(): void
    {
        $user = $this->createUser(); $this->deliver($user, array_fill(1, 105, 'Один и тот же тестовый текст'));
        $handler = static::getContainer()->get(ReclusterWorkspaceHandler::class); $handler(new ReclusterWorkspace($user->getWorkspace()->getId()));
        $sent = static::getContainer()->get('messenger.transport.async')->getSent(); self::assertCount(1, $sent);
        $next = $sent[0]->getMessage(); self::assertInstanceOf(ReclusterWorkspace::class, $next); self::assertSame(100, $next->afterId); self::assertStringNotContainsString('тестовый текст', serialize($next));
        $handler($next); self::assertSame(105, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM user_posts WHERE cluster_id IS NOT NULL'));
    }

    public function testSimilaritySettingsRejectUnsupportedDistanceAndScheduleRebuild(): void
    {
        $user = $this->createUser('admin@example.test', ['ROLE_ADMIN']); $this->client->loginUser($user);
        $this->client->request('GET', '/admin/integration'); $this->client->submitForm('Сохранить настройки', ['form[distance]' => 8]); self::assertResponseStatusCodeSame(422);
        $this->client->request('GET', '/admin/integration'); $this->client->submitForm('Сохранить настройки', ['form[distance]' => 2]); self::assertResponseRedirects('/admin/integration', 303);
        self::assertSame(2, $this->em()->getConnection()->fetchOne('SELECT similarity_distance FROM integration_settings'));
        self::assertCount(1, static::getContainer()->get('messenger.transport.async')->getSent());
    }

    public function testArchiveClearUiIsRemovedAndFingerprintsArePreserved(): void
    {
        $user = $this->createUser('admin@example.test', ['ROLE_ADMIN']); $this->deliver($user, [1 => 'Текст архива']); $this->client->loginUser($user);
        $this->client->request('POST', '/admin/integration/archive/clear'); self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/integration'); self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Очистка архива', $this->client->getResponse()->getContent());
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM fingerprint_archive_entries'));
    }
    public function testLockedMemberProtectsClusterEvenWithoutParentFlag(): void
    {
        $user = $this->createUser(); $this->deliver($user, [1 => 'Первоначальный текст', 2 => 'Первоначальный текст']); $db = $this->em()->getConnection();
        $cluster = $db->fetchOne('SELECT id FROM publication_clusters'); $db->executeStatement('UPDATE user_posts SET grouping_locked = TRUE WHERE id = 1');
        $this->deliver($user, [2 => 'Иное содержимое']);
        static::getContainer()->get(PublicationClusterer::class)->resetAutomatic($user->getWorkspace()->getId());
        self::assertSame(2, $db->fetchOne('SELECT COUNT(*) FROM user_posts WHERE cluster_id = :id', ['id' => $cluster]));
    }

    public function testExpiredVersionIsHiddenBeforeCleanupWhileAnotherPublicationKeepsSharedBody(): void
    {
        $user = $this->createUser(); $this->deliver($user, [1 => 'Общий доступный текст', 2 => 'Общий доступный текст']); $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE user_posts SET expires_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '1 second' WHERE id = 1");
        $this->client->loginUser($user); $this->client->request('GET', '/publications/1'); self::assertResponseIsSuccessful(); self::assertStringNotContainsString('Общий доступный текст', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/clusters/1'); self::assertResponseIsSuccessful(); self::assertStringContainsString('Общий доступный текст', $this->client->getResponse()->getContent());
        $db->executeStatement("UPDATE user_posts SET expires_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '1 second'");
        $this->client->request('GET', '/clusters/1'); self::assertStringNotContainsString('Общий доступный текст', $this->client->getResponse()->getContent());
    }

    public function testLegacyReindexIsIdempotentAndDoesNotRestoreExpiredContent(): void
    {
        $user = $this->createUser(); $this->deliver($user, [1 => 'Старый доступный текст', 2 => 'Текст истёкшего срока']); $db = $this->em()->getConnection();
        $db->executeStatement('UPDATE post_versions SET fingerprint_id = NULL'); $db->executeStatement('DELETE FROM fingerprint_archive_entries');
        $db->executeStatement("UPDATE user_posts SET first_seen_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '9 days', expires_at = (CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '2 days' WHERE id = 2");
        $tester = new CommandTester((new Application(static::$kernel))->find('app:publications:reindex'));
        self::assertSame(0, $tester->execute([])); self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM post_versions WHERE fingerprint_id IS NOT NULL'));
        self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM fingerprint_archive_entries'));
        self::assertNull($db->fetchOne('SELECT c.body FROM post_versions v JOIN post_contents c ON c.id = v.content_id WHERE v.post_id = (SELECT id FROM posts WHERE external_id = 2)'));
        self::assertSame(0, $tester->execute([])); self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM fingerprint_archive_entries'));
    }

    public function testFailedRegroupingCanBeRetriedWithoutExposingWorkspaceContents(): void
    {
        $user = $this->createUser(); $message = new ReclusterWorkspace($user->getWorkspace()->getId(), 100);
        $envelope = static::getContainer()->get('messenger.transport.failed')->send(new Envelope($message));
        $failed = static::getContainer()->get(FailedSearches::class); $rows = $failed->listing();
        self::assertCount(1, $rows); self::assertSame('Кластеризация', $rows[0]['kind']); self::assertTrue($rows[0]['retryable']); self::assertSame([], $rows[0]['tasks']);
        self::assertTrue($failed->retry((string) $envelope->last(TransportMessageIdStamp::class)->getId()));
        self::assertSame([], $failed->listing()); $sent = static::getContainer()->get('messenger.transport.async')->getSent();
        self::assertCount(1, $sent); self::assertEquals($message, $sent[0]->getMessage());
    }

}
