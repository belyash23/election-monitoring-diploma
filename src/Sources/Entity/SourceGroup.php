<?php

declare(strict_types=1);

namespace App\Sources\Entity;

use App\Shared\Text\TextKey;
use App\Workspace\Entity\Workspace;
use App\Workspace\Security\OwnedByWorkspace;
use App\Workspace\Security\Ownership;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity]
#[ORM\Table(name: 'source_groups')]
#[ORM\UniqueConstraint(name: 'source_group_name_unique', columns: ['workspace_id', 'name_key'])]
#[UniqueEntity(fields: ['workspace', 'nameKey'], errorPath: 'name', message: 'Группа с таким названием уже существует.')]
class SourceGroup implements OwnedByWorkspace
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Workspace $workspace;
    #[ORM\Column(length: 120)]
    #[Assert\NotBlank, Assert\Length(max: 120)]
    private string $name = '';
    #[ORM\Column(length: 120)]
    private string $nameKey = '';
    /** @var Collection<int, UserSource> */
    #[ORM\ManyToMany(targetEntity: UserSource::class, mappedBy: 'groups', fetch: 'EXTRA_LAZY')]
    private Collection $members;

    public function __construct(Workspace $workspace) { $this->workspace = $workspace; $this->members = new ArrayCollection(); }
    public function getId(): ?int { return $this->id; }
    public function getWorkspace(): Workspace { return $this->workspace; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): self { $this->name = TextKey::clean($name); $this->nameKey = TextKey::of($name); return $this; }
    public function getNameKey(): string { return $this->nameKey; }
    public function getMembers(): Collection { return $this->members; }
    public function addMember(UserSource $source): self
    {
        Ownership::assert($this->workspace, $source);
        if (!$this->members->contains($source)) { $this->members->add($source); }
        $source->addGroup($this);
        return $this;
    }
    public function removeMember(UserSource $source): self
    {
        if ($this->members->removeElement($source)) { $source->removeGroup($this); }
        return $this;
    }
    public function __toString(): string { return $this->name; }
}
