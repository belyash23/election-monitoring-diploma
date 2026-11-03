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

#[AsCommand(name: 'app:vk:confirm-execute', description: 'Подтвердить измеренный расход квоты после успешной пробы execute.')]
final class ConfirmExecuteCommand extends Command
{
    public function __construct(private Connection $db, private IntegrationControl $control, private VkConfiguration $config, private EntityManagerInterface $em) { parent::__construct(); }
    protected function configure(): void
    {
        $this->addOption('accounting', null, InputOption::VALUE_REQUIRED, 'Наблюдаемый режим: outer, nested или combined')->addOption('units', null, InputOption::VALUE_REQUIRED, 'Фактически списанные единицы за пробу 25 запросов');
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $accounting = $input->getOption('accounting');
        $units = filter_var($input->getOption('units'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
        if (!in_array($accounting, ['outer', 'nested', 'combined'], true) || !$units) { $io->error('Укажите наблюдавшийся --accounting и положительное --units.'); return Command::INVALID; }
        $s = $this->control->settings();
        if (!$this->config->hasToken() || $s['execute_verified_at'] === null || strtotime($s['execute_verified_at'].' UTC') < time() - 86400 || !hash_equals($this->config->signature(), $s['execute_signature'] ?? '')) { $io->error('Сначала выполните успешную пробу для текущего токена и версии API.'); return Command::FAILURE; }
        $this->db->executeStatement('UPDATE integration_settings SET execute_enabled = TRUE, quota_accounting = :accounting, observed_quota_units = :units WHERE id = 1', ['accounting' => $accounting, 'units' => $units]);
        $this->em->persist(new AuditLog(null, 'integration.execute_confirm', null, ['accounting' => $accounting, 'units' => $units])); $this->em->flush();
        $io->success('Наблюдение сохранено; пакетный режим разрешён для текущего токена и версии API.');
        return Command::SUCCESS;
    }
}
