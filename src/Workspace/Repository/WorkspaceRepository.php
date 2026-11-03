<?php

declare(strict_types=1);

namespace App\Workspace\Repository;

use App\Identity\Entity\User;
use App\Workspace\Entity\Workspace;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Workspace> */
class WorkspaceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, Workspace::class); }

    public function findOwned(int $id, User $user): ?Workspace
    {
        // Scope is part of the SQL query, including for administrator accounts.
        return $this->findOneBy(['id' => $id, 'owner' => $user]);
    }
}
