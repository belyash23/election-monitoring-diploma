<?php

declare(strict_types=1);
namespace App\Publications\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'fingerprints')]
#[ORM\UniqueConstraint(name: 'fingerprint_unique', columns: ['algorithm_version', 'sha256', 'sim_hash'])]
#[ORM\Index(name: 'fingerprint_band0_idx', columns: ['algorithm_version', 'band0'])]
#[ORM\Index(name: 'fingerprint_band1_idx', columns: ['algorithm_version', 'band1'])]
#[ORM\Index(name: 'fingerprint_band2_idx', columns: ['algorithm_version', 'band2'])]
#[ORM\Index(name: 'fingerprint_band3_idx', columns: ['algorithm_version', 'band3'])]
#[ORM\Index(name: 'fingerprint_band4_idx', columns: ['algorithm_version', 'band4'])]
#[ORM\Index(name: 'fingerprint_band5_idx', columns: ['algorithm_version', 'band5'])]
#[ORM\Index(name: 'fingerprint_band6_idx', columns: ['algorithm_version', 'band6'])]
#[ORM\Index(name: 'fingerprint_band7_idx', columns: ['algorithm_version', 'band7'])]
class Fingerprint
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\Column(length: 40)] private string $algorithmVersion;
    #[ORM\Column(length: 64)] private string $sha256;
    #[ORM\Column(length: 16)] private string $simHash;
    #[ORM\Column] private int $charCount;
    #[ORM\Column] private int $tokenCount;
    #[ORM\Column(type: 'smallint')] private int $band0;
    #[ORM\Column(type: 'smallint')] private int $band1;
    #[ORM\Column(type: 'smallint')] private int $band2;
    #[ORM\Column(type: 'smallint')] private int $band3;
    #[ORM\Column(type: 'smallint')] private int $band4;
    #[ORM\Column(type: 'smallint')] private int $band5;
    #[ORM\Column(type: 'smallint')] private int $band6;
    #[ORM\Column(type: 'smallint')] private int $band7;
}
