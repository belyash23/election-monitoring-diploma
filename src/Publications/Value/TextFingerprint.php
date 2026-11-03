<?php

declare(strict_types=1);
namespace App\Publications\Value;

final readonly class TextFingerprint
{
    public const VERSION = 'nfkc1_sim64w1';
    public function __construct(public string $sha256, public string $simHash, public int $charCount, public int $tokenCount) {}
    public function bands(): array { return array_map('hexdec', str_split($this->simHash, 2)); }
}
