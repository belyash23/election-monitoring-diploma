<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Crm\Service\ClusterActions;
use App\Crm\Service\FeedPreferences;
use App\Crm\Service\MaterialActions;
use App\Integration\Service\SearchPlanner;
use App\Integration\Value\Publication;
use App\Integration\Value\WallSnapshot;
use App\Publications\Service\PublicationStore;
use App\Publications\Service\TextRetention;

final class PublicationListsTest extends ApplicationTestCase
{
    use SourceFixtures;

    private function postId(int $external): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT up.id FROM user_posts up JOIN posts p ON p.id = up.post_id WHERE p.external_id = :external ORDER BY up.id LIMIT 1', ['external' => $external]);
    }

    private function materials(): array
    {
        $user = $this->createUser();
        $source = $this->source($user);
        $entity = $this->watchEntity($user)->setName('Субъект <А>');
        $alias = $this->alias($entity, 'Программа');
        $otherEntity = $this->watchEntity($user)->setName('Субъект Б');
        $otherAlias = $this->alias($otherEntity, 'Встреча');
        $unused = $this->alias($entity, 'Не найдено');
        foreach ([$alias, $otherAlias, $unused] as $word) { $word->getSubscription()->addSource($source); }
        $this->em()->flush();
        $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE sources SET verified = TRUE, verified_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");
        $run = static::getContainer()->get(SearchPlanner::class)->request($source->getId());
        $task = (int) $db->fetchOne('SELECT task_id FROM search_run_tasks WHERE run_id = :run', ['run' => $run]);
        $db->transactional(fn () => static::getContainer()->get(PublicationStore::class)->storeSnapshot($task, new WallSnapshot(123, [
            new Publication(-123, 1, new \DateTimeImmutable('2026-01-01 08:00 UTC'), 'Программа Встреча', editedAt: new \DateTimeImmutable('2026-01-02 09:00 UTC')),
            new Publication(-123, 2, new \DateTimeImmutable('2026-01-03 10:00 UTC'), 'Программа Встреча'),
            new Publication(-123, 3, new \DateTimeImmutable('2026-01-04 11:00 UTC'), 'Программа отдельная'),
        ])));
        $this->client->loginUser($user);
        return [$user, $source, $entity, $alias, $otherEntity, $otherAlias];
    }

    public function testFeedShowsMatchedSubjectsAndSortableVkDates(): void
    {
        [$user, , $entity, , $otherEntity] = $this->materials();
        $crawler = $this->client->request('GET', '/publications');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('th[data-column="entities"]', 'Субъект');
        self::assertSelectorTextContains('th[data-column="published_at"]', 'Дата публикации');
        self::assertSelectorTextContains('th[data-column="edited_at"]', 'Дата изменения');
        $cluster = $crawler->filter('tr[data-material-kind="cluster"]');
        self::assertCount(2, $cluster->filter('td[data-column="entities"] a'));
        self::assertSame('Субъект <А>', $cluster->filter('td[data-column="entities"] a[href="/entities/'.$entity->getId().'"]')->text());
        self::assertSame('Субъект Б', $cluster->filter('td[data-column="entities"] a[href="/entities/'.$otherEntity->getId().'"]')->text());
        $zone = new \DateTimeZone($user->getTimezone());
        self::assertSame((new \DateTimeImmutable('2026-01-03 10:00 UTC'))->setTimezone($zone)->format('d.m.Y H:i'), $cluster->filter('td[data-column="published_at"]')->text());
        self::assertSame((new \DateTimeImmutable('2026-01-02 09:00 UTC'))->setTimezone($zone)->format('d.m.Y H:i'), $cluster->filter('td[data-column="edited_at"]')->text());
        self::assertSame('—', $crawler->filter('tr[data-material-kind="post"] td[data-column="edited_at"]')->text());
        self::assertCount(1, $crawler->filter('tr[data-material-kind="post"] td[data-column="entities"] a'));
        $crawler = $this->client->request('GET', '/publications', ['sort' => 'edited_at', 'direction' => 'asc']);
        self::assertResponseIsSuccessful();
        self::assertSame('cluster', $crawler->filter('tr[data-material-kind]')->first()->attr('data-material-kind'));
    }

    public function testPublicationCardShowsActualKeywordsAndOwnSourceOnly(): void
    {
        [$user, $source, , $alias, , $otherAlias] = $this->materials();
        $other = $this->createUser('other@example.test');
        $foreignSource = $this->source($other);
        $foreignAlias = $this->alias($this->watchEntity($other), 'Чужое ключевое слово');
        // Even a malformed cross-workspace match must never disclose another user's dictionary.
        $db = $this->em()->getConnection();
        $db->executeStatement('INSERT INTO post_search_matches (user_post_id, alias_id) VALUES (1, :alias)', ['alias' => $foreignAlias->getId()]);
        $crawler = $this->client->request('GET', '/publications/1');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.publication-links a[href="/sources/'.$source->getId().'"]');
        self::assertSelectorNotExists('.publication-links a[href="/sources/'.$foreignSource->getId().'"]');
        self::assertSelectorExists('.publication-keywords a[href="/entities/'.$alias->getEntity()->getId().'#keyword-'.$alias->getId().'"]');
        self::assertSelectorExists('.publication-keywords a[href="/entities/'.$otherAlias->getEntity()->getId().'#keyword-'.$otherAlias->getId().'"]');
        self::assertSelectorTextNotContains('.publication-keywords', 'Не найдено');
        self::assertStringNotContainsString('Чужое ключевое слово', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/publications/'.$this->postId(3));
        self::assertSelectorCount(1, '.publication-keywords a');
        self::assertSelectorTextContains('.publication-keywords', 'Программа');
        self::assertSelectorTextNotContains('.publication-keywords', 'Встреча');
        $db->executeStatement('DELETE FROM user_sources WHERE id = :id', ['id' => $source->getId()]);
        $this->client->request('GET', '/publications/1');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.publication-links', 'Источник удалён из реестра');
        self::assertSelectorNotExists('.publication-links a[href^="/sources/"]');
    }

    public function testNewColumnsPreserveExistingPreferences(): void
    {
        [$user] = $this->materials();
        $preferences = static::getContainer()->get(FeedPreferences::class);
        $old = $preferences->defaults();
        $old['columns'] = array_values(array_filter($old['columns'], fn ($column) => !in_array($column['key'], ['entities', 'edited_at', 'actions'], true)));
        $old['columns'] = array_reverse($old['columns']);
        $old['columns'][0]['width'] = 333;
        $old['columns'][0]['visible'] = true;
        $old['sort'] = 'title'; $old['direction'] = 'asc'; $old['page_size'] = 10;
        $this->em()->getConnection()->executeStatement('UPDATE users SET feed_preferences = :data WHERE id = :id', ['id' => $user->getId(), 'data' => json_encode($old, JSON_THROW_ON_ERROR)]);
        $actual = $preferences->get($user->getId());
        self::assertEquals($old['columns'], array_slice($actual['columns'], 0, count($old['columns'])));
        self::assertSame(['entities', 'edited_at', 'actions'], array_column(array_slice($actual['columns'], count($old['columns'])), 'key'));
        self::assertSame('title', $actual['sort']);
        self::assertSame('asc', $actual['direction']);
        self::assertSame(10, $actual['page_size']);
        $this->client->request('GET', '/publications');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('thead th:first-child', 'Заметки');
        self::assertSelectorExists('td[data-column="entities"]');
        self::assertSelectorExists('td[data-column="actions"]');
    }

    public function testListDeletionRequiresConfirmationCsrfAndOwnership(): void
    {
        [$user, $source, $entity] = $this->materials();
        foreach ([['/sources', '/sources/'.$source->getId().'/delete'], ['/entities', '/entities/'.$entity->getId().'/delete'], ['/publications', '/publications/'.$this->postId(3).'/delete'], ['/publications/all', '/publications/1/delete?list=all']] as [$list, $url]) {
            $this->client->request('GET', $list);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('a.delete-link[href="'.$url.'"][aria-label]');
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('form[method="post"] input[name="_token"]');
            $this->client->request('POST', $url, ['_token' => 'invalid']);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(3, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM user_posts'));
        $this->client->loginUser($this->createUser('other@example.test', ['ROLE_ADMIN']));
        foreach (['/publications/1/delete', '/sources/'.$source->getId().'/delete', '/entities/'.$entity->getId().'/delete'] as $url) {
            $this->client->request('GET', $url); self::assertResponseStatusCodeSame(404);
            $this->client->request('POST', $url, ['_token' => 'invalid']); self::assertResponseStatusCodeSame(404);
        }
        self::assertSame(3, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM user_posts'));
    }

    public function testDeletingClusterMemberKeepsSharedPostAndRepairsCluster(): void
    {
        [$user] = $this->materials();
        $db = $this->em()->getConnection();
        $other = $this->createUser('other@example.test');
        $db->executeStatement('INSERT INTO user_posts (workspace_id, post_id, first_seen_at, expires_at, retention_timezone, grouping_locked) SELECT :workspace, post_id, first_seen_at, expires_at, retention_timezone, FALSE FROM user_posts WHERE id = 1', ['workspace' => $other->getWorkspace()->getId()]);
        $crawler = $this->client->request('GET', '/publications/1/delete?list=all');
        $this->client->submit($crawler->filter('main form[method="post"]')->form());
        self::assertResponseRedirects('/publications/all', 303);
        self::assertFalse($db->fetchOne('SELECT 1 FROM user_posts WHERE id = 1'));
        self::assertSame(1, $db->fetchOne('SELECT COUNT(*) FROM user_posts WHERE workspace_id = :workspace AND post_id = 1', ['workspace' => $other->getWorkspace()->getId()]));
        self::assertSame(3, $db->fetchOne('SELECT COUNT(*) FROM posts'));
        self::assertNull($db->fetchOne('SELECT cluster_id FROM user_posts WHERE id = :id', ['id' => $this->postId(2)]));
        self::assertNotNull($db->fetchOne('SELECT archived_at FROM publication_clusters WHERE id = 1'));
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM post_search_matches WHERE user_post_id = 1'));
        $this->client->request('GET', '/publications/1'); self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/publications'); self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, 'tr[data-material-kind="post"]');
        self::assertSelectorCount(0, 'tr[data-material-kind="cluster"]');
    }

    public function testDeletingMemberClearsEditedTextAndRepairsManualRepresentative(): void
    {
        [$user] = $this->materials();
        $workspace = $user->getWorkspace();
        $actions = static::getContainer()->get(MaterialActions::class);
        $display = static::getContainer()->get(TextRetention::class)->clusterDisplay($workspace, 1);
        $actions->editCluster($workspace, 1, 'Ручной кластер', 'Изменённый текст', (int) $display['source_id']);
        $clusters = static::getContainer()->get(ClusterActions::class);
        $clusters->deletePost($workspace->getId(), (int) $display['source_id']);
        $db = $this->em()->getConnection();
        self::assertNull($db->fetchOne('SELECT edited_text FROM publication_clusters WHERE id = 1'));
        self::assertNull($db->fetchOne('SELECT edited_text_user_post_id FROM publication_clusters WHERE id = 1'));
        self::assertNotNull($db->fetchOne('SELECT representative_user_post_id FROM publication_clusters WHERE id = 1'));
        self::assertNull($db->fetchOne('SELECT archived_at FROM publication_clusters WHERE id = 1'));
        $this->client->request('GET', '/clusters/1'); self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Изменённый текст', $this->client->getResponse()->getContent());
        $remaining = (int) $db->fetchOne('SELECT id FROM user_posts WHERE cluster_id = 1');
        $clusters->deletePost($workspace->getId(), $remaining);
        self::assertNotNull($db->fetchOne('SELECT archived_at FROM publication_clusters WHERE id = 1'));
    }
}
