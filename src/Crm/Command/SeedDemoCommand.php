<?php

declare(strict_types=1);
namespace App\Crm\Command;

use App\Crm\Service\MaterialActions;
use App\Crm\Value\ReviewStatus;
use App\Identity\Entity\User;
use App\Publications\Service\FingerprintRegistry;
use App\Publications\Service\PublicationClusterer;
use App\Search\Entity\WatchAlias;
use App\Search\Entity\WatchEntity;
use App\Sources\Entity\Source;
use App\Sources\Entity\SourceGroup;
use App\Sources\Entity\UserSource;
use App\Sources\Value\VkCommunityAddress;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:seed-demo', description: 'Добавить синтетические демонстрационные материалы в пространство существующего пользователя. Без VK-запросов.')]
final class SeedDemoCommand extends Command
{
    public function __construct(private Connection $db, private EntityManagerInterface $em, private FingerprintRegistry $fingerprints, private PublicationClusterer $clusterer, private MaterialActions $actions) { parent::__construct(); }
    protected function configure(): void { $this->addArgument('email', InputArgument::REQUIRED, 'Существующий пользователь')->addOption('posts', null, InputOption::VALUE_REQUIRED, 'Число демонстрационных публикаций (12–1000)', '60'); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => mb_strtolower(trim($input->getArgument('email')))]);
        $count = filter_var($input->getOption('posts'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 12, 'max_range' => 1000]]);
        if (!$user || !$count) { $io->error('Нужен существующий пользователь и --posts от 12 до 1000.'); return Command::INVALID; }
        $workspace = $user->getWorkspace()->getId();
        try {
            $created = $this->db->transactional(function () use ($user, $workspace, $count): bool {
                $this->db->executeQuery('SELECT pg_advisory_xact_lock(7302, 1)');
                $this->db->executeQuery('SELECT pg_advisory_xact_lock(7303, :workspace)', ['workspace' => $workspace]);
                if ($this->db->fetchOne('SELECT 1 FROM sources WHERE identity_key = :key', ['key' => 'demo:'.$workspace.':0'])) { return false; }
                $sources = []; $owners = [];
                $group = (new SourceGroup($user->getWorkspace()))->setName('Учебные источники'); $this->em->persist($group);
                for ($i = 0; $i < 3; ++$i) {
                    $source = new Source(VkCommunityAddress::parse('https://vk.com/demo_seed_'.$workspace.'_'.$i));
                    $entry = (new UserSource($user->getWorkspace(), $source))->setName('Учебное сообщество №'.($i + 1))->setType(['Учебная газета', 'Учебный центр', 'Учебный блог'][$i])->setTags(['Демонстрационные данные', 'Учебный округ '.chr(65 + $i), ['Благоустройство', 'Образование', 'Транспорт'][$i]])->setMonitoringEnabled(false);
                    $entry->addGroup($group);
                    $this->em->persist($source); $this->em->persist($entry); $this->em->flush();
                    $this->db->executeStatement('UPDATE sources SET identity_key = :key, url = :url WHERE id = :id', ['key' => 'demo:'.$workspace.':'.$i, 'url' => '/publications', 'id' => $source->getId()]);
                    $sources[] = $entry; $owners[] = -$source->getId();
                }
                $entity = (new WatchEntity($user->getWorkspace()))->setName('Кандидат А (вымышленный)');
                $alias = (new WatchAlias($entity))->setExpression('Кандидат А');
                foreach ($sources as $source) { $alias->getSubscription()->addSource($source); }
                $this->em->persist($entity); $this->em->persist($alias); $this->em->flush();
                $entityB = (new WatchEntity($user->getWorkspace()))->setName('Учебное объединение А');
                $aliasB = (new WatchAlias($entityB))->setExpression('Учебная программа');
                $aliasB->getSubscription()->addGroup($group);
                $this->em->persist($entityB); $this->em->persist($aliasB); $this->em->flush();
                $samples = [
                    "Кандидат А представил учебную программу обновления дворов. Встреча с жителями учебного округа А состоится в субботу в 15:00. Участникам предложено обсудить освещение и доступность общественных пространств.",
                    "Учебная программа: в сообществе опубликовано приглашение на открытое обсуждение транспорта. Кандидат А ответит на вопросы о новых маршрутах. Организатор указан как Учебное объединение А.",
                    "Кандидат А посетил учебный центр №2. В публикации приведены его предложения о ремонте помещений и организации дополнительных занятий. Сведения о заказчике материала требуют ручной проверки.",
                    "Учебная программа включает создание доступных пешеходных переходов. Кандидат А приглашает направить предложения через форму обратной связи учебного сообщества.",
                    "В учебном округе Б прошло обсуждение состояния остановок. Кандидат А рассказал о предложениях по изменению расписания. Редакция учебной газеты опубликовала фотографии встречи и краткое интервью.",
                    "Кандидат А объявил о встрече по вопросам благоустройства учебного округа В. Участникам предложено выбрать приоритетные проекты. В конце публикации размещён призыв поддержать учебную программу.",
                ];
                $statuses = array_keys(ReviewStatus::LABELS); $postIds = [];
                for ($i = 1; $i <= $count; ++$i) {
                    $expired = $i % 11 === 0;
                    $text = $samples[intdiv($i - 1, 4) % count($samples)];
                    if ($i % 4 >= 2) { $text = "Кандидат А. Учебная программа: ".["ремонт дворов", "новые маршруты", "доступная среда", "обновление центра"][$i % 4].". Учебный выпуск №".$i."."; }
                    if ($expired) { $text = "Учебная программа: публикация с истёкшим сроком №".$i; }
                    $first = new \DateTimeImmutable($expired ? '-10 days' : '-'.($i % 6).' hours', new \DateTimeZone('UTC'));
                    $expires = $first->setTimezone(new \DateTimeZone($user->getTimezone()))->modify('+7 days')->setTimezone(new \DateTimeZone('UTC'));
                    $post = (int) $this->db->fetchOne("INSERT INTO posts (platform, owner_id, external_id, url, published_at, first_seen_at, last_seen_at, availability) VALUES ('demo', :owner, :external, '/publications', :first, :first, :first, :availability) RETURNING id", ['owner' => $owners[$i % 3], 'external' => $i, 'first' => $first->format('Y-m-d H:i:s'), 'availability' => $i % 13 === 0 ? 'deleted' : ($i % 17 === 0 ? 'deleted' : 'available')]);
                    $fp = $this->fingerprints->register($text);
                    $content = (int) $this->db->fetchOne('INSERT INTO post_contents (raw_hash, body) VALUES (:hash, :body) ON CONFLICT (raw_hash) DO UPDATE SET body = COALESCE(EXCLUDED.body, post_contents.body) RETURNING id', ['hash' => hash('sha256', $text), 'body' => $expired ? null : $text]);
                    $previous = null;
                    if ($i === 2) {
                        $oldText = 'Кандидат А приглашает на встречу в учебном округе А. Время встречи уточняется. Все данные вымышлены.';
                        $oldFp = $this->fingerprints->register($oldText);
                        $oldContent = $this->db->fetchOne('INSERT INTO post_contents (raw_hash, body) VALUES (:hash, :body) ON CONFLICT (raw_hash) DO UPDATE SET body = COALESCE(EXCLUDED.body, post_contents.body) RETURNING id', ['hash' => hash('sha256', $oldText), 'body' => $oldText]);
                        $previous = $this->db->fetchOne('INSERT INTO post_versions (post_id, content_id, observed_at, fingerprint_id) VALUES (:post, :content, :first, :fp) RETURNING id', ['post' => $post, 'content' => $oldContent, 'first' => $first->modify('-1 hour')->format('Y-m-d H:i:s'), 'fp' => $oldFp]);
                        $this->db->executeStatement("UPDATE posts SET edited_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE id = :post", ['post' => $post]);
                        $this->db->executeStatement("INSERT INTO post_observations (post_id, kind, observed_at) VALUES (:post, 'edited', CURRENT_TIMESTAMP AT TIME ZONE 'UTC')", ['post' => $post]);
                    }
                    $version = $this->db->fetchOne("INSERT INTO post_versions (post_id, content_id, previous_version_id, observed_at, fingerprint_id) VALUES (:post, :content, :previous, :first, :fp) RETURNING id", ['post' => $post, 'content' => $content, 'previous' => $previous, 'first' => $first->format('Y-m-d H:i:s'), 'fp' => $fp]);
                    $this->db->executeStatement('UPDATE posts SET latest_version_id = :version WHERE id = :post', ['version' => $version, 'post' => $post]);
                    $up = (int) $this->db->fetchOne("INSERT INTO user_posts (workspace_id, post_id, first_seen_at, expires_at, retention_timezone, grouping_locked, review_status) VALUES (:workspace, :post, :first, :expires, :timezone, FALSE, :status) RETURNING id", ['workspace' => $workspace, 'post' => $post, 'first' => $first->format('Y-m-d H:i:s'), 'expires' => $expires->format('Y-m-d H:i:s'), 'timezone' => $user->getTimezone(), 'status' => $statuses[$i % count($statuses)]]);
                    $postIds[] = $up;
                    $this->db->executeStatement('INSERT INTO post_search_matches (user_post_id, alias_id) VALUES (:post, :alias)', ['post' => $up, 'alias' => str_contains($text, 'Кандидат А') ? $alias->getId() : $aliasB->getId()]);
                    $this->fingerprints->archive($post, $fp); $this->clusterer->assign($up);
                    if ($i % 13 === 0 || $i % 17 === 0) { $this->db->executeStatement("INSERT INTO post_observations (post_id, kind, observed_at) VALUES (:post, :kind, CURRENT_TIMESTAMP AT TIME ZONE 'UTC')", ['post' => $post, 'kind' => $i % 13 === 0 ? 'deleted' : 'deleted']); }
                }
                foreach ([$postIds[0], $postIds[5], $postIds[10]] as $postId) { $this->actions->notes($workspace, 'post', $postId, 'Учебный пример: проверить наличие маркировки и сведения о заказчике. Решение о признаках агитации ещё не принято.', 0); }
                $this->db->executeStatement("INSERT INTO saved_filters (workspace_id, name, name_key, filters, created_at) VALUES (:workspace, 'Демо: ожидают проверки', 'демо: ожидают проверки', :filters, CURRENT_TIMESTAMP AT TIME ZONE 'UTC')", ['workspace' => $workspace, 'filters' => '{"status":"new"}']);
                return true;
            });
        } catch (\Throwable) { $this->em->clear(); $io->error('Заполнение отменено целиком. Проверьте миграции и повторите команду.'); return Command::FAILURE; }
        $io->success($created ? 'Добавлено публикаций: '.$count.'. Данные синтетические, демонстрационные источники приостановлены. Запросов к VK нет.' : 'Демонстрационные данные этого пространства уже существуют; повторное заполнение пропущено.');
        return Command::SUCCESS;
    }
}
