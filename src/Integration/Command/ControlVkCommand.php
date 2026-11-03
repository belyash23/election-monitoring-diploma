<?php

declare(strict_types=1);
namespace App\Integration\Command;

use App\Audit\Entity\AuditLog;
use App\Integration\Service\IntegrationControl;
use App\Integration\Service\VkConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:vk:control', description: 'Управление подключением VK и снятие остановки после исправления ошибки доступа.')]
final class ControlVkCommand extends Command
{
    public function __construct(private Connection $db, private IntegrationControl $control, private VkConfiguration $config, private EntityManagerInterface $em) { parent::__construct(); }
    protected function configure(): void
    {
        foreach (['enable' => 'Включить обращения к VK', 'disable' => 'Отключить обращения к VK', 'resume' => 'Снять остановку после исправления доступа', 'disable-execute' => 'Вернуться к прямым вызовам wall.get'] as $name => $description) { $this->addOption($name, null, InputOption::VALUE_NONE, $description); }
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (($input->getOption('enable') && $input->getOption('disable')) || ($input->getOption('enable') && !$this->config->hasToken())) { $io->error('Укажите одно состояние подключения; для включения нужен VK_ACCESS_TOKEN.'); return Command::INVALID; }
        $changes = [];
        $this->db->transactional(function () use ($input, &$changes): void {
            foreach (['enable' => true, 'disable' => false] as $option => $enabled) {
                if ($input->getOption($option)) { $this->db->executeStatement('UPDATE integration_settings SET enabled = :enabled WHERE id = 1', ['enabled' => $enabled], ['enabled' => \Doctrine\DBAL\ParameterType::BOOLEAN]); $changes[$option] = true; }
            }
            if ($input->getOption('resume')) { $this->db->executeStatement('UPDATE integration_settings SET blocked_reason = NULL WHERE id = 1'); $changes['resume'] = true; }
            if ($input->getOption('disable-execute')) { $this->control->disableExecute(); $changes['disable-execute'] = true; }
            if ($changes) { $this->em->persist(new AuditLog(null, 'integration.control', null, $changes)); $this->em->flush(); }
        });
        $settings = $this->control->settings();
        $io->success('Обращения к VK: '.($settings['enabled'] ? 'включены' : 'выключены').'. Остановка: '.($settings['blocked_reason'] ?? 'нет').'. Пакетный режим: '.($this->control->executeAllowed() ? 'включён' : 'выключен').'.');
        return Command::SUCCESS;
    }
}
