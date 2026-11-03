<?php

declare(strict_types=1);

namespace App\Sources\Entity;

use App\Workspace\Entity\Workspace;
use App\Workspace\Security\OwnedByWorkspace;
use App\Workspace\Security\Ownership;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'user_sources')]
#[ORM\UniqueConstraint(name: 'user_source_unique', columns: ['workspace_id', 'source_id'])]
#[ORM\Index(columns: ['workspace_id', 'monitoring_enabled', 'id'], name: 'user_source_list_idx')]
class UserSource implements OwnedByWorkspace
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Workspace $workspace;
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Source $source;
    #[ORM\Column(length: 120)]
    private string $type = '';
    #[ORM\Column(length: 200)]
    private string $name = '';
    #[ORM\Column(type: 'jsonb')]
    private array $tags = [];
    #[ORM\Column]
    private bool $monitoringEnabled = true;
    #[ORM\Column(length: 20)]
    private string $technicalStatus = 'paused';
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastSuccessfulAt = null;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $nextCheckAt = null;
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $technicalError = null;
    /** @var Collection<int, SourceGroup> */
    #[ORM\ManyToMany(targetEntity: SourceGroup::class, inversedBy: 'members', fetch: 'EXTRA_LAZY')]
    #[ORM\JoinTable(name: 'source_group_members')]
    #[ORM\JoinColumn(name: 'user_source_id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'source_group_id', onDelete: 'CASCADE')]
    private Collection $groups;

    public function __construct(Workspace $workspace, Source $source) { $this->workspace = $workspace; $this->source = $source; $this->groups = new ArrayCollection(); }
    public function getId(): ?int { return $this->id; }
    public function getWorkspace(): Workspace { return $this->workspace; }
    public function getSource(): Source { return $this->source; }
    public function getType(): string { return $this->type; }
    public function setType(string $type): self { $this->type = trim($type); return $this; }
    public function getName(): string { return $this->name !== '' ? $this->name : ($this->source->getOfficialName() ?? $this->source->getScreenName()); }
    public function getCustomName(): string { return $this->name; }
    public function setName(string $name): self { $this->name = trim($name); return $this; }
    public function getTags(): array { return $this->tags; }
    public function setTags(array $tags): self { $this->tags = \App\Sources\Value\SourceTags::normalize($tags); return $this; }
    public function isMonitoringEnabled(): bool { return $this->monitoringEnabled; }
    public function setMonitoringEnabled(bool $enabled): self { $this->monitoringEnabled = $enabled; return $this; }
    public function getTechnicalStatus(): string { return !$this->monitoringEnabled?'paused':(in_array($this->technicalStatus,['error','access_denied','unavailable'],true)?'unavailable':'active'); }
    public function getStatusLabel(): string { return match($this->getTechnicalStatus()) { 'paused'=>'Приостановлен','unavailable'=>'Недоступен',default=>'Работает' }; }
    public function getLastSuccessfulAt(): ?\DateTimeImmutable { return $this->lastSuccessfulAt; }
    public function getNextCheckAt(): ?\DateTimeImmutable { return $this->nextCheckAt; }
    public function getTechnicalError(): ?string { return $this->technicalError; }
    public function getGroups(): Collection { return $this->groups; }
    public function addGroup(SourceGroup $group): self { Ownership::assert($this->workspace, $group); if (!$this->groups->contains($group)) { $this->groups->add($group); $group->addMember($this); } return $this; }
    public function removeGroup(SourceGroup $group): self { if ($this->groups->removeElement($group)) { $group->removeMember($this); } return $this; }
    public function __toString(): string { return $this->getName(); }
}
