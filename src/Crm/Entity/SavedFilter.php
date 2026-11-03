<?php

declare(strict_types=1);
namespace App\Crm\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'saved_filters')]
#[ORM\UniqueConstraint(name: 'saved_filter_name_unique', columns: ['workspace_id', 'name_key'])]
class SavedFilter
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private \App\Workspace\Entity\Workspace $workspace;
    #[ORM\Column(length: 120)] private string $name;
    #[ORM\Column(length: 120)] private string $nameKey;
    #[ORM\Column(type: 'jsonb')] private array $filters = [];
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $createdAt;
}
