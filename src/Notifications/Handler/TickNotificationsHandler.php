<?php

declare(strict_types=1);
namespace App\Notifications\Handler;
use App\Notifications\Message\TickNotifications;
use App\Notifications\Service\NotificationOutbox;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class TickNotificationsHandler
{
    public function __construct(private NotificationOutbox $outbox) {}
    public function __invoke(TickNotifications $message): void { $this->outbox->schedule(); $this->outbox->dispatch(); }
}
