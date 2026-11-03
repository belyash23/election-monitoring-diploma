<?php

declare(strict_types=1);

namespace App\Identity\Command;

use App\Identity\Entity\User;
use App\Identity\Service\UserManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Validator\Exception\ValidationFailedException;

#[AsCommand(name: 'app:create-admin', description: 'Создать администратора; пароль вводится скрыто или через stdin.')]
final class CreateAdminCommand extends Command
{
    public function __construct(private UserManager $users) { parent::__construct(); }
    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED)
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Имя', 'Администратор')
            ->addOption('password-stdin', null, InputOption::VALUE_NONE, 'Прочитать пароль из stdin вместо интерактивного ввода');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$input->getOption('password-stdin') && !$input->isInteractive()) {
            $io->error('Для неинтерактивного создания используйте --password-stdin.');
            return Command::INVALID;
        }
        $password = $input->getOption('password-stdin') ? rtrim((string) fgets(STDIN), "\r\n") : $io->askHidden('Пароль (минимум 12 символов)');
        $user = (new User())->setEmail($input->getArgument('email'))->setDisplayName($input->getOption('name'))
            ->setRoles(['ROLE_USER', 'ROLE_ADMIN'])->setPlainPassword($password);
        try {
            $this->users->save($user);
        } catch (ValidationFailedException $exception) {
            foreach ($exception->getViolations() as $violation) {
                $io->error($violation->getPropertyPath().': '.$violation->getMessage());
            }
            return Command::INVALID;
        }
        $io->success('Администратор создан.');
        return Command::SUCCESS;
    }
}
