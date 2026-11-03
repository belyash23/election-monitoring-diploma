<?php

declare(strict_types=1);

namespace App\Publications\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'user_posts')]
#[ORM\UniqueConstraint(name: 'user_post_unique', columns: ['workspace_id', 'post_id'])]
#[ORM\Index(columns: ['expires_at'], name: 'user_post_expiry_idx')]
class UserPost
{
    #[ORM\Column(type: 'jsonb', options: ['default' => '[]'])] private array $reviewResults = [];
    #[ORM\Column(type: 'text', options: ['default' => ''])] private string $notes = '';
    #[ORM\Column(options: ['default' => 0])] private int $notesRevision = 0;
    #[ORM\Column(length: 30, options: ['default' => 'new'])] private string $reviewStatus = 'new';
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private \App\Workspace\Entity\Workspace $workspace;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private Post $post;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $firstSeenAt;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $expiresAt;
    #[ORM\Column(length: 64)] private string $retentionTimezone;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')] private ?PublicationCluster $cluster = null;
    #[ORM\Column] private bool $groupingLocked = false;
}
