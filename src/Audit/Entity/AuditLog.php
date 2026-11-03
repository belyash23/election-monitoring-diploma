<?php

declare(strict_types=1);

namespace App\Audit\Entity;

use App\Identity\Entity\User;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'audit_logs')]
#[ORM\Index(columns: ['created_at'], name: 'audit_created_at_idx')]
class AuditLog
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $actor;

    #[ORM\Column(length: 180)]
    private string $actorLabel;

    #[ORM\Column(length: 80)]
    private string $action;

    #[ORM\Column(nullable: true)]
    private ?int $subjectId;

    #[ORM\Column(type: 'jsonb')]
    private array $details;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(?User $actor, string $action, ?int $subjectId, array $details = [])
    {
        $this->actor = $actor;
        $this->actorLabel = $actor?->getEmail() ?? 'console';
        $this->action = $action;
        $this->subjectId = $subjectId;
        $this->details = $details;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }
    public function getActorLabel(): string { return $this->actorLabel; }
    public function getAction(): string { return $this->action; }
    public function getSubjectId(): ?int { return $this->subjectId; }
    public function getDetails(): array { return $this->details; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
