<?php

declare(strict_types=1);

namespace App\Shared\Pagination;

use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;

final readonly class Page
{
    public array $items;
    public int $total;
    public int $number;
    public int $pages;

    public static function requestedSize(\Symfony\Component\HttpFoundation\Request $request, int $default = 30): int
    {
        $size = $request->query->getInt('page_size', $default);
        if (!in_array($size, [10,25,30,50,100], true)) { throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('Недопустимый размер страницы.'); }
        return $size;
    }

    public function __construct(QueryBuilder $query, int $number, public int $size = 30)
    {
        $count = clone $query;
        $root = $count->getRootAliases()[0];
        $this->total = (int) $count->select('COUNT(DISTINCT '.$root.'.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
        $this->pages = max(1, (int) ceil($this->total / $size));
        $this->number = max(1, min($number, $this->pages));
        $query->setFirstResult(($this->number - 1) * $size)->setMaxResults($size);
        $this->items = iterator_to_array(new Paginator($query, fetchJoinCollection: false));
    }
}
