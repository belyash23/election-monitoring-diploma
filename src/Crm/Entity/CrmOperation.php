<?php

declare(strict_types=1);
namespace App\Crm\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'crm_operations')]
class CrmOperation
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private \App\Workspace\Entity\Workspace $workspace;
    #[ORM\Column(length: 20)] private string $targetKind;
    #[ORM\Column] private int $targetId;
    #[ORM\Column(length: 40)] private string $action;
    #[ORM\Column(type: 'jsonb')] private array $details = [];
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $createdAt;
}
