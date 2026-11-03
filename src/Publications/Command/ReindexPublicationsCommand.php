<?php

declare(strict_types=1);
namespace App\Publications\Command;

use App\Publications\Service\FingerprintRegistry;
use App\Publications\Service\PublicationClusterer;
use App\Publications\Service\TextRetention;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:publications:reindex', description: 'Построить недостающие отпечатки доступных текстов, архив и автоматические кластеры.')]
final class ReindexPublicationsCommand extends Command
{
    public function __construct(private Connection $db, private FingerprintRegistry $fingerprints, private PublicationClusterer $clusterer, private TextRetention $retention) { parent::__construct(); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output); $count = 0;
        try {
            $this->retention->clean();
            do {
                $batch = $this->db->transactional(function (): int {
                    $this->db->executeQuery('SELECT pg_advisory_xact_lock(7302, 1)');
                    $rows = $this->db->fetchAllAssociative('SELECT v.id, v.post_id, c.body FROM post_versions v JOIN post_contents c ON c.id = v.content_id WHERE v.fingerprint_id IS NULL AND c.body IS NOT NULL ORDER BY v.id LIMIT 100');
                    foreach ($rows as $row) {
                        $id = $this->fingerprints->register($row['body']);
                        $this->db->executeStatement('UPDATE post_versions SET fingerprint_id = :fingerprint WHERE id = :id', ['fingerprint' => $id, 'id' => $row['id']]);
                        $this->fingerprints->archive((int) $row['post_id'], $id);
                    }
                    return count($rows);
                });
                $count += $batch;
            } while ($batch === 100);
            $after = 0;
            do {
                $ids = $this->db->fetchFirstColumn('SELECT id FROM user_posts WHERE id > :after ORDER BY id LIMIT 100', ['after' => $after]);
                foreach ($ids as $id) { $this->clusterer->assign((int) $id); $after = (int) $id; }
            } while (count($ids) === 100);
        } catch (\Throwable) { $io->error('Не удалось завершить индексацию. Тексты и параметры в ошибку не включены.'); return Command::FAILURE; }
        $io->success('Проиндексировано версий: '.$count.'. Удалённые тексты не восстанавливались.');
        return Command::SUCCESS;
    }
}
