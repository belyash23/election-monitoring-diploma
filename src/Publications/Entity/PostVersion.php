<?php

declare(strict_types=1);

namespace App\Publications\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'post_versions')]
class PostVersion
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private Post $post;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false)] private PostContent $content;
    #[ORM\ManyToOne(targetEntity: self::class)] #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')] private ?PostVersion $previousVersion = null;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $observedAt;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: true)] private ?Fingerprint $fingerprint = null;
}
