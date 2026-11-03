<?php

declare(strict_types=1);
namespace App\Integration\Transport;

use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

final readonly class ListedFailedStamp implements NonSendableStampInterface {}
