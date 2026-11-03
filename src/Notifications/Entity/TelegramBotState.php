<?php

declare(strict_types=1);
namespace App\Notifications\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'telegram_bot_state')]
class TelegramBotState
{
    #[ORM\Id, ORM\Column] private int $id = 1;
    #[ORM\Column(length: 64, nullable: true)] private ?string $signature = null;
    #[ORM\Column(type: 'bigint', options: ['default' => 0])] private int $nextOffset = 0;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $lastPollAt = null;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)] private ?\DateTimeImmutable $nextPollAt = null;
    #[ORM\Column(length: 40, nullable: true)] private ?string $lastError = null;
}
