<?php

declare(strict_types=1);
namespace App\Shared\Filter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
final class Selections
{
    public static function values(mixed $input, bool $ids = false): array
    {
        $input = is_array($input) ? $input : [$input];
        if (count($input)>5000) { throw new BadRequestHttpException('Слишком много значений фильтра.'); }
        $values=[];
        foreach ($input as $value) {
            if (!is_scalar($value) || mb_strlen((string)$value)>120 || str_contains((string)$value,"\0")) { throw new BadRequestHttpException('Некорректный фильтр.'); }
            $value=trim((string)$value); if ($value==='') { continue; }
            if ($ids && (!ctype_digit($value) || (int)$value<1 || (int)$value>2147483647)) { throw new BadRequestHttpException('Некорректный идентификатор фильтра.'); }
            $values[$value]=$value;
        }
        return array_values($values);
    }
}
