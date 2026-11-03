<?php

declare(strict_types=1);

namespace App\Integration\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'integration_settings')]
class IntegrationSettings
{
    #[ORM\Id, ORM\Column]
    private int $id = 1;
    #[ORM\Column]
    private bool $enabled = false;
    #[ORM\Column]
    private int $intervalSeconds = 86400;
    #[ORM\Column]
    private bool $executeEnabled = false;
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $executeSignature = null;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $executeVerifiedAt = null;
    #[ORM\Column(length: 30, nullable: true)]
    private ?string $quotaAccounting = null;
    #[ORM\Column(nullable: true)]
    private ?int $observedQuotaUnits = null;
    #[ORM\Column(nullable: true)]
    private ?int $probeBytes = null;
    #[ORM\Column]
    private int $retentionDays = 7;
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $blockedReason = null;
    #[ORM\Column] private int $similarityDistance = 3;
    #[ORM\Column] private int $similarityMinChars = 100;
    #[ORM\Column] private int $similarityMinTokens = 12;
    #[ORM\Column] private int $similarityLengthRatio = 80;

    public function getId(): int { return $this->id; }
    public function isEnabled(): bool { return $this->enabled; }
    public function getIntervalSeconds(): int { return $this->intervalSeconds; }
    public function isExecuteEnabled(): bool { return $this->executeEnabled; }
    public function getExecuteSignature(): ?string { return $this->executeSignature; }
    public function getExecuteVerifiedAt(): ?\DateTimeImmutable { return $this->executeVerifiedAt; }
    public function getQuotaAccounting(): ?string { return $this->quotaAccounting; }
    public function getObservedQuotaUnits(): ?int { return $this->observedQuotaUnits; }
    public function getProbeBytes(): ?int { return $this->probeBytes; }
    public function getRetentionDays(): int { return $this->retentionDays; }
    public function getBlockedReason(): ?string { return $this->blockedReason; }
}
