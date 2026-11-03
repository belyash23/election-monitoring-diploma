<?php

declare(strict_types=1);
namespace App\Notifications\Channel;

use App\Notifications\Service\TelegramApiClient;
use App\Notifications\Value\TelegramFailure;

final class TelegramNotificationChannel implements NotificationChannelInterface
{
    public function __construct(private TelegramApiClient $api) {}
    public function send(#[\SensitiveParameter] string $recipient, #[\SensitiveParameter] string $text): string
    {
        if (!preg_match('/^[1-9][0-9]{0,18}$/D', $recipient) || mb_strlen($text) > 4096 || $text === '') { throw new \InvalidArgumentException('Invalid private recipient or message.'); }
        $result = $this->api->call('sendMessage', ['chat_id' => $recipient, 'text' => $text, 'link_preview_options' => '{"is_disabled":true}']);
        if (!is_int($result['message_id'] ?? null) || $result['message_id'] < 1 || (string) ($result['chat']['id'] ?? '') !== $recipient) { throw new TelegramFailure('invalid_response', uncertain: true); }
        return (string) $result['message_id'];
    }
}
