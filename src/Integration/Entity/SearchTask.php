<?php

declare(strict_types=1);

namespace App\Integration\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'search_tasks')]
// PostgreSQL's normalized predicate keeps Doctrine schema comparison stable.
#[ORM\UniqueConstraint(name: 'search_task_pending_unique', columns: ['source_id', 'kind'], options: ['where' => "((state)::text = ANY ((ARRAY['queued'::character varying, 'dispatched'::character varying, 'running'::character varying])::text[]))"])]
#[ORM\Index(columns: ['state', 'available_at'], name: 'search_task_due_idx')]
class SearchTask
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private \App\Sources\Entity\Source $source;
    #[ORM\Column(length: 20)] private string $kind;
    #[ORM\Column(length: 20)] private string $state = 'queued';
    #[ORM\Column] private int $attempts = 0;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $availableAt;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $createdAt;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $leaseUntil = null;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $completedAt = null;
    #[ORM\Column(length: 40, nullable: true)] private ?string $errorKind = null;
    #[ORM\Column(nullable: true)] private ?int $apiCode = null;
    #[ORM\Column] private int $foundCount = 0;
}
