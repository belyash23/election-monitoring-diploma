<?php

declare(strict_types=1);
namespace App\Notifications\Channel;

interface NotificationChannelInterface
{
    public function send(#[\SensitiveParameter] string $recipient, #[\SensitiveParameter] string $text): string;
}
