<?php

declare(strict_types=1);
namespace App\Sources\Value;
use App\Shared\Text\TextKey;

final class SourceTags
{
    public static function parse(string $text): array
    {
        if (!mb_check_encoding($text,'UTF-8') || str_contains($text,"\0")) { throw new \InvalidArgumentException('Некорректные теги.'); }
        return self::normalize(preg_split('/[,|\r\n]+/u',$text) ?: []);
    }
    public static function normalize(array $tags): array
    {
        $result = [];
        foreach ($tags as $tag) {
            if (!is_string($tag)) { throw new \InvalidArgumentException('Тег должен быть строкой.'); }
            $tag = TextKey::clean($tag);
            if ($tag === '') { continue; }
            if (mb_strlen($tag)>120 || str_contains($tag,"\0")) { throw new \InvalidArgumentException('Тег должен содержать не более 120 символов.'); }
            $result[TextKey::of($tag)] ??= $tag;
        }
        if (count($result)>20) { throw new \InvalidArgumentException('У источника может быть не более 20 тегов.'); }
        return array_values($result);
    }
}
