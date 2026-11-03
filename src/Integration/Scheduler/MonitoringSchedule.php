<?php

declare(strict_types=1);
namespace App\Integration\Scheduler;

use App\Integration\Message\CleanPublicationTexts;
use App\Notifications\Message\PollTelegram;
use App\Notifications\Message\TickNotifications;
use App\Integration\Message\ScheduleSourceSearches;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

#[AsSchedule('monitoring')]
final class MonitoringSchedule implements ScheduleProviderInterface
{
    private ?Schedule $schedule = null;
    public function __construct(#[Autowire(service: 'cache.app')] private CacheInterface $cache, private LockFactory $locks) {}
    public function getSchedule(): Schedule
    {
        return $this->schedule ??= (new Schedule())
            ->add(RecurringMessage::every('2 seconds', new ScheduleSourceSearches()), RecurringMessage::every('1 hour', new CleanPublicationTexts()), RecurringMessage::every('10 seconds', new PollTelegram()), RecurringMessage::every('1 minute', new TickNotifications()))
            ->stateful($this->cache)->processOnlyLastMissedRun(true)->lock($this->locks->createLock('monitoring-schedule', 120));
    }
}
