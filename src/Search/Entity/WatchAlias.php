<?php

declare(strict_types=1);

namespace App\Search\Entity;

use App\Shared\Text\TextKey;
use App\Workspace\Entity\Workspace;
use App\Workspace\Security\OwnedByWorkspace;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity]
#[ORM\Table(name: 'watch_aliases')]
#[ORM\UniqueConstraint(name: 'watch_alias_unique', columns: ['entity_id', 'expression_key'])]
#[UniqueEntity(fields: ['entity', 'expressionKey'], errorPath: 'expression', message: 'У этого субъекта уже есть такое ключевое слово.')]
class WatchAlias implements OwnedByWorkspace
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchEntity $entity;
    #[ORM\Column(length: 255)]
    #[Assert\NotBlank, Assert\Length(max: 255)]
    private string $expression = '';
    #[ORM\Column(length: 255)]
    private string $expressionKey = '';
    #[ORM\Column]
    private bool $active = true;
    #[ORM\Column(options: ['default' => true])]
    private bool $exactMatch = false;
    #[ORM\OneToOne(mappedBy: 'alias', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[Assert\Valid]
    private SearchSubscription $subscription;

    public function __construct(WatchEntity $entity) { $this->entity = $entity; $this->subscription = new SearchSubscription($this); }
    public function getId(): ?int { return $this->id; }
    public function getEntity(): WatchEntity { return $this->entity; }
    public function getWorkspace(): Workspace { return $this->entity->getWorkspace(); }
    public function getExpression(): string { return $this->expression; }
    public function setExpression(string $expression): self { $this->expression = TextKey::clean($expression); $this->expressionKey = TextKey::of($expression); return $this; }
    public function getExpressionKey(): string { return $this->expressionKey; }
    public function isExactMatch(): bool { return $this->exactMatch; }
    public function setExactMatch(bool $exact): self { $this->exactMatch = $exact; return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $active): self { $this->active = $active; return $this; }
    public function getSubscription(): SearchSubscription { return $this->subscription; }
}
