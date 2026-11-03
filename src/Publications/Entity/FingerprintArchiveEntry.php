<?php

declare(strict_types=1);
namespace App\Publications\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'fingerprint_archive_entries')]
#[ORM\UniqueConstraint(name: 'fingerprint_archive_unique', columns: ['workspace_id', 'identity_key', 'fingerprint_id'])]
class FingerprintArchiveEntry
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private \App\Workspace\Entity\Workspace $workspace;
    #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false)] private Fingerprint $fingerprint;
    #[ORM\Column(length: 64)] private string $identityKey;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $firstSeenAt;
    #[ORM\Column(type: 'datetime_immutable')] private \DateTimeImmutable $lastSeenAt;
}
