<?php

declare(strict_types=1);

namespace App\Integration\Command;

use App\Integration\Service\IntegrationControl;
use App\Integration\Service\SearchPlanner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:vk:scan-once', description: 'Запросить внеплановый обход всех действующих источников VK.')]
final class ScanOnceCommand extends Command
{
    public function __construct(private IntegrationControl $control, private SearchPlanner $planner)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp('Запрашивает один цикл проверки общих источников всех пользователей независимо от расписания. '
            .'Пропускает демонстрационные источники, отключённый мониторинг и источники без действующих ключевых слов. '
            .'Повторно использует активные проверки. Для выполнения нужны запущенные scheduler и worker.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->control->ready()) {
            $io->error('Обход не запрошен: нужен VK_ACCESS_TOKEN, включённая интеграция VK и отсутствие остановки. '
                .'Проверьте состояние командой app:vk:control.');
            return Command::FAILURE;
        }

        $count = $this->planner->requestAll();
        $io->success(sprintf('Проверки запрошены для общих источников: %d. Активные проверки используются повторно.', $count));
        $io->note('Команда не ожидает окончания загрузки. Задания выполняют scheduler и worker; далее действует обычное расписание.');
        return Command::SUCCESS;
    }
}
