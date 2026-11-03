<?php

declare(strict_types=1);

namespace App\Integration\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'search_runs')]
#[ORM\UniqueConstraint(name: 'search_run_active_unique', columns: ['user_source_id'], options: ['where' => "((state)::text = ANY ((ARRAY['pending'::character varying, 'searching'::character varying])::text[]))"])]
class SearchRun
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private \App\Sources\Entity\UserSource $userSource;
    #[ORM\Column(length: 20)] private string $state = 'pending';
    #[ORM\Column] private bool $manual = false;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $createdAt;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $completedAt = null;
    #[ORM\Column(length: 40, nullable: true)] private ?string $errorKind = null;
    #[ORM\ManyToMany(targetEntity: SearchTask::class)]
    #[ORM\JoinTable(name: 'search_run_tasks')]
    #[ORM\JoinColumn(name: 'run_id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'task_id', onDelete: 'CASCADE')]
    private \Doctrine\Common\Collections\Collection $tasks;
}
