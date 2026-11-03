<?php

declare(strict_types=1);
namespace App\Notifications\Handler;
use App\Notifications\Message\PollTelegram;
use App\Notifications\Service\TelegramPoller;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class PollTelegramHandler
{
    public function __construct(private TelegramPoller $poller) {}
    public function __invoke(PollTelegram $message): void { $this->poller->poll(); }
}
