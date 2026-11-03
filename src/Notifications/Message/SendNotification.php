<?php

declare(strict_types=1);
namespace App\Notifications\Message;
use App\Shared\Message\AsyncMessageInterface;
final readonly class SendNotification implements AsyncMessageInterface
{
    public function __construct(public int $deliveryId) {}
}
