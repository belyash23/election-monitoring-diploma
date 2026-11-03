<?php

declare(strict_types=1);

namespace App\Publications\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'posts')]
#[ORM\UniqueConstraint(name: 'post_identity_unique', columns: ['platform', 'owner_id', 'external_id'])]
class Post
{
    #[ORM\Column(length: 20, options: ['default' => 'available'])] private string $availability = 'available';
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $lastCheckedAt = null;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $editedAt = null;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $missingSince = null;
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\Column(length: 20)] private string $platform = 'vk';
    #[ORM\Column(type: 'bigint')] private int $ownerId;
    #[ORM\Column(type: 'bigint')] private int $externalId;
    #[ORM\Column(length: 255)] private string $url;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $publishedAt;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $firstSeenAt;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $lastSeenAt;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')] private ?PostVersion $latestVersion = null;
}
