<?php

declare(strict_types=1);
namespace App\Publications\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'publication_clusters')]
#[ORM\Index(name: 'publication_cluster_workspace_idx', columns: ['workspace_id', 'id'])]
class PublicationCluster
{
    #[ORM\Column(type: 'jsonb', options: ['default' => '[]'])] private array $reviewResults = [];
    #[ORM\Column(type: 'text', options: ['default' => ''])] private string $notes = '';
    #[ORM\Column(options: ['default' => 0])] private int $notesRevision = 0;
    #[ORM\Column(length: 200, options: ['default' => ''])] private string $title = '';
    #[ORM\Column(type: 'text', nullable: true)] private ?string $editedText = null;
    #[ORM\Column(nullable: true)] private ?int $editedTextUserPostId = null;
    #[ORM\Column(length: 30, options: ['default' => 'new'])] private string $reviewStatus = 'new';
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $archivedAt = null;
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private \App\Workspace\Entity\Workspace $workspace;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false)] private Fingerprint $anchorFingerprint;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')] private ?UserPost $representativeUserPost = null;
    #[ORM\Column] private bool $manualProtected = false;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $createdAt;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $updatedAt;
}
