<?php

declare(strict_types=1);

namespace App\Publications\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'post_search_matches')]
class PostSearchMatch
{
    #[ORM\Id, ORM\ManyToOne] #[ORM\JoinColumn(onDelete: 'CASCADE')] private UserPost $userPost;
    #[ORM\Id, ORM\ManyToOne] #[ORM\JoinColumn(onDelete: 'CASCADE')] private \App\Search\Entity\WatchAlias $alias;
}
