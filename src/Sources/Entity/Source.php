<?php

declare(strict_types=1);

namespace App\Sources\Entity;

use App\Sources\Value\VkCommunityAddress;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'sources')]
class Source
{
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $nextCheckAt = null;
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\Column(length: 120, unique: true)]
    private string $identityKey;
    #[ORM\Column(length: 255)]
    private string $url;
    #[ORM\Column(nullable: true, unique: true)]
    private ?int $vkId;
    #[ORM\Column(length: 100)]
    private string $screenName;
    #[ORM\Column]
    private bool $verified = false;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $verifiedAt = null;
    #[ORM\Column(length: 200, nullable: true)]
    private ?string $officialName = null;
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Source $canonicalSource = null;

    public function __construct(VkCommunityAddress $address)
    {
        $this->identityKey = $address->key;
        $this->url = $address->url;
        $this->vkId = $address->vkId;
        $this->screenName = $address->screenName;
    }
    public function getId(): ?int { return $this->id; }
    public function getIdentityKey(): string { return $this->identityKey; }
    public function getUrl(): string { return $this->url; }
    public function getVkId(): ?int { return $this->canonicalSource?->getVkId() ?? $this->vkId; }
    public function getScreenName(): string { return $this->screenName; }
    public function isVerified(): bool { return $this->canonicalSource?->isVerified() ?? $this->verified; }
    public function getOfficialName(): ?string { return $this->canonicalSource?->getOfficialName() ?? $this->officialName; }
    public function getVerifiedAt(): ?\DateTimeImmutable { return $this->canonicalSource?->getVerifiedAt() ?? $this->verifiedAt; }
}
