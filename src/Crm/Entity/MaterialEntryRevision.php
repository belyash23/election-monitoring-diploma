<?php

declare(strict_types=1);
namespace App\Crm\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'material_entry_revisions')]
class MaterialEntryRevision
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private MaterialEntry $entry;
    #[ORM\Column] private int $revision;
    #[ORM\Column(type: 'text', nullable: true)] private ?string $body = null;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $createdAt;
}
