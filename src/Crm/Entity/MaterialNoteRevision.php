<?php

declare(strict_types=1);
namespace App\Crm\Entity;
use Doctrine\ORM\Mapping as ORM;
#[ORM\Entity]
#[ORM\Table(name: 'material_note_revisions')]
#[ORM\Index(name: 'material_note_history_idx', columns: ['workspace_id','target_kind','target_id','id'])]
class MaterialNoteRevision
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private \App\Workspace\Entity\Workspace $workspace;
    #[ORM\Column(length: 10)] private string $targetKind;
    #[ORM\Column] private int $targetId;
    #[ORM\Column] private int $revision;
    #[ORM\Column(type: 'text')] private string $body;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $createdAt;
}
