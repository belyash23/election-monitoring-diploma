<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Sources\Entity\Source;
use App\Sources\Entity\UserSource;
use App\Sources\Service\SourceRegistry;

final class SourceRegistryTest extends ApplicationTestCase
{
    use SourceFixtures;

    public function testAddingAndRejectingDuplicateThroughForm(): void
    {
        $user = $this->createUser();
        $type = $this->input()->type;
        $groupId = $this->group($user)->getId();
        $this->client->loginUser($user);
        $this->client->request('GET', '/sources/new');
        $this->client->submitForm('Сохранить', ['source_input[url]' => 'https://vk.com/public00123', 'source_input[name]' => 'Школа № 1', 'source_input[type]' => $type, 'source_input[tags]' => 'Самарская область', 'source_input[groups]' => [$groupId]]);
        self::assertResponseRedirects('/sources', 303);
        $entry = $this->em()->getRepository(UserSource::class)->findOneBy(['workspace' => $user->getWorkspace()]);
        self::assertSame('Школа № 1', $entry->getName());
        self::assertSame(123, $entry->getSource()->getVkId());
        self::assertFalse($entry->getSource()->isVerified());
        self::assertCount(1, $entry->getGroups());
        $this->client->request('GET', '/sources/new');
        $this->client->submitForm('Сохранить', ['source_input[url]' => 'vk.com/club123', 'source_input[type]' => $type, 'source_input[tags]' => 'Самарская область']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->em()->getRepository(UserSource::class)->count([]));
    }

    public function testSharedTechnicalSourceHasIndependentPrivateMetadata(): void
    {
        $first = $this->createUser('first@example.test');
        $second = $this->createUser('second@example.test');
        $a = $this->source($first);
        $b = $this->source($second);
        $input = $this->input(); $input->name = 'Частное название второго'; $input->tags = 'Другой район';
        static::getContainer()->get(SourceRegistry::class)->update($b, $input);
        self::assertSame($a->getSource()->getId(), $b->getSource()->getId());
        self::assertNotSame($a->getName(), $b->getName());
        self::assertNotSame($a->getTags(), $b->getTags());
        $this->client->loginUser($first);
        $this->client->request('GET', '/sources');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Частное название второго', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/sources?q=Частное');
        self::assertSelectorCount(0, 'tr[data-source-id]');
    }

    public function testSourceCanBeEditedPausedAndDeletedWithoutAffectingOtherUser(): void
    {
        $owner = $this->createUser(); $other = $this->createUser('other@example.test');
        $source = $this->source($owner); $otherSource = $this->source($other);
        $id = $source->getId(); $otherId = $otherSource->getId();
        $this->client->loginUser($owner);
        $this->client->request('GET', '/sources/'.$id.'/edit');
        $this->client->submitForm('Сохранить', ['source_input[name]' => 'Новое название', 'source_input[tags]' => 'Новый район']);
        self::assertResponseRedirects('/sources/'.$id, 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Новое название');
        $this->client->submitForm('Приостановить мониторинг');
        self::assertResponseRedirects('/sources/'.$id, 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.badge', 'Приостановлен');
        $this->client->request('GET', '/sources/'.$id.'/delete');
        $this->client->submitForm('Удалить');
        self::assertResponseRedirects('/sources', 303);
        self::assertNull($this->em()->find(UserSource::class, $id));
        self::assertNotNull($this->em()->find(UserSource::class, $otherId));
        self::assertSame(1, $this->em()->getRepository(Source::class)->count([]));
    }

    public function testForeignGroupIsNotAnAvailableFormChoice(): void
    {
        $owner = $this->createUser(); $other = $this->createUser('other@example.test');
        $foreignGroup = $this->group($other, 'PRIVATE GROUP');
        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/sources/new');
        self::assertStringNotContainsString('PRIVATE GROUP', $this->client->getResponse()->getContent());
        $values = $crawler->selectButton('Сохранить')->form()->getPhpValues();
        $values['source_input'] = array_merge($values['source_input'], ['url' => 'vk.com/club123', 'tags' => 'Регион', 'type' => $this->input()->type, 'groups' => [$foreignGroup->getId()]]);
        $this->client->request('POST', '/sources/new', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->em()->getRepository(UserSource::class)->count([]));
    }

    public function testRegistryUsesServerPaginationAndPreservesSearch(): void
    {
        $owner = $this->createUser();
        for ($id = 1; $id <= 37; ++$id) { $this->source($owner, $id); }
        $this->client->loginUser($owner);
        $this->client->request('GET', '/sources');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(30, 'tr[data-source-id]');
        $this->client->request('GET', '/sources?page=2');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(7, 'tr[data-source-id]');
        $this->client->request('GET', '/sources?page_size=10');
        self::assertSelectorCount(10, 'tr[data-source-id]');
        $this->client->request('GET', '/sources?page_size=99999'); self::assertResponseStatusCodeSame(400);
        $this->client->request('GET', '/sources?q=club37');
        self::assertSelectorCount(1, 'tr[data-source-id]');
    }

    public function testMutatingEndpointsRejectRequestsWithoutCsrfToken(): void
    {
        $user = $this->createUser(); $id = $this->source($user)->getId();
        $this->client->loginUser($user);
        foreach (['toggle', 'delete'] as $action) {
            $this->client->request('POST', '/sources/'.$id.'/'.$action);
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('POST', '/sources/new', ['source_input' => ['url' => 'vk.com/club222', 'type' => $this->input()->type, 'tags' => 'Регион']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->em()->getRepository(UserSource::class)->count([]));
    }
}
