<?php

declare(strict_types=1);
namespace App\Tests\Functional;

use App\Crm\Service\MaterialFeed;
use App\Sources\Entity\UserSource;
use App\Search\Service\ActiveSearchResolver;
use App\Notifications\Service\{TelegramConfiguration,TelegramSubscriptions};
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class CompactInteractionTest extends ApplicationTestCase
{
    use SourceFixtures;

    public function testMultipleSourceFiltersCombineAlternativesAndKeepWorkspaceBoundaries(): void
    {
        $user=$this->createUser(); $other=$this->createUser('other@example.test');
        $a=$this->source($user,123)->setType('Школа')->setTags(['Север']);
        $b=$this->source($user,456)->setType('Газета')->setTags(['Юг']);
        $c=$this->source($user,789)->setType('Музей')->setTags(['Запад']);
        $g=$this->group($user,'Группа А'); $h=$this->group($user,'Группа Б'); $foreign=$this->group($other,'Скрытая группа');
        $a->addGroup($g); $b->addGroup($h); $c->addGroup($g); $this->em()->flush();
        $this->client->loginUser($user);
        $this->client->request('GET','/sources',['group'=>[$g->getId(),$h->getId()],'type'=>['Школа','Газета'],'tag'=>['север','Юг']]);
        self::assertResponseIsSuccessful(); self::assertSelectorCount(2,'tr[data-source-id]');
        foreach (['group','type','tag'] as $key) { self::assertSelectorExists('select[multiple][name="'.$key.'[]"]'); }
        $this->client->request('GET','/sources',['group'=>[$g->getId()],'tag'=>['Юг']]); self::assertSelectorCount(0,'tr[data-source-id]');
        $this->client->request('GET','/sources',['group'=>[$foreign->getId()]]); self::assertResponseStatusCodeSame(404);
        $this->client->request('GET','/sources',['type'=>[['invalid']]]); self::assertResponseStatusCodeSame(400);
    }

    public function testSourceStatesAreThreeAndPausedCardStillShowsApplicableKeywords(): void
    {
        $user=$this->createUser(); $source=$this->source($user); $id=$source->getId();
        $alias=$this->alias($this->watchEntity($user),'Учебное слово'); $alias->getSubscription()->addSource($source); $this->em()->flush();
        $this->client->loginUser($user); $db=$this->em()->getConnection();
        foreach (['pending'=>'Работает','active'=>'Работает','error'=>'Недоступен','access_denied'=>'Недоступен','unavailable'=>'Недоступен'] as $technical=>$label) {
            $db->executeStatement('UPDATE user_sources SET technical_status=:state WHERE id=:id',['state'=>$technical,'id'=>$id]);
            $this->client->request('GET','/sources/'.$id); self::assertSelectorTextContains('.badge',$label);
            self::assertSelectorTextNotContains('main','Ожидает проверки'); self::assertSelectorTextNotContains('main','Проверки VK');
        }
        $db->executeStatement('UPDATE user_sources SET monitoring_enabled=FALSE WHERE id=:id',['id'=>$id]);
        $this->client->request('GET','/sources/'.$id); self::assertSelectorTextContains('.badge','Приостановлен');
        self::assertSelectorTextContains('main','Учебное слово'); self::assertSelectorTextContains('main','Контролируемая сущность');
        self::assertSame([],static::getContainer()->get(ActiveSearchResolver::class)->forSourceId($id));
        self::assertCount(1,static::getContainer()->get(ActiveSearchResolver::class)->forSourceId($id,false));
        $this->client->request('GET','/sources',['state'=>'active']); self::assertSelectorCount(0,'tr[data-source-id]');
        $this->client->request('GET','/sources',['state'=>'paused']); self::assertSelectorCount(1,'tr[data-source-id]');
    }

    public function testFeedMultipleFiltersAndUnchangedRevisionFilter(): void
    {
        $user=$this->createUser();
        $tester=new CommandTester((new Application(static::$kernel))->find('app:seed-demo'));
        self::assertSame(0,$tester->execute(['email'=>$user->getEmail(),'--posts'=>24]));
        $db=$this->em()->getConnection(); $ids=$db->fetchFirstColumn('SELECT id FROM user_sources ORDER BY id');
        $g=$this->group($user,'Первая'); $h=$this->group($user,'Вторая');
        $a=$this->em()->find(UserSource::class,$ids[0]); $b=$this->em()->find(UserSource::class,$ids[1]);
        $a->setType('Тип А')->setTags(['Тег А'])->addGroup($g); $b->setType('Тип Б')->setTags(['Тег Б'])->addGroup($h); $this->em()->flush();
        $feed=static::getContainer()->get(MaterialFeed::class);
        $filters=$feed->filters(['status'=>[],'group'=>[$g->getId(),$h->getId()],'type'=>['Тип А','Тип Б'],'tag'=>['Тег А','Тег Б'],'edited'=>'no','grouped'=>'no']);
        $page=$feed->page($user,$filters,1,['page_size'=>100]); self::assertGreaterThan(0,$page['count']);
        foreach ($page['rows'] as $row) { foreach ($row['members'] as $member) { self::assertNull($member['edited_at']); self::assertContains($member['source_name'],[$a->getName(),$b->getName()]); } }
        $filters['tag']=['Не существующий тег']; self::assertSame(0,$feed->page($user,$filters,1)['count']);
        self::assertSame(['new','postponed','review_required'],$feed->filters([])['status']);
        self::assertSame([],$feed->filters(['status'=>['']])['status']);
        self::assertSame('deleted',$feed->filters(['availability'=>'missing'])['availability']);
        $this->client->loginUser($user); $this->client->request('GET','/publications');
        self::assertSelectorNotExists('details > summary:first-child:contains("Фильтры")');
        self::assertSelectorNotExists('#filter-status option[value="active"]');
        self::assertSelectorExists('#filter-edited option[value="no"]'); self::assertSelectorNotExists('#filter-availability option[value="missing"]');
    }

    public function testReviewAjaxSavesResultsClearsThemAndRejectsInvalidState(): void
    {
        $user=$this->createUser(); $tester=new CommandTester((new Application(static::$kernel))->find('app:seed-demo'));
        self::assertSame(0,$tester->execute(['email'=>$user->getEmail(),'--posts'=>12]));
        $this->client->loginUser($user); $crawler=$this->client->request('GET','/publications',['status'=>[]]);
        $form=$crawler->filter('tr[data-material-id] form[data-autosave="review"]')->first()->form(); $values=$form->getPhpValues(); $url=$form->getUri();
        $headers=['HTTP_X_REQUESTED_WITH'=>'XMLHttpRequest'];
        $this->client->request('POST',$url,array_replace($values,['action'=>'review','status'=>'postponed','results'=>['agitation','possible_violation']]),[],$headers);
        self::assertResponseIsSuccessful(); $data=json_decode($this->client->getResponse()->getContent(),true);
        self::assertTrue($data['saved']); self::assertSame('postponed',$data['status']); self::assertCount(2,$data['results']);
        $this->client->request('POST',$url,array_replace($values,['action'=>'results','results'=>[]]),[],$headers);
        self::assertResponseIsSuccessful(); self::assertSame([],json_decode($this->client->getResponse()->getContent(),true)['results']);
        $this->client->request('POST',$url,array_replace($values,['action'=>'status','status'=>'invalid']),[],$headers); self::assertResponseStatusCodeSame(422);
        $this->client->request('POST',$url,array_replace($values,['_token'=>'invalid','status'=>'reviewed']),[],$headers); self::assertResponseStatusCodeSame(403);
        $this->client->request('POST',$url,array_replace($values,['action'=>'status','status'=>'postponed']),[],$headers);
        self::assertSame('postponed',json_decode($this->client->getResponse()->getContent(),true)['status']);
    }

    public function testTelegramLinkExpiresAndCannotConnectDisabledOwnerOrAnotherAccountChat(): void
    {
        $user=$this->createUser(); $other=$this->createUser('other@example.test'); $db=$this->em()->getConnection();
        $config=new TelegramConfiguration('123456:telegram-test-secret-123456789','MonitoringTestBot','test-secret');
        $service=new TelegramSubscriptions($db,$config,new LockFactory(new InMemoryStore())); $ws=$user->getWorkspace()->getId();
        $code=$service->begin($ws,$user->getTimezone()); $service->connectFromLink($code,'-123'); self::assertNull($service->get($ws,$user->getTimezone())['chat_id']);
        $db->executeStatement("UPDATE telegram_subscriptions SET link_expires_at=CURRENT_TIMESTAMP-INTERVAL '1 minute'");
        $service->connectFromLink($code,'12345'); self::assertNull($service->get($ws,$user->getTimezone())['chat_id']);
        $code=$service->begin($ws,$user->getTimezone()); $db->executeStatement('UPDATE users SET active=FALSE WHERE id=:id',['id'=>$user->getId()]);
        $service->connectFromLink($code,'12345'); self::assertNull($service->get($ws,$user->getTimezone())['chat_id']);
        $db->executeStatement('UPDATE users SET active=TRUE WHERE id=:id',['id'=>$user->getId()]); $service->connectFromLink($code,'12345');
        self::assertTrue($service->connected($service->get($ws,$user->getTimezone())));
        $otherWs=$other->getWorkspace()->getId(); $code=$service->begin($otherWs,$other->getTimezone());
        try { $service->connectFromLink($code,'12345'); self::fail('Duplicate chat accepted'); } catch (\DomainException) {}
        self::assertNull($service->get($otherWs,$other->getTimezone())['chat_id']);
        $service->connectFromLink($code,'67890'); self::assertSame('67890',$service->get($otherWs,$other->getTimezone())['chat_id']);
    }
}
