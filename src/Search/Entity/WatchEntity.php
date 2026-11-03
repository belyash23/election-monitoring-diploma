<?php

declare(strict_types=1);

namespace App\Search\Entity;

use App\Shared\Text\TextKey;
use App\Workspace\Entity\Workspace;
use App\Workspace\Security\OwnedByWorkspace;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity]
#[ORM\Table(name: 'watch_entities')]
#[ORM\Index(columns: ['workspace_id', 'id'], name: 'watch_entity_workspace_idx')]
class WatchEntity implements OwnedByWorkspace
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Workspace $workspace;
    #[ORM\Column(length: 200)]
    #[Assert\NotBlank, Assert\Length(max: 200)]
    private string $name = '';
    #[ORM\Column(type: 'text')]
    #[Assert\Length(max: 5000)]
    private string $description = '';
    #[ORM\Column]
    private bool $active = true;

    public function __construct(Workspace $workspace) { $this->workspace = $workspace; }
    public function getId(): ?int { return $this->id; }
    public function getWorkspace(): Workspace { return $this->workspace; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): self { $this->name = TextKey::clean($name); return $this; }
    public function getDescription(): string { return $this->description; }
    public function setDescription(?string $description): self { $this->description = trim($description ?? ''); return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $active): self { $this->active = $active; return $this; }
}
