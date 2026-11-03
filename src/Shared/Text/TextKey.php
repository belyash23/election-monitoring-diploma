<?php

declare(strict_types=1);

namespace App\Shared\Text;

final class TextKey
{
    public static function of(string $value): string
    {
        return mb_strtolower(self::clean($value));
    }

    public static function clean(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', \Normalizer::normalize($value, \Normalizer::FORM_C) ?: $value) ?? $value);
    }
}
