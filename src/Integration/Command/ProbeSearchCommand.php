<?php

declare(strict_types=1);
namespace App\Integration\Command;

use App\Integration\Provider\VkSourceProvider;
use App\Integration\Value\SearchQuery;
use App\Integration\Value\VkFailure;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:vk:probe-search', description: 'Прямой контрольный поиск VK без сохранения текстов и включения интеграции.')]
final class ProbeSearchCommand extends Command
{
    public function __construct(private VkSourceProvider $provider) { parent::__construct(); }
    protected function configure(): void
    {
        $this->addArgument('community', InputArgument::REQUIRED, 'Положительный числовой ID сообщества')
            ->addOption('expression', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Контрольные выражения (до 10)')
            ->addOption('expect-post', null, InputOption::VALUE_REQUIRED, 'Ожидаемый ID поста в первой выдаче');
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $community = filter_var($input->getArgument('community'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        $expressions = $input->getOption('expression');
        $expected = $input->getOption('expect-post');
        if (!$community || count($expressions) < 1 || count($expressions) > 10 || ($expected !== null && !ctype_digit($expected))) { $io->error('Укажите ID сообщества, 1–10 выражений и корректный --expect-post.'); return Command::INVALID; }
        foreach ($expressions as $expression) { if (trim($expression) === '' || mb_strlen($expression) > 255 || str_contains($expression, "\0")) { $io->error('Выражение должно содержать 1–255 символов.'); return Command::INVALID; } }
        try { $this->provider->community((string) $community); }
        catch (VkFailure $error) { $io->error($error->getMessage().' (code '.$error->apiCode.')'); return Command::FAILURE; }
        $queries = [];
        foreach ($expressions as $index => $expression) { $queries[] = new SearchQuery($index + 1, $community, $expression); }
        for ($attempt = 0; ; ++$attempt) {
            $results = $this->provider->searchDirect($queries);
            $failure = $results[0]->failure;
            if ($failure?->kind !== 'rate_wait' || $attempt >= 3) { break; }
            sleep(min(5, max(2, $failure->retryAfter + 1)));
        }
        $rows = []; $ok = true;
        foreach ($results as $index => $result) {
            if ($result->failure) {
                $rows[] = [$index + 1, 'error', 0, $result->failure->kind, $result->failure->apiCode]; $ok = false;
                if (in_array($result->failure->kind, ['authorization', 'action_required', 'unsupported', 'paid_access_required', 'method_restricted'], true)) { break; }
                continue;
            }
            $found = $expected !== null && $index === 0 ? in_array((int) $expected, array_column($result->posts, 'postId'), true) : null;
            if ($found === false) { $ok = false; }
            $rows[] = [$index + 1, 'success', count($result->posts), $found === null ? '—' : ($found ? 'expected_post_found' : 'expected_post_not_matched'), '—'];
        }
        $io->writeln('Получено собственных постов: '.count($this->provider->directPostIds()).'.');
        if ($expected !== null && $results[0]->failure === null) { $io->writeln('Контрольный пост в полученной странице: '.(in_array((int) $expected, $this->provider->directPostIds(), true) ? 'есть' : 'нет').'.'); }
        $io->table(['Запрос №', 'Результат', 'Публикаций', 'Проверка / ошибка', 'Код VK'], $rows);
        $io->note('Тексты не сохранены; в статистику записаны только технические сведения. Поиск выполняется локально среди последних 100 постов сообщества (wall.get, offset=0).');
        return $ok ? Command::SUCCESS : Command::FAILURE;
    }
}
