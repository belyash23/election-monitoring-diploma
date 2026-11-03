<?php

declare(strict_types=1);

namespace App\Workspace\Repository;

use App\Search\Entity\WatchAlias;
use App\Workspace\Entity\Workspace;
use App\Workspace\Security\OwnedByWorkspace;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class WorkspaceResources
{
    public function __construct(private EntityManagerInterface $em) {}

    /** @template T of OwnedByWorkspace @param class-string<T> $class @return T */
    public function get(string $class, int $id, Workspace $workspace): OwnedByWorkspace
    {
        $query = $this->query($class, $workspace)->andWhere('r.id = :id')->setParameter('id', $id);
        return $query->getQuery()->getOneOrNullResult() ?? throw new NotFoundHttpException();
    }

    /** @param class-string<OwnedByWorkspace> $class */
    public function query(string $class, Workspace $workspace): QueryBuilder
    {
        $query = $this->em->createQueryBuilder()->select('r')->from($class, 'r');
        if ($class === WatchAlias::class) {
            return $query->join('r.entity', 'owner_entity')->addSelect('owner_entity')->where('owner_entity.workspace = :workspace')->setParameter('workspace', $workspace);
        }
        return $query->where('r.workspace = :workspace')->setParameter('workspace', $workspace);
    }
}
