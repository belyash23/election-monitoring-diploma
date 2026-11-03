<?php

declare(strict_types=1);

namespace App\Integration\Value;

final class VkFailure extends \RuntimeException
{
    public function __construct(public readonly string $kind, public readonly bool $retryable = false, public readonly int $apiCode = 0, public readonly int $retryAfter = 0)
    {
        // Never retain upstream exceptions, messages, request parameters or bodies.
        parent::__construct('VK: '.$kind, $apiCode);
    }

    public static function api(int $code, #[\SensitiveParameter] ?string $message = null): self
    {
        if ($code === 1051) {
            $paid = preg_match('/paid|payment|subscription|commercial|платн|подписк/iu', $message ?? '') === 1;
            return new self($paid ? 'paid_access_required' : 'method_restricted', apiCode: $code);
        }
        return new self(match ($code) {
            5, 27, 28 => 'authorization', 6, 9, 29 => 'rate_limit', 14, 17 => 'action_required',
            15, 30, 203 => 'access_denied', 18, 100 => 'unavailable', 3 => 'unsupported', 13 => 'runtime_error',
            default => 'api_error',
        }, in_array($code, [1, 6, 9, 10, 13, 29], true), $code);
    }
}
