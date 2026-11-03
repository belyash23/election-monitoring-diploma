<?php

declare(strict_types=1);

namespace App\Publications\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'post_contents')]
class PostContent
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\Column(length: 64, unique: true)] private string $rawHash;
    #[ORM\Column(type: 'text', nullable: true)] private ?string $body = null;
}
