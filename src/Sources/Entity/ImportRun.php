<?php

declare(strict_types=1);

namespace App\Sources\Entity;

use App\Workspace\Entity\Workspace;
use App\Workspace\Security\OwnedByWorkspace;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'import_runs')]
#[ORM\Index(columns: ['workspace_id', 'id'], name: 'import_workspace_idx')]
class ImportRun implements OwnedByWorkspace
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Workspace $workspace;
    #[ORM\Column]
    private int $added = 0;
    #[ORM\Column]
    private int $duplicates = 0;
    #[ORM\Column]
    private int $errors = 0;
    #[ORM\Column(type: 'jsonb')]
    private array $errorDetails = [];
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(Workspace $workspace) { $this->workspace = $workspace; $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC')); }
    public function getId(): ?int { return $this->id; }
    public function getWorkspace(): Workspace { return $this->workspace; }
    public function getAdded(): int { return $this->added; }
    public function getDuplicates(): int { return $this->duplicates; }
    public function getErrors(): int { return $this->errors; }
    public function getErrorDetails(): array { return $this->errorDetails; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function addSuccess(): void { ++$this->added; }
    public function addDuplicate(): void { ++$this->duplicates; }
    public function addError(int $row, string $message): void { ++$this->errors; if (count($this->errorDetails) < 100) { $this->errorDetails[] = ['row' => $row, 'message' => $message]; } }
}
