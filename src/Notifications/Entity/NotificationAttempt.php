<?php

declare(strict_types=1);
namespace App\Notifications\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'notification_attempts')]
#[ORM\UniqueConstraint(name: 'notification_attempt_unique', columns: ['delivery_id', 'number'])]
class NotificationAttempt
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private NotificationDelivery $delivery;
    #[ORM\Column] private int $number;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $startedAt;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $finishedAt = null;
    #[ORM\Column(length: 40)] private string $result;
}
