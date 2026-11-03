<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Entity\User;
use App\Search\Entity\WatchAlias;
use App\Search\Entity\WatchEntity;
use App\Sources\Entity\Source;
use App\Sources\Entity\SourceGroup;
use App\Sources\Entity\UserSource;
use App\Sources\Form\SourceInput;
use App\Sources\Service\SourceRegistry;
use App\Sources\Value\VkCommunityAddress;

trait SourceFixtures
{
    private function input(int $vkId = 123): SourceInput
    {
        $input = new SourceInput();
        $input->url = 'https://vk.com/club'.$vkId;
        $input->type = 'Школа';
        $input->tags = 'Учебная территория, Городской округ';
        $input->name = 'Источник '.$vkId;
        return $input;
    }

    private function source(User $user, int $vkId = 123): UserSource
    {
        $input = $this->input($vkId);
        static::getContainer()->get(SourceRegistry::class)->add($user->getWorkspace(), $input);
        $technical = $this->em()->getRepository(Source::class)->findOneBy(['identityKey' => VkCommunityAddress::parse($input->url)->key]);
        return $this->em()->getRepository(UserSource::class)->findOneBy(['workspace' => $user->getWorkspace(), 'source' => $technical]);
    }

    private function group(User $user, string $name = 'Моя группа'): SourceGroup
    {
        $group = (new SourceGroup($user->getWorkspace()))->setName($name);
        $this->em()->persist($group); $this->em()->flush();
        return $group;
    }

    private function watchEntity(User $user): WatchEntity
    {
        $entity = (new WatchEntity($user->getWorkspace()))->setName('Контролируемая сущность');
        $this->em()->persist($entity); $this->em()->flush();
        return $entity;
    }

    private function alias(WatchEntity $entity, string $expression = 'Поисковая фраза'): WatchAlias
    {
        $alias = (new WatchAlias($entity))->setExpression($expression)->setExactMatch(true);
        $this->em()->persist($alias); $this->em()->flush();
        return $alias;
    }
}
