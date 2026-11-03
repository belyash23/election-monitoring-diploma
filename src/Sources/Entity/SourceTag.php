<?php

declare(strict_types=1);
namespace App\Sources\Entity;
use Doctrine\ORM\Mapping as ORM;
#[ORM\Entity]
#[ORM\Table(name: 'source_tags')]
#[ORM\UniqueConstraint(name: 'source_tag_unique', columns: ['workspace_id','name_key'])]
class SourceTag
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private \App\Workspace\Entity\Workspace $workspace;
    #[ORM\Column(length: 120)] private string $name;
    #[ORM\Column(length: 120)] private string $nameKey;
}
