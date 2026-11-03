<?php

declare(strict_types=1);

namespace App\Search\Entity;

use App\Sources\Entity\SourceGroup;
use App\Sources\Entity\UserSource;
use App\Workspace\Entity\Workspace;
use App\Workspace\Security\OwnedByWorkspace;
use App\Workspace\Security\Ownership;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'search_subscriptions')]
class SearchSubscription implements OwnedByWorkspace
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\OneToOne(inversedBy: 'subscription')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchAlias $alias;
    #[ORM\Column]
    private bool $allSources = false;
    /** @var Collection<int, UserSource> */
    #[ORM\ManyToMany(targetEntity: UserSource::class, fetch: 'EXTRA_LAZY')]
    #[ORM\JoinTable(name: 'search_subscription_sources')]
    #[ORM\JoinColumn(name: 'subscription_id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'user_source_id', onDelete: 'CASCADE')]
    private Collection $sources;
    /** @var Collection<int, SourceGroup> */
    #[ORM\ManyToMany(targetEntity: SourceGroup::class, fetch: 'EXTRA_LAZY')]
    #[ORM\JoinTable(name: 'search_subscription_groups')]
    #[ORM\JoinColumn(name: 'subscription_id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'source_group_id', onDelete: 'CASCADE')]
    private Collection $groups;

    public function __construct(WatchAlias $alias) { $this->alias = $alias; $this->sources = new ArrayCollection(); $this->groups = new ArrayCollection(); }
    public function getId(): ?int { return $this->id; }
    public function getWorkspace(): Workspace { return $this->alias->getWorkspace(); }
    public function getAlias(): WatchAlias { return $this->alias; }
    public function isAllSources(): bool { return $this->allSources; }
    public function setAllSources(bool $all): self { $this->allSources = $all; return $this; }
    public function getSources(): Collection { return $this->sources; }
    public function addSource(UserSource $source): self { Ownership::assert($this->getWorkspace(), $source); if (!$this->sources->contains($source)) { $this->sources->add($source); } return $this; }
    public function removeSource(UserSource $source): self { $this->sources->removeElement($source); return $this; }
    public function getGroups(): Collection { return $this->groups; }
    public function addGroup(SourceGroup $group): self { Ownership::assert($this->getWorkspace(), $group); if (!$this->groups->contains($group)) { $this->groups->add($group); } return $this; }
    public function removeGroup(SourceGroup $group): self { $this->groups->removeElement($group); return $this; }
}
