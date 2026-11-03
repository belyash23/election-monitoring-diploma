<?php

declare(strict_types=1);
namespace App\Notifications\Service;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class TelegramConfiguration
{
    public function __construct(
        #[Autowire('%env(TELEGRAM_BOT_TOKEN)%')] #[\SensitiveParameter] private string $token,
        #[Autowire('%env(TELEGRAM_BOT_USERNAME)%')] private string $username,
        #[Autowire('%env(APP_SECRET)%')] private string $secret,
        #[Autowire('%env(bool:TELEGRAM_DEMO)%')] private bool $demoMode = false,
    ) {}
    public function demo(): bool { return $this->demoMode; }
    public function ready(): bool { return preg_match('/^[0-9]+:[a-zA-Z0-9_-]{20,}$/D', $this->token) === 1 && $this->username() !== null; }
    public function username(): ?string { $name = ltrim($this->username, '@'); return preg_match('/^[a-zA-Z][a-zA-Z0-9_]{4,31}$/D', $name) ? $name : null; }
    public function token(): string { return $this->token; }
    public function signature(): string { return hash_hmac('sha256', 'telegram:'.($this->demoMode?'demo:':'').$this->token, $this->secret); }
}
