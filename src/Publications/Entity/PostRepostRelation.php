<?php

declare(strict_types=1);

namespace App\Publications\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'post_repost_relations')]
class PostRepostRelation
{
    #[ORM\Id, ORM\ManyToOne] #[ORM\JoinColumn(onDelete: 'CASCADE')] private Post $post;
    #[ORM\Id, ORM\Column(type: 'bigint')] private int $ownerId;
    #[ORM\Id, ORM\Column(type: 'bigint')] private int $externalId;
}
