<?php

declare(strict_types=1);

namespace App\Integration\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class VkConfiguration
{
    public function __construct(
        #[Autowire('%env(VK_ACCESS_TOKEN)%')] #[\SensitiveParameter] private string $token,
        #[Autowire('%env(VK_API_VERSION)%')] public string $version,
        #[Autowire('%env(APP_SECRET)%')] private string $secret,
    ) {}
    public function hasToken(): bool { return trim($this->token) !== ''; }
    public function token(): string { return $this->token; }
    public function signature(): string { return hash_hmac('sha256', "wall.get\0".$this->version."\0".$this->token, $this->secret); }
}
