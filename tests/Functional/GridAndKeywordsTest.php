<?php

declare(strict_types=1);
namespace App\Tests\Functional;

use App\Crm\Service\{MaterialActions,MaterialFeed,FeedPreferences,SavedFilters};
use App\Integration\Value\{Publication,SearchQuery};
use App\Publications\Service\TextRetention;
use App\Search\Service\KeywordMatcher;
use App\Integration\Service\SearchPlanner;
use App\Notifications\Service\{TelegramConfiguration,TelegramApiClient};
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class GridAndKeywordsTest extends ApplicationTestCase
{
    use SourceFixtures;
    private function seed(): \App\Identity\Entity\User
    {
        $user=$this->createUser();
        $tester=new CommandTester((new Application(static::$kernel))->find('app:seed-demo'));
        self::assertSame(0,$tester->execute(['email'=>$user->getEmail(),'--posts'=>60]),$tester->getDisplay());
        $this->client->loginUser($user); return $user;
    }
    public function testMorphologyPreservesPhraseOrderAndExactSubstringMode(): void
    {
        $matcher=static::getContainer()->get(KeywordMatcher::class); $now=new \DateTimeImmutable('now UTC');
        $posts=[new Publication(-123,1,$now,'Обсуждение НАРОДНОЙ — программы.'),new Publication(-123,2,$now,'Программа народная'),new Publication(-123,3,$now,'Народная важная программа'),new Publication(-123,4,$now,'Работа котельной'),new Publication(-123,5,$now,'Рассказываем о котах')];
        $matches=$matcher->match($posts,[new SearchQuery(1,123,'народная программа',false),new SearchQuery(2,123,'народная программа',true),new SearchQuery(3,123,'кот',false),new SearchQuery(4,123,'кот',true)]);
        self::assertSame([1],array_column($matches[1],'postId')); self::assertSame([],$matches[2]);
        self::assertSame([5],array_column($matches[3],'postId')); self::assertSame([4,5],array_column($matches[4],'postId'));
    }
    public function testMorphologyKeepsInitialsPrepositionsAndUserInputLiteral(): void
    {
        $now=new \DateTimeImmutable('now UTC'); $matcher=static::getContainer()->get(KeywordMatcher::class);
        $posts=[new Publication(-123,1,$now,'Кандидата А поддержали за программу'),new Publication(-123,2,$now,'Кандидат Б против программы')];
        $matches=$matcher->match($posts,[new SearchQuery(1,123,'кандидат А',false),new SearchQuery(2,123,'за программа',false),new SearchQuery(3,123,'or ! (программа)',false)]);
        self::assertSame([1],array_column($matches[1],'postId')); self::assertSame([1],array_column($matches[2],'postId')); self::assertSame([],$matches[3]);
    }
    public function testSourceTaskIsSharedAcrossModesAndCancelsChangedExpression(): void
    {
        $user=$this->createUser(); $source=$this->source($user); $alias=$this->alias($this->watchEntity($user),'Программа'); $alias->getSubscription()->addSource($source); $this->em()->flush();
        $db=$this->em()->getConnection(); $db->executeStatement("UPDATE sources SET verified=TRUE,verified_at=CURRENT_TIMESTAMP AT TIME ZONE 'UTC'");
        $planner=static::getContainer()->get(SearchPlanner::class); $planner->request($source->getId());
        $task=(int)$db->fetchOne("SELECT id FROM search_tasks WHERE kind='search'");
        self::assertSame(1, $db->fetchOne("SELECT COUNT(*) FROM search_tasks WHERE kind='search'"));
        self::assertSame($task,$planner->task($source->getSource()->getId(),'search'));
        $alias->setExactMatch(false); $this->em()->flush();
        self::assertSame([],static::getContainer()->get(\App\Publications\Service\PublicationStore::class)->audience($task));
    }
    public function testStagesResultsAndDefaultFilterAreIndependent(): void
    {
        $user=$this->seed(); $ws=$user->getWorkspace()->getId(); $db=$this->em()->getConnection(); $actions=static::getContainer()->get(MaterialActions::class);
        $id=(int)$db->fetchOne('SELECT id FROM user_posts WHERE cluster_id IS NULL ORDER BY id LIMIT 1');
        $actions->status($ws,'post',$id,'reviewed',[]);
        $this->client->request('GET','/publications'); self::assertSelectorNotExists('tr[data-material-kind="post"][data-material-id="'.$id.'"]');
        $this->client->request('GET','/publications',['status'=>'reviewed']); self::assertSelectorExists('tr[data-material-id="'.$id.'"]');
        $actions->results($ws,'post',$id,['agitation','possible_violation','agitation']);
        self::assertSame(['agitation','possible_violation'],json_decode($db->fetchOne('SELECT review_results FROM user_posts WHERE id=:id',['id'=>$id]),true));
        self::assertSame('reviewed',$db->fetchOne('SELECT review_status FROM user_posts WHERE id=:id',['id'=>$id]));
        try { $actions->status($ws,'post',$id,'new',['invalid']); self::fail('Invalid result accepted'); } catch (\DomainException) {}
        self::assertSame('reviewed',$db->fetchOne('SELECT review_status FROM user_posts WHERE id=:id',['id'=>$id]));
        $this->client->request('GET','/publications',['status'=>'all','result'=>'possible_violation']); self::assertSelectorCount(1,'tr[data-material-id]');
    }
    public function testInlineDropdownsUpdateClusterAndAllowEmptyResults(): void
    {
        $user=$this->seed(); $db=$this->em()->getConnection(); $id=(int)$db->fetchOne('SELECT id FROM publication_clusters ORDER BY id LIMIT 1');
        $crawler=$this->client->request('GET','/publications',['status'=>'all']);
        $form=$crawler->filter('tr[data-material-kind="cluster"][data-material-id="'.$id.'"] form')->first()->form();
        $this->client->submit($form,['status'=>'postponed']); self::assertResponseRedirects('/publications',303);
        self::assertSame('postponed',$db->fetchOne('SELECT review_status FROM publication_clusters WHERE id=:id',['id'=>$id]));
        $crawler=$this->client->request('GET','/clusters/'.$id); $token=$crawler->filter('input[name="_token"]')->first()->attr('value');
        $this->client->request('POST','/crm/cluster/'.$id.'/action',['_token'=>$token,'action'=>'review','status'=>'reviewed','results'=>[]]); self::assertResponseStatusCodeSame(303);
        self::assertSame('[]',$db->fetchOne('SELECT review_results::text FROM publication_clusters WHERE id=:id',['id'=>$id]));
    }
    public function testClusterTextEditingExpiresAndFallsBackWhileNotesAndTitleRemain(): void
    {
        $user=$this->seed(); $ws=$user->getWorkspace(); $db=$this->em()->getConnection(); $retention=static::getContainer()->get(TextRetention::class); $actions=static::getContainer()->get(MaterialActions::class);
        $id=(int)$db->fetchOne('SELECT id FROM publication_clusters ORDER BY id LIMIT 1'); $display=$retention->clusterDisplay($ws,$id);
        $actions->editCluster($ws,$id,'Учебная встреча','Изменённый текст, который нужно удалить',(int)$display['source_id']);
        self::assertSame('Изменённый текст, который нужно удалить',$retention->clusterText($ws,$id));
        $actions->notes($ws->getId(),'cluster',$id,'Собственная заметка',0);
        $db->executeStatement("UPDATE user_posts SET first_seen_at=CURRENT_TIMESTAMP-INTERVAL '10 days',expires_at=CURRENT_TIMESTAMP-INTERVAL '3 days' WHERE id=:id",['id'=>$display['source_id']]);
        $fallback=$retention->clusterDisplay($ws,$id); self::assertNotNull($fallback['text']); self::assertNotSame((int)$display['source_id'],(int)$fallback['source_id']);
        $this->client->request('GET','/clusters/'.$id); self::assertResponseIsSuccessful(); self::assertStringNotContainsString('Изменённый текст, который нужно удалить',$this->client->getResponse()->getContent()); self::assertSelectorTextContains('h1','Учебная встреча');
        self::assertSelectorNotExists('button[value="representative"]'); self::assertSelectorTextNotContains('body','Представительный');
        $retention->clean(); self::assertNull($db->fetchOne('SELECT edited_text FROM publication_clusters WHERE id=:id',['id'=>$id]));
        self::assertSame('Собственная заметка',$db->fetchOne('SELECT notes FROM publication_clusters WHERE id=:id',['id'=>$id]));
        self::assertSame(0,(int)$db->fetchOne("SELECT COUNT(*) FROM crm_operations WHERE details::text LIKE '%Изменённый текст%"."'"));
    }
    public function testNotesHaveSingleFieldHistoryAndConflictProtection(): void
    {
        $user=$this->seed(); $actions=static::getContainer()->get(MaterialActions::class); $ws=$user->getWorkspace()->getId(); $db=$this->em()->getConnection();
        $id=(int)$db->fetchOne("SELECT id FROM user_posts WHERE notes_revision=0 ORDER BY id LIMIT 1");
        $actions->notes($ws,'post',$id,'Первый текст',0); $actions->notes($ws,'post',$id,'',1);
        self::assertSame(2,(int)$db->fetchOne("SELECT COUNT(*) FROM material_note_revisions WHERE target_kind='post' AND target_id=:id",['id'=>$id]));
        self::assertSame('',$db->fetchOne('SELECT notes FROM user_posts WHERE id=:id',['id'=>$id]));
        $this->expectException(ConflictHttpException::class); $actions->notes($ws,'post',$id,'Устаревший текст',1);
    }
    public function testSavedFiltersUpdateByNameAndStayPrivate(): void
    {
        $user=$this->seed(); $saved=static::getContainer()->get(SavedFilters::class); $ws=$user->getWorkspace()->getId();
        $id=$saved->save($ws,'  Мой   фильтр ',['status'=>'all']);
        $count=(int)$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM saved_filters WHERE workspace_id=:workspace',['workspace'=>$ws]);
        $this->client->request('GET','/publications',['saved'=>$id]);
        self::assertInputValueSame('name','Мой фильтр'); self::assertSelectorNotExists('.saved-filters a[href$="/edit"]');
        $this->client->submitForm('Применить фильтры',['status'=>['postponed']],'GET'); self::assertResponseIsSuccessful();
        self::assertInputValueSame('name','Мой фильтр'); self::assertSelectorExists('#filter-status option[value="postponed"][selected]');
        $this->client->submitForm('Сохранить фильтр',['name'=>'  МОЙ   фильтр ']); self::assertResponseRedirects('/publications?saved='.$id,303);
        self::assertSame(['postponed'],$saved->get($ws,$id)['filters']['status']);
        self::assertSame($count,(int)$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM saved_filters WHERE workspace_id=:workspace',['workspace'=>$ws]));
        $this->client->followRedirect(); self::assertInputValueSame('name','МОЙ фильтр');
        $this->client->submitForm('Сохранить фильтр',['name'=>'Другой фильтр']); self::assertResponseStatusCodeSame(303);
        self::assertSame($count+1,(int)$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM saved_filters WHERE workspace_id=:workspace',['workspace'=>$ws]));
        $other=$this->createUser('other@example.test'); $otherWs=$other->getWorkspace()->getId();
        $otherId=$saved->save($otherWs,'мой фильтр',['status'=>'new']); self::assertNotSame($id,$otherId);
        self::assertSame(['postponed'],$saved->get($ws,$id)['filters']['status']);
        self::assertSame(['new'],$saved->get($otherWs,$otherId)['filters']['status']);
        $this->client->loginUser($other); $this->client->request('GET','/publications',['saved'=>$id]); self::assertResponseStatusCodeSame(404);
        $this->client->request('GET','/crm/filters/'.$id.'/edit'); self::assertResponseStatusCodeSame(404);
    }
    public function testGridPreferencesPersistOnlyForCurrentUserAndValidateFields(): void
    {
        $user=$this->seed(); $other=$this->createUser('other@example.test'); $preferences=static::getContainer()->get(FeedPreferences::class);
        $data=$preferences->defaults(); $data['page_size']=10; $data['sort']='id'; $data['direction']='asc'; $data['columns']=array_reverse($data['columns']); $data['columns'][0]['width']=333; $data['columns'][0]['visible']=true;
        $crawler=$this->client->request('GET','/publications'); $token=$crawler->filter('#feed-grid')->attr('data-preferences-token');
        $this->client->jsonRequest('POST','/crm/feed/preferences',$data,['HTTP_X_CSRF_TOKEN'=>$token]); self::assertResponseIsSuccessful();
        self::assertEquals($data,$preferences->get($user->getId())); self::assertSame(30,$preferences->get($other->getId())['page_size']);
        $this->client->request('GET','/publications',['status'=>'all','grouped'=>'no']); self::assertResponseIsSuccessful(); self::assertSelectorCount(10,'tr[data-material-id]');
        self::assertSelectorTextContains('thead th:first-child','Действия');
        $data['columns'][0]['key']='unknown'; $this->client->jsonRequest('POST','/crm/feed/preferences',$data,['HTTP_X_CSRF_TOKEN'=>$token]); self::assertResponseStatusCodeSame(400);
        $this->client->jsonRequest('POST','/crm/feed/preferences',$preferences->defaults()); self::assertResponseStatusCodeSame(403);
    }
    public function testSourceTypeFilteringAndTagCreationArePrivate(): void
    {
        $user=$this->createUser(); $a=$this->source($user,123); $b=$this->source($user,456); $b->setType('Газета'); $this->em()->flush();
        $this->client->loginUser($user); $crawler=$this->client->request('GET','/sources',['type'=>'Газета','group'=>'','enabled'=>'','tag'=>'','q'=>'']); self::assertResponseIsSuccessful(); self::assertSelectorCount(1,'tr[data-source-id]');
        self::assertSelectorExists('select[name="type[]"][data-search]'); $token=$crawler->filter('body')->attr('data-tag-token');
        $this->client->request('POST','/source-tags',['_token'=>$token,'name'=>'Новый тег']); self::assertResponseStatusCodeSame(201);
        $this->client->request('GET','/sources/new'); self::assertSelectorExists('input[data-tags]'); self::assertContains('Новый тег',json_decode($this->client->getCrawler()->filter('input[data-tags]')->attr('data-options'),true));
        $other=$this->createUser('other@example.test'); $this->client->loginUser($other); $this->client->request('GET','/sources'); self::assertStringNotContainsString('Новый тег',$this->client->getResponse()->getContent());
    }
    public function testTelegramDemoNeverCallsHttp(): void
    {
        $http=new MockHttpClient(); $config=new TelegramConfiguration('0:DEMO_ONLY_NEVER_SEND_REQUESTS_00000000','ExampleDemoBot','secret',true); $api=new TelegramApiClient($http,$config);
        self::assertSame([],$api->call('getUpdates',[])); self::assertSame('1',(new \App\Notifications\Channel\TelegramNotificationChannel($api))->send('12345','Учебная сводка'));
        self::assertSame(0,$http->getRequestsCount());
    }
}
