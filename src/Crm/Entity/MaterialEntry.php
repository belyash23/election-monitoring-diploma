<?php

declare(strict_types=1);
namespace App\Crm\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'material_entries')]
class MaterialEntry
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private \App\Workspace\Entity\Workspace $workspace;
    #[ORM\Column(length: 10)] private string $kind;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')] private ?\App\Publications\Entity\UserPost $userPost = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')] private ?\App\Publications\Entity\PublicationCluster $cluster = null;
    #[ORM\Column(type: 'text', nullable: true)] private ?string $body = null;
    #[ORM\Column(options: ['default' => 1])] private int $revision = 1;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $createdAt;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $updatedAt;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $deletedAt = null;
}
