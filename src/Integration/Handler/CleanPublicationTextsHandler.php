<?php

declare(strict_types=1);
namespace App\Integration\Handler;

use App\Integration\Message\CleanPublicationTexts;
use App\Publications\Service\TextRetention;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class CleanPublicationTextsHandler
{
    public function __construct(private TextRetention $retention) {}
    public function __invoke(CleanPublicationTexts $message): void { $this->retention->clean(); }
}
