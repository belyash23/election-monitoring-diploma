<?php

declare(strict_types=1);

namespace App\Sources\Service;

use App\Sources\Entity\UserSource;
use App\Sources\Form\SourceInput;
use App\Sources\Value\VkCommunityAddress;
use App\Sources\Value\SourceTags;
use App\Workspace\Entity\Workspace;
use App\Workspace\Security\Ownership;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class SourceRegistry
{
    public function __construct(private EntityManagerInterface $em, private ValidatorInterface $validator, private SourceTagCatalog $tags) {}

    public function add(Workspace $workspace, SourceInput $input): bool
    {
        $this->validate($workspace, $input);
        $address = VkCommunityAddress::parse($input->url);
        $db = $this->em->getConnection();
        return $db->transactional(function () use ($workspace, $input, $address, $db): bool {
            // Atomic upserts also keep CSV imports from accumulating thousands of
            // managed entities and repeatedly scanning the ORM UnitOfWork.
            $sourceId = $db->fetchOne('INSERT INTO sources (identity_key, url, vk_id, screen_name, verified) VALUES (:key, :url, :vk, :screen, FALSE) ON CONFLICT (identity_key) DO NOTHING RETURNING id',
                ['key' => $address->key, 'url' => $address->url, 'vk' => $address->vkId, 'screen' => $address->screenName]);
            if ($sourceId === false) { $sourceId = $db->fetchOne('SELECT COALESCE(canonical_source_id, id) FROM sources WHERE identity_key = :key', ['key' => $address->key]); }
            $id = $db->fetchOne(<<<'SQL'
                INSERT INTO user_sources (workspace_id, source_id, type, name, tags, monitoring_enabled, technical_status)
                VALUES (:workspace, :source, :type, :name, :tags, :enabled, 'paused')
                ON CONFLICT (workspace_id, source_id) DO NOTHING RETURNING id
                SQL, ['workspace' => $workspace->getId(), 'source' => $sourceId, 'type' => trim($input->type),
                    'name' => trim($input->name), 'tags' => json_encode(SourceTags::parse($input->tags), JSON_THROW_ON_ERROR), 'enabled' => $input->monitoringEnabled ? 'true' : 'false']);
            if ($id === false) { return false; }
            foreach (SourceTags::parse($input->tags) as $tag) { $this->tags->add($workspace->getId(), $tag); }
            foreach ($input->groups as $group) {
                $db->executeStatement('INSERT INTO source_group_members (user_source_id, source_group_id) VALUES (:source, :group) ON CONFLICT DO NOTHING', ['source' => $id, 'group' => $group->getId()]);
            }
            return true;
        });
    }

    public function update(UserSource $source, SourceInput $input): void
    {
        $this->validate($source->getWorkspace(), $input);
        $this->apply($source, $input);
        foreach ($source->getTags() as $tag) { $this->tags->add($source->getWorkspace()->getId(), $tag); }
        $this->em->flush();
    }

    private function validate(Workspace $workspace, SourceInput $input): void
    {
        $violations = $this->validator->validate($input);
        if (count($violations) > 0) { throw new ValidationFailedException($input, $violations); }
        foreach ($input->groups as $group) { Ownership::assert($workspace, $group); }
    }

    private function apply(UserSource $source, SourceInput $input): void
    {
        $source->setName($input->name)->setType($input->type)->setTags(SourceTags::parse($input->tags))->setMonitoringEnabled($input->monitoringEnabled);
        foreach ($source->getGroups()->toArray() as $group) { $source->removeGroup($group); }
        foreach ($input->groups as $group) { $source->addGroup($group); }
    }
}
