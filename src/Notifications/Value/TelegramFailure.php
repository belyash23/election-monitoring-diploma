<?php

declare(strict_types=1);
namespace App\Notifications\Value;

final class TelegramFailure extends \RuntimeException
{
    public function __construct(public readonly string $kind, public readonly bool $retryable = false, public readonly bool $uncertain = false, public readonly int $retryAfter = 0) { parent::__construct('Telegram: '.$kind); }
}
