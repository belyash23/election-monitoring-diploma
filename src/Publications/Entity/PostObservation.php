<?php

declare(strict_types=1);
namespace App\Publications\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'post_observations')]
#[ORM\Index(name: 'post_observation_history_idx', columns: ['post_id', 'id'])]
class PostObservation
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private Post $post;
    #[ORM\Column(length: 30)] private string $kind;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $observedAt;
}
