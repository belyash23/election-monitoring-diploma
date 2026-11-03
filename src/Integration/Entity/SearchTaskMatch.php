<?php

declare(strict_types=1);

namespace App\Integration\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'search_task_matches')]
class SearchTaskMatch
{
    #[ORM\Id, ORM\ManyToOne] #[ORM\JoinColumn(onDelete: 'CASCADE')] private SearchTask $task;
    #[ORM\Id, ORM\ManyToOne] #[ORM\JoinColumn(onDelete: 'CASCADE')] private SearchRun $run;
    #[ORM\Id, ORM\ManyToOne] #[ORM\JoinColumn(onDelete: 'CASCADE')] private \App\Search\Entity\WatchAlias $alias;
    #[ORM\Column(length: 64)] private string $expressionHash;
}
