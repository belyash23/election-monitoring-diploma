<?php

declare(strict_types=1);
namespace App\Crm\Value;
final class ReviewStatus
{
    public const LABELS = ['new'=>'Новый', 'postponed'=>'Отложен', 'review_required'=>'На проверке', 'reviewed'=>'Проверен'];
    public const RESULTS = ['possible_agitation'=>'Возможная агитация', 'agitation'=>'Агитация', 'possible_violation'=>'Возможное нарушение', 'violation'=>'Нарушение', 'irrelevant'=>'Нерелевантен'];
    public static function results(array $values): array
    {
        foreach ($values as $value) { if (!is_string($value) || !isset(self::RESULTS[$value])) { throw new \DomainException('Неизвестный результат проверки.'); } }
        return array_values(array_unique($values));
    }
}
