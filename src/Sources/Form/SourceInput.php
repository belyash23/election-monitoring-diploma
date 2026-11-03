<?php

declare(strict_types=1);

namespace App\Sources\Form;

use App\Sources\Value\SourceTags;
use App\Sources\Entity\UserSource;
use App\Sources\Value\VkCommunityAddress;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class SourceInput
{
    #[Assert\NotBlank, Assert\Length(max: 2048)]
    public string $url = '';
    private bool $demo = false;
    #[Assert\Length(max: 200)]
    public string $name = '';
    #[Assert\Length(max: 120)]
    public string $type = '';
    public string $tags = '';
    public bool $monitoringEnabled = true;
    public array $groups = [];

    #[Assert\Callback]
    public function validateAddress(ExecutionContextInterface $context): void
    {
        foreach (['url', 'name', 'type', 'tags'] as $field) {
            if (str_contains($this->$field, "\0")) { $context->buildViolation('Поле содержит недопустимый нулевой символ.')->atPath($field)->addViolation(); }
        }
        try { SourceTags::parse($this->tags); }
        catch (\InvalidArgumentException $error) { $context->buildViolation($error->getMessage())->atPath('tags')->addViolation(); }
        try { if (!$this->demo) { VkCommunityAddress::parse($this->url); } }
        catch (\InvalidArgumentException $exception) { $context->buildViolation($exception->getMessage())->atPath('url')->addViolation(); }
    }

    public static function fromSource(UserSource $source): self
    {
        $input = new self();
        $input->url = $source->getSource()->getUrl();
        $input->demo = str_starts_with($source->getSource()->getIdentityKey(), 'demo:');
        $input->name = $source->getCustomName();
        $input->type = $source->getType();
        $input->tags = implode(', ', $source->getTags());
        $input->monitoringEnabled = $source->isMonitoringEnabled();
        $input->groups = $source->getGroups()->toArray();
        return $input;
    }
}
