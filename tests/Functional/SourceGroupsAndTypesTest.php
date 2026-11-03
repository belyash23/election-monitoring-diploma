<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Search\Service\ActiveSearchResolver;
use App\Sources\Entity\SourceGroup;
use App\Sources\Entity\UserSource;

final class SourceGroupsAndTypesTest extends ApplicationTestCase
{
    use SourceFixtures;

    public function testGroupMembershipCanBeEditedAndDeletionPreservesSources(): void
    {
        $user = $this->createUser(); $source = $this->source($user); $sourceId = $source->getId();
        $this->client->loginUser($user);
        $this->client->request('GET', '/source-groups/new');
        $this->client->submitForm('Сохранить', ['form[name]' => 'Школы города', 'form[members]' => [$sourceId]]);
        self::assertResponseRedirects('/source-groups', 303);
        $group = $this->em()->getRepository(SourceGroup::class)->findOneBy(['name' => 'Школы города']);
        $groupId = $group->getId();
        $this->client->followRedirect(); self::assertResponseIsSuccessful();
        self::assertCount(1, $group->getMembers());
        $this->client->request('GET', '/sources?group='.$groupId);
        self::assertSelectorCount(1, 'tr[data-source-id]');
        $this->client->request('GET', '/source-groups/'.$groupId.'/edit');
        $this->client->submitForm('Сохранить', ['form[members]' => []]);
        self::assertResponseRedirects('/source-groups', 303);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM source_group_members'));
        $this->client->request('GET', '/source-groups/'.$groupId.'/delete');
        $this->client->submitForm('Удалить'); self::assertResponseRedirects('/source-groups', 303);
        self::assertNotNull($this->em()->find(UserSource::class, $sourceId));
    }

    public function testDeletingGroupRemovesSearchTargetsWithoutExpandingSearchToAllSources(): void
    {
        $user = $this->createUser(); $source = $this->source($user); $group = $this->group($user);
        $alias = $this->alias($this->watchEntity($user));
        $source->addGroup($group); $alias->getSubscription()->addGroup($group); $this->em()->flush();
        self::assertCount(1, static::getContainer()->get(ActiveSearchResolver::class)->forSource($source));
        $this->client->loginUser($user);
        $this->client->request('GET', '/source-groups/'.$group->getId().'/delete');
        $this->client->submitForm('Удалить'); self::assertResponseRedirects();
        $fresh = $this->em()->find(UserSource::class, $source->getId());
        self::assertSame([], static::getContainer()->get(ActiveSearchResolver::class)->forSource($fresh));
    }

    public function testForeignSourceCannotBeAddedToGroupByForgingFormValues(): void
    {
        $user = $this->createUser(); $other = $this->createUser('other@example.test');
        $foreign = $this->source($other); $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/source-groups/new');
        $values = $crawler->selectButton('Сохранить')->form()->getPhpValues();
        $values['form']['name'] = 'Чужие'; $values['form']['members'] = [$foreign->getId()];
        $this->client->request('POST', '/source-groups/new', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->em()->getRepository(SourceGroup::class)->count([]));
    }

    public function testFreeTextTypesAndTagsArePrivateAndCatalogIsRemoved(): void
    {
        $user = $this->createUser(); $other = $this->createUser('other@example.test');
        $own = $this->source($user); $foreign = $this->source($other, 456);
        $own->setType('Произвольный тип')->setTags(['Тег А', 'тег а', 'Тег Б']);
        $foreign->setType('Чужой тип')->setTags(['Чужой тег']); $this->em()->flush();
        self::assertSame(['Тег А','Тег Б'], $own->getTags());
        $this->client->loginUser($user); $this->client->request('GET', '/sources?tag=тег%20а');
        self::assertResponseIsSuccessful(); self::assertSelectorCount(1, 'tr[data-source-id]');
        self::assertStringNotContainsString('Чужой тег', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/sources?tag=Чужой%20тег'); self::assertSelectorCount(0, 'tr[data-source-id]');
        $admin = $this->createUser('admin@example.test', ['ROLE_ADMIN']); $this->client->loginUser($admin);
        $this->client->request('GET', '/admin/source-type'); self::assertResponseStatusCodeSame(404);
    }
}
