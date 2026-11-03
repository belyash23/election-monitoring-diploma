<?php

declare(strict_types=1);
namespace App\Notifications\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'telegram_subscriptions')]
class TelegramSubscription
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')] private \App\Workspace\Entity\Workspace $workspace;
    #[ORM\Column(length: 30, nullable: true, unique: true)] private ?string $chatId = null;
    #[ORM\Column(length: 64, nullable: true)] private ?string $botSignature = null;
    #[ORM\Column(options: ['default' => false])] private bool $enabled = false;
    #[ORM\Column(length: 5, options: ['default' => '09:00'])] private string $deliveryTime = '09:00';
    #[ORM\Column(length: 64)] private string $timezone;
    #[ORM\Column(options: ['default' => 0])] private int $bindingVersion = 0;
    #[ORM\Column(length: 64, nullable: true, unique: true)] private ?string $linkHash = null;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $linkExpiresAt = null;
    #[ORM\Column(length: 30, nullable: true)] private ?string $pendingChatId = null;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $confirmedAt = null;
}
