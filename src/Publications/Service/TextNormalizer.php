<?php

declare(strict_types=1);
namespace App\Publications\Service;

final class TextNormalizer
{
    public function normalize(#[\SensitiveParameter] string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) { throw new \InvalidArgumentException('Invalid text encoding.'); }
        $text = \Normalizer::normalize($text, \Normalizer::FORM_KC);
        if ($text === false) { throw new \InvalidArgumentException('Text normalization failed.'); }
        $text = str_replace("\u{200B}", ' ', $text);
        $text = preg_replace('/\p{Cf}/u', '', mb_strtolower($text, 'UTF-8'));
        // Punctuation separates words, including typographic quotes and dashes.
        return trim(preg_replace('/[\p{P}\p{Z}\p{C}\s]+/u', ' ', $text) ?? throw new \LogicException('Normalization failed.'));
    }
}
