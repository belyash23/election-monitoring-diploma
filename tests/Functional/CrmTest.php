<?php

declare(strict_types=1);
namespace App\Tests\Functional;

use App\Crm\Service\ClusterActions;
use App\Crm\Service\MaterialActions;
use App\Integration\Service\SearchPlanner;
use App\Integration\Value\Publication;
use App\Publications\Service\PublicationClusterer;
use App\Publications\Service\PublicationStore;
use App\Publications\Service\TextRetention;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class CrmTest extends ApplicationTestCase
{
    use SourceFixtures;
    private function setupMaterials(): array
    {
        $user = $this->createUser(); $source = $this->source($user);
        $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE sources SET verified = TRUE, verified_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");
        $alias = $this->alias($this->watchEntity($user), 'Программа'); $alias->getSubscription()->addSource($source); $this->em()->flush();
        $run = static::getContainer()->get(SearchPlanner::class)->request($source->getId());
        $task = (int) $db->fetchOne('SELECT task_id FROM search_run_tasks WHERE run_id = :run', ['run' => $run]);
        $db->transactional(fn () => static::getContainer()->get(PublicationStore::class)->store($task, [new Publication(-123, 1, new \DateTimeImmutable('2026-01-01 UTC'), 'Программа один'), new Publication(-123, 2, new \DateTimeImmutable('2026-01-02 UTC'), 'Программа один'), new Publication(-123, 3, new \DateTimeImmutable('2026-01-03 UTC'), 'Уникальный материал')]));
        $this->client->loginUser($user);
        return [$user, $source, $alias];
    }
    private function actions(): MaterialActions { return static::getContainer()->get(MaterialActions::class); }
    private function clusters(): ClusterActions { return static::getContainer()->get(ClusterActions::class); }
    public function testFeedShowsOneClusterAndOneSingletonAndSupportsFilters(): void
    {
        [$user, $source, $alias] = $this->setupMaterials();
        $this->client->request('GET', '/publications'); self::assertResponseIsSuccessful(); self::assertSelectorCount(1, 'tr[data-material-kind="cluster"]'); self::assertSelectorCount(1, 'tr[data-material-kind="post"]'); self::assertStringContainsString('Программа один', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/publications', ['grouped' => 'yes', 'source' => $source->getId(), 'type' => $source->getType(), 'tag' => $source->getTags()[0], 'entity' => $alias->getEntity()->getId(), 'alias' => $alias->getId(), 'min_members' => 2, 'max_members' => 2, 'from' => '2026-01-01', 'to' => '2026-01-02']);
        self::assertResponseIsSuccessful(); self::assertSelectorCount(1, 'tr[data-material-kind="cluster"]'); self::assertSelectorCount(0, 'tr[data-material-kind="post"]');
        $this->client->request('GET', '/publications', ['grouped' => 'no']); self::assertSelectorCount(1, 'tr[data-material-kind="post"]');
        $this->client->request('GET', '/publications', ['from' => '2026-02-31']); self::assertResponseStatusCodeSame(400);
    }
    public function testIndependentStatusesAndCsrf(): void
    {
        [$user] = $this->setupMaterials(); $ws = $user->getWorkspace()->getId();
        $this->client->request('POST', '/crm/post/1/action', ['action' => 'status', 'status' => 'reviewed']); self::assertResponseStatusCodeSame(403);
        $crawler = $this->client->request('GET', '/publications/1'); $token = $crawler->filter('form[action="/crm/post/1/action"] input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/crm/post/1/action', ['_token' => $token, 'action' => 'status', 'status' => 'review_required']); self::assertResponseRedirects('/publications/1',303);
        self::assertSame('review_required', $this->em()->getConnection()->fetchOne('SELECT review_status FROM user_posts WHERE id = 1'));
        self::assertSame('new', $this->em()->getConnection()->fetchOne('SELECT review_status FROM publication_clusters WHERE id = 1'));
        $this->actions()->status($ws,'cluster',1,'reviewed');
        $this->client->request('GET','/publications',['status'=>'reviewed']); self::assertSelectorCount(1,'tr[data-material-kind="cluster"]');
        $this->expectException(\DomainException::class); $this->actions()->status($ws,'post',1,'invented');
    }
    public function testCommentRevisionsAndNotesSurviveRetention(): void
    {
        [$user] = $this->setupMaterials(); $ws = $user->getWorkspace()->getId();
        $comment = $this->actions()->writeEntry($ws,'comment','post',1,'Первый <script>опасно</script>');
        $this->actions()->writeEntry($ws,'comment',null,null,'Исправленный комментарий',$comment,1);
        $note = $this->actions()->writeEntry($ws,'note','post',1,'Личная заметка');
        $this->em()->getConnection()->executeStatement("UPDATE user_posts SET first_seen_at = CURRENT_TIMESTAMP - INTERVAL '10 days', expires_at = CURRENT_TIMESTAMP - INTERVAL '3 days'");
        static::getContainer()->get(TextRetention::class)->clean();
        $this->client->request('GET','/publications/1'); self::assertResponseIsSuccessful(); $html = $this->client->getResponse()->getContent(); self::assertStringNotContainsString('Личная заметка',$html); self::assertStringContainsString('Исправленный комментарий',$html); self::assertStringNotContainsString('Программа один',$html);
        $this->client->request('GET','/crm/entries/'.$comment.'/history'); self::assertResponseIsSuccessful(); self::assertStringContainsString('&lt;script&gt;',$this->client->getResponse()->getContent()); self::assertStringNotContainsString('<script>',$this->client->getResponse()->getContent());
        $this->actions()->deleteEntry($ws,$note,1); self::assertFalse($this->em()->getConnection()->fetchOne('SELECT 1 FROM material_entries WHERE id = :id',['id'=>$note]));
        $this->actions()->deleteEntry($ws,$comment,2); self::assertNull($this->actions()->entry($ws,$comment)['body']); self::assertSame(3,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM material_entry_revisions'));
    }
    public function testEditingCommentThroughFormAndStaleRevisionProtection(): void
    {
        [$user] = $this->setupMaterials(); $ws = $user->getWorkspace()->getId(); $id = $this->actions()->writeEntry($ws,'comment','post',1,'Версия один');
        $this->client->request('GET','/crm/entries/'.$id.'/edit'); $this->client->submitForm('Сохранить запись',['form[body]'=>'Версия два']); self::assertResponseStatusCodeSame(303);
        self::assertSame('Версия два',$this->actions()->entry($ws,$id)['body']);
        $this->expectException(ConflictHttpException::class); $this->actions()->writeEntry($ws,'comment',null,null,'Устаревшая правка',$id,1);
    }
    public function testManualSplitMoveMergeRepresentativeAndDeletePreserveHistory(): void
    {
        [$user] = $this->setupMaterials(); $ws = $user->getWorkspace()->getId();
        $note = $this->actions()->writeEntry($ws,'comment','cluster',1,'Запись исходной группы');
        $new = $this->clusters()->create($ws,[2]); $this->clusters()->move($ws,[3],$new); $this->clusters()->representative($ws,$new,3);
        self::assertSame(3,$this->em()->getConnection()->fetchOne('SELECT representative_user_post_id FROM publication_clusters WHERE id = :id',['id'=>$new]));
        static::getContainer()->get(PublicationClusterer::class)->resetAutomatic($ws);
        foreach ([1,2,3] as $id) { static::getContainer()->get(PublicationClusterer::class)->assign($id); }
        self::assertSame([1,$new,$new],$this->em()->getConnection()->fetchFirstColumn('SELECT cluster_id FROM user_posts ORDER BY id'));
        $this->clusters()->merge($ws,1,$new);
        self::assertNotNull($this->em()->getConnection()->fetchOne('SELECT archived_at FROM publication_clusters WHERE id = 1')); self::assertSame('Запись исходной группы',$this->actions()->entry($ws,$note)['body']);
        $this->clusters()->remove($ws,$new); self::assertSame([null,null,null],$this->em()->getConnection()->fetchFirstColumn('SELECT cluster_id FROM user_posts ORDER BY id'));
        static::getContainer()->get(PublicationClusterer::class)->resetAutomatic($ws); foreach ([1,2,3] as $id) { static::getContainer()->get(PublicationClusterer::class)->assign($id); }
        self::assertSame(0,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM user_posts WHERE cluster_id IS NOT NULL'));
        self::assertGreaterThan(5,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM crm_operations'));
        $this->client->request('GET','/clusters/1'); self::assertResponseIsSuccessful(); self::assertStringContainsString('Запись исходной группы',$this->client->getResponse()->getContent());
    }
    public function testForeignTargetsAreRejectedWithoutPartialMovesEvenForAdmin(): void
    {
        [$user] = $this->setupMaterials(); $other = $this->createUser('admin@example.test',['ROLE_ADMIN']);
        $this->client->loginUser($other);
        foreach (['/publications/1','/clusters/1'] as $url) { $this->client->request('GET',$url); self::assertResponseStatusCodeSame(404); }
        $note = $this->actions()->writeEntry($user->getWorkspace()->getId(),'note','post',1,'Чужая запись');
        $this->client->request('GET','/crm/entries/'.$note.'/edit'); self::assertResponseStatusCodeSame(404);
        try { $this->clusters()->move($other->getWorkspace()->getId(),[1],null); self::fail('Accepted another workspace'); } catch (NotFoundHttpException) {}
        self::assertSame(1,$this->em()->getConnection()->fetchOne('SELECT cluster_id FROM user_posts WHERE id = 1'));
        $this->client->request('GET','/publications'); self::assertResponseIsSuccessful(); self::assertSelectorCount(0,'tr[data-material-id]');
    }
    public function testSavedFiltersAndStandaloneNotesArePrivate(): void
    {
        [$user] = $this->setupMaterials(); $crawler = $this->client->request('GET','/publications',['grouped'=>'yes']);
        $token = $crawler->filter('form[action="/crm/filters/save"] input[name="_token"]')->attr('value');
        $this->client->request('POST','/crm/filters/save',['_token'=>$token,'name'=>'Группы','filters'=>['grouped'=>'yes']]); self::assertResponseStatusCodeSame(303);
        $this->client->request('GET','/publications',['saved'=>1]); self::assertResponseIsSuccessful(); self::assertSelectorCount(1,'tr[data-material-kind="cluster"]'); self::assertSelectorCount(0,'tr[data-material-kind="post"]');
        $this->client->request('GET','/notes'); self::assertResponseStatusCodeSame(404);
        $other = $this->createUser('other@example.test'); $this->client->loginUser($other);
        $this->client->request('GET','/publications',['saved'=>1]); self::assertResponseStatusCodeSame(404);

    }
    public function testSeederIsIdempotentIsolatedAndNeverCallsVk(): void
    {
        $user = $this->createUser(); $other = $this->createUser('other@example.test');
        $tester = new CommandTester((new Application(static::$kernel))->find('app:seed-demo'));
        self::assertSame(0,$tester->execute(['email'=>$user->getEmail(),'--posts'=>24]),$tester->getDisplay());
        self::assertSame(24,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM posts'));
        self::assertSame(0,$tester->execute(['email'=>$user->getEmail(),'--posts'=>24])); self::assertSame(24,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM posts'));
        self::assertSame(0,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM api_request_logs')); self::assertSame(0,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM user_sources WHERE monitoring_enabled')); self::assertSame(0,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM user_posts WHERE workspace_id = :ws',['ws'=>$other->getWorkspace()->getId()]));
        $this->client->loginUser($user); $this->client->request('GET','/publications'); self::assertResponseIsSuccessful(); self::assertSelectorExists('tr[data-material-kind="cluster"]');
        $source = $this->em()->getConnection()->fetchOne('SELECT id FROM user_sources ORDER BY id LIMIT 1'); $this->em()->getConnection()->executeStatement('UPDATE user_sources SET monitoring_enabled = TRUE');
        self::assertNull(static::getContainer()->get(SearchPlanner::class)->request((int) $source));
        self::assertSame(2,$tester->execute(['email'=>'missing@example.test']));
    }
    public function testClusterActionsThroughFormsAndRepresentativeOnLaterPages(): void
    {
        [$user] = $this->setupMaterials();
        $crawler = $this->client->request('GET','/clusters/1');
        $token = $crawler->filter('form[action="/crm/cluster/1/action"] input[name="_token"]')->first()->attr('value');
        $this->client->request('POST','/crm/cluster/1/action',['_token'=>$token,'action'=>'create','posts'=>[2]]); self::assertResponseStatusCodeSame(303);
        $new = (int) $this->em()->getConnection()->fetchOne('SELECT cluster_id FROM user_posts WHERE id = 2'); self::assertNotSame(1,$new);
        $crawler = $this->client->request('GET','/clusters/'.$new); self::assertResponseIsSuccessful();
        $token = $crawler->filter('form[action="/crm/cluster/'.$new.'/action"] input[name="_token"]')->first()->attr('value');
        $this->client->request('POST','/crm/cluster/'.$new.'/action',['_token'=>$token,'action'=>'edit','title'=>'Учебный кластер','text'=>'Программа один','text_source'=>2]); self::assertResponseStatusCodeSame(303);
        $this->client->request('GET','/clusters/'.$new,['page'=>2]); self::assertResponseIsSuccessful(); self::assertStringContainsString('Программа один',$this->client->getResponse()->getContent());
        $this->client->request('POST','/crm/cluster/'.$new.'/action',['_token'=>$token,'action'=>'delete']); self::assertResponseStatusCodeSame(303);
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT cluster_id FROM user_posts WHERE id = 2'));
    }
    public function testFeedPaginationRetainsFiltersAndExpiredBodyIsNotInHtml(): void
    {
        $user = $this->createUser(); $tester = new CommandTester((new Application(static::$kernel))->find('app:seed-demo'));
        self::assertSame(0,$tester->execute(['email'=>$user->getEmail(),'--posts'=>160]));
        $this->client->loginUser($user); $this->client->request('GET','/publications',['grouped'=>'no','status'=>'all']); self::assertResponseIsSuccessful();
        self::assertSelectorCount(30,'tr[data-material-kind="post"]');
        $this->client->clickLink('Следующая →'); self::assertResponseIsSuccessful(); self::assertStringContainsString('grouped=no',$this->client->getRequest()->getUri());
        $this->client->request('GET','/publications'); self::assertStringNotContainsString('Учебная программа: публикация с истёкшим сроком',$this->client->getResponse()->getContent());
    }
    public function testCrossWorkspaceBulkOperationRollsBackAndInvalidInputsDoNotWrite(): void
    {
        [$user] = $this->setupMaterials(); $other = $this->createUser('other@example.test'); $ws = $user->getWorkspace()->getId();
        $this->em()->getConnection()->executeStatement('UPDATE user_posts SET workspace_id = :ws WHERE id = 3',['ws'=>$other->getWorkspace()->getId()]);
        try { $this->clusters()->create($ws,[1,3]); self::fail('Foreign post accepted'); } catch (NotFoundHttpException) {}
        self::assertSame(1,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM publication_clusters')); self::assertSame(1,$this->em()->getConnection()->fetchOne('SELECT cluster_id FROM user_posts WHERE id = 1'));
        $this->client->request('GET','/publications',['min_members'=>5,'max_members'=>2]); self::assertResponseStatusCodeSame(400);
        $this->client->request('POST','/crm/post/1/action',['action'=>'entry','body'=>'Текст','entry_kind'=>'note']); self::assertResponseStatusCodeSame(403); self::assertSame(0,$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM material_entries'));
    }

}
