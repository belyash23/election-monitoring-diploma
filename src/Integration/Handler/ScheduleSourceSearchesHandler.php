<?php

declare(strict_types=1);
namespace App\Integration\Handler;

use App\Integration\Message\ScheduleSourceSearches;
use App\Integration\Service\SearchDispatcher;
use App\Integration\Service\SearchPlanner;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class ScheduleSourceSearchesHandler
{
    public function __construct(private SearchPlanner $planner, private SearchDispatcher $dispatcher) {}
    public function __invoke(ScheduleSourceSearches $message): void { $this->planner->tick(); $this->dispatcher->dispatch(); }
}
