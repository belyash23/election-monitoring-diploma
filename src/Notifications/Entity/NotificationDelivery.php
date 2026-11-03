<?php

declare(strict_types=1);
namespace App\Notifications\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'notification_deliveries')]
#[ORM\UniqueConstraint(name: 'notification_delivery_unique', columns: ['workspace_id', 'channel', 'dedupe_key'])]
#[ORM\Index(name: 'notification_delivery_queue_idx', columns: ['state', 'available_at'])]
class NotificationDelivery
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private \App\Workspace\Entity\Workspace $workspace;
    #[ORM\Column(length: 20)] private string $channel;
    #[ORM\Column(length: 20)] private string $kind;
    #[ORM\Column(length: 100)] private string $dedupeKey;
    #[ORM\Column] private int $bindingVersion;
    #[ORM\Column(length: 64)] private string $botSignature;
    #[ORM\Column(length: 20)] private string $state;
    #[ORM\Column(options: ['default' => 0])] private int $attempts = 0;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $periodStart;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $periodEnd;
    #[ORM\Column(length: 64)] private string $timezone;
    #[ORM\Column(length: 10)] private string $reportDate;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $availableAt;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $expiresAt;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $createdAt;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $leaseUntil = null;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $sentAt = null;
    #[ORM\Column(length: 40, nullable: true)] private ?string $lastError = null;
    #[ORM\Column(length: 50, nullable: true)] private ?string $messageId = null;
}
