<?php

declare(strict_types=1);

namespace App\Integration\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'api_request_logs')]
#[ORM\Index(columns: ['attempted_at', 'method'], name: 'api_request_period_idx')]
class ApiRequestLog
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\Column(length: 40)]
    private string $method;
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $attemptedAt;
    #[ORM\Column]
    private int $durationMs;
    #[ORM\Column(nullable: true)]
    private ?int $httpStatus;
    #[ORM\Column(length: 30)]
    private string $result;
    #[ORM\Column(nullable: true)]
    private ?int $apiCode;
    #[ORM\Column]
    private int $nestedCalls;
    #[ORM\Column]
    private int $nestedFailures = 0;
    #[ORM\Column(type: 'jsonb')]
    private array $errorCodes = [];
}
