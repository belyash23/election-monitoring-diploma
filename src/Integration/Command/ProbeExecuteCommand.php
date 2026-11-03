<?php

declare(strict_types=1);
namespace App\Integration\Command;

use App\Audit\Entity\AuditLog;
use App\Integration\Provider\VkSourceProvider;
use App\Integration\Service\VkConfiguration;
use App\Integration\Value\SearchQuery;
use App\Integration\Value\VkFailure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:vk:probe-execute', description: 'Реальная проба 25 вложенных wall.get. Сама по себе не включает execute.')]
final class ProbeExecuteCommand extends Command
{
    public function __construct(private VkSourceProvider $provider, private VkConfiguration $config, private Connection $db, private EntityManagerInterface $em) { parent::__construct(); }
    protected function configure(): void { $this->addArgument('community', InputArgument::REQUIRED, 'Числовой ID публичного сообщества')->addOption('expression', null, InputOption::VALUE_REQUIRED, 'Поисковое выражение для пробы'); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $community = filter_var($input->getArgument('community'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        $expression = $input->getOption('expression');
        if (!$community || !is_string($expression) || trim($expression) === '' || mb_strlen($expression) > 255 || str_contains($expression, "\0")) { $io->error('Укажите корректный ID и --expression (1–255 символов).'); return Command::INVALID; }
        $this->db->executeStatement('UPDATE integration_settings SET execute_enabled = FALSE, execute_signature = NULL, execute_verified_at = NULL, observed_quota_units = NULL, quota_accounting = NULL WHERE id = 1');
        try {
            $public = $this->provider->community((string) $community);
            $queries = array_map(fn (int $id) => new SearchQuery($id, $public->id, $expression), range(1, 25));
            for ($attempt = 0; ; ++$attempt) {
                try { $results = $this->provider->execute($queries); break; }
                catch (VkFailure $failure) {
                    if ($failure->kind !== 'rate_wait' || $attempt >= 2) { throw $failure; }
                    sleep(min(5, max(2, $failure->retryAfter + 1)));
                }
            }
        }
        catch (VkFailure $failure) { $io->error($failure->getMessage()); return Command::FAILURE; }
        foreach ($results as $result) { if ($result->failure !== null) { $io->error('Проба не пройдена: '.$result->failure->kind); return Command::FAILURE; } }
        $this->db->executeStatement("UPDATE integration_settings SET execute_signature = :signature, execute_verified_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC', probe_bytes = :bytes WHERE id = 1", ['signature' => $this->config->signature(), 'bytes' => $this->provider->executeBytes()]);
        $this->em->persist(new AuditLog(null, 'integration.execute_probe', null, ['nested_calls' => 25, 'successful' => true])); $this->em->flush();
        $io->success('Получены и разобраны все 25 результатов в пределах 32 МиБ. Тексты пробы не сохранены. Execute пока выключен.');
        $io->note('Сверьте фактическое изменение квоты в VK для execute, отдельно от предварительного groups.getById. В течение 24 часов подтвердите наблюдение командой app:vk:confirm-execute.');
        return Command::SUCCESS;
    }
}
