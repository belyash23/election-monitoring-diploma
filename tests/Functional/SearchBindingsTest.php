<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Search\Entity\WatchAlias;
use App\Search\Entity\WatchEntity;
use App\Search\Service\ActiveSearchResolver;
use App\Sources\Entity\UserSource;

final class SearchBindingsTest extends ApplicationTestCase
{
    use SourceFixtures;

    public function testNoImplicitSearchUntilUserCreatesABinding(): void
    {
        $owner = $this->createUser(); $source = $this->source($owner);
        $alias = $this->alias($this->watchEntity($owner));
        $resolver = static::getContainer()->get(ActiveSearchResolver::class);
        self::assertSame([], $resolver->forSource($source));
        $alias->getSubscription()->addSource($source); $this->em()->flush();
        self::assertCount(1, $resolver->forSource($source));
    }

    public function testDynamicGlobalAndGroupBindingsDeduplicateOverlappingTargets(): void
    {
        $owner = $this->createUser(); $other = $this->createUser('other@example.test');
        $source = $this->source($owner); $otherSource = $this->source($other);
        $group = $this->group($owner);
        $entity = $this->watchEntity($owner);
        $global = $this->alias($entity, 'Все источники'); $global->getSubscription()->setAllSources(true);
        $groupAlias = $this->alias($entity, 'Группа'); $groupAlias->getSubscription()->addGroup($group);
        $source->addGroup($group); $groupAlias->getSubscription()->addSource($source);
        $this->em()->flush();
        $resolver = static::getContainer()->get(ActiveSearchResolver::class);
        self::assertCount(2, $resolver->forSource($source));
        self::assertSame([], $resolver->forSource($otherSource));
        $later = $this->source($owner, 456);
        self::assertCount(1, $resolver->forSource($later));
        $later->addGroup($group); $this->em()->flush();
        self::assertCount(2, $resolver->forSource($later));
        $later->removeGroup($group); $this->em()->flush();
        self::assertCount(1, $resolver->forSource($later));
    }

    public function testDisabledEntityAliasAndSourceAreExcluded(): void
    {
        $owner = $this->createUser(); $source = $this->source($owner); $entity = $this->watchEntity($owner); $alias = $this->alias($entity);
        $alias->getSubscription()->setAllSources(true); $this->em()->flush();
        $resolver = static::getContainer()->get(ActiveSearchResolver::class);
        self::assertCount(1, $resolver->forSource($source));
        $alias->setActive(false); $this->em()->flush(); self::assertSame([], $resolver->forSource($source));
        $alias->setActive(true); $entity->setActive(false); $this->em()->flush(); self::assertSame([], $resolver->forSource($source));
        $entity->setActive(true); $source->setMonitoringEnabled(false); $this->em()->flush(); self::assertSame([], $resolver->forSource($source));
    }

    public function testUserCreatesEntityAliasAndMultipleBindingsThroughForms(): void
    {
        $owner = $this->createUser(); $source = $this->source($owner); $group = $this->group($owner);
        $sourceId = $source->getId(); $groupId = $group->getId();
        $this->client->loginUser($owner);
        $this->client->request('GET', '/entities/new');
        $this->client->submitForm('Сохранить', ['form[name]' => 'Андрей Исаев', 'form[description]' => 'Описание']);
        self::assertResponseRedirects(); $this->client->followRedirect(); self::assertResponseIsSuccessful();
        $entity = $this->em()->getRepository(WatchEntity::class)->findOneBy(['name' => 'Андрей Исаев']);
        $this->client->request('GET', '/entities/'.$entity->getId().'/aliases/new');
        self::assertResponseRedirects('/entities/'.$entity->getId().'#keyword-new');
        $this->client->followRedirect();
        $this->client->submitForm('Добавить ключевое слово', ['keyword_new[expression]' => '  Андрей   Исаев ', 'keyword_new[subscription][sources]' => [$sourceId], 'keyword_new[subscription][groups]' => [$groupId]]);
        self::assertResponseRedirects(); $this->client->followRedirect(); self::assertResponseIsSuccessful();
        $alias = $this->em()->getRepository(WatchAlias::class)->findOneBy(['expression' => 'Андрей Исаев']);
        self::assertNotNull($alias); self::assertCount(1, $alias->getSubscription()->getSources()); self::assertCount(1, $alias->getSubscription()->getGroups());
        $this->client->request('GET', '/sources/'.$sourceId); self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Андрей Исаев');
        $crawler=$this->client->request('GET', '/entities/'.$entity->getId());
        $name='keyword_'.$alias->getId();
        self::assertSelectorExists('form#'.$name.'[data-autosave="keyword"]');
        self::assertSelectorExists('input[form="'.$name.'"][name="'.$name.'[expression]"]');
        $token=$crawler->filter('#'.$name.'__token')->attr('value');
        $this->client->request('POST','/aliases/'.$alias->getId().'/edit',[$name=>['_token'=>$token,'expression'=>'Андрей Исаев','subscription'=>['sources'=>[$sourceId],'groups'=>[$groupId]]]],[],['HTTP_X_REQUESTED_WITH'=>'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        self::assertTrue(json_decode($this->client->getResponse()->getContent(),true)['saved']);
        $this->client->request('GET', '/sources/'.$sourceId);
        self::assertStringNotContainsString('Андрей Исаев', $this->client->getResponse()->getContent());
    }

    public function testDuplicateAliasIsRejectedAndForeignTargetsCannotBeInjected(): void
    {
        $owner = $this->createUser(); $other = $this->createUser('other@example.test');
        $entity = $this->watchEntity($owner); $alias = $this->alias($entity, 'Тестовая фраза');
        $foreignSource = $this->source($other); $foreignGroup = $this->group($other, 'PRIVATE');
        $this->client->loginUser($owner);
        $this->client->request('GET', '/entities/'.$entity->getId());
        $this->client->submitForm('Добавить ключевое слово', ['keyword_new[expression]' => ' тестовая  ФРАЗА ']);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('GET', '/aliases/'.$alias->getId().'/edit');
        self::assertResponseRedirects('/entities/'.$entity->getId().'#keyword-'.$alias->getId());
        $crawler=$this->client->followRedirect();
        self::assertStringNotContainsString('PRIVATE', $this->client->getResponse()->getContent());
        $name='keyword_'.$alias->getId();
        $values=[$name=>['_token'=>$crawler->filter('#'.$name.'__token')->attr('value'),'expression'=>'Тестовая фраза','active'=>'1','subscription'=>['sources'=>[$foreignSource->getId()],'groups'=>[$foreignGroup->getId()]]]];
        $this->client->request('POST', '/aliases/'.$alias->getId().'/edit', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM search_subscription_sources'));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM search_subscription_groups'));
    }

    public function testForeignResourceRoutesReturn404EvenForAdministrator(): void
    {
        $owner = $this->createUser(); $other = $this->createUser('admin@example.test', ['ROLE_USER', 'ROLE_ADMIN']);
        $source = $this->source($owner); $group = $this->group($owner); $entity = $this->watchEntity($owner); $alias = $this->alias($entity);
        $this->client->loginUser($other);
        $paths = ['/sources/'.$source->getId(), '/sources/'.$source->getId().'/edit', '/sources/'.$source->getId().'/delete',
            '/source-groups/'.$group->getId().'/edit', '/source-groups/'.$group->getId().'/delete',
            '/entities/'.$entity->getId(), '/entities/'.$entity->getId().'/edit', '/entities/'.$entity->getId().'/delete',
            '/entities/'.$entity->getId().'/aliases/new', '/aliases/'.$alias->getId().'/edit', '/aliases/'.$alias->getId().'/delete'];
        foreach ($paths as $path) { $this->client->request('GET', $path); self::assertResponseStatusCodeSame(404); }
        foreach (['/sources/'.$source->getId().'/toggle', '/aliases/'.$alias->getId().'/toggle', '/entities/'.$entity->getId().'/delete'] as $path) { $this->client->request('POST', $path); self::assertResponseStatusCodeSame(404); }
    }

    public function testEntityDeletionCascadesAliasesAndBindings(): void
    {
        $owner = $this->createUser(); $source = $this->source($owner); $entity = $this->watchEntity($owner); $alias = $this->alias($entity);
        $alias->getSubscription()->addSource($source); $this->em()->flush();
        $this->client->loginUser($owner);
        $this->client->request('GET', '/entities/'.$entity->getId().'/delete');
        $this->client->submitForm('Удалить'); self::assertResponseRedirects('/entities', 303);
        self::assertSame(0, $this->em()->getRepository(WatchAlias::class)->count([]));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM search_subscriptions'));
        self::assertNotNull($this->em()->find(UserSource::class, $source->getId()));
    }

    public function testDomainMethodsRejectCrossWorkspaceTargets(): void
    {
        $owner = $this->createUser(); $other = $this->createUser('other@example.test');
        $alias = $this->alias($this->watchEntity($owner)); $foreignSource = $this->source($other);
        $this->expectException(\DomainException::class);
        $alias->getSubscription()->addSource($foreignSource);
    }
}
