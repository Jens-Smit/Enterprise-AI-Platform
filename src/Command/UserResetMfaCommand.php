<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UserRepository;
use App\Service\MfaService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:user:reset-mfa', description: 'Setzt die Zwei-Faktor-Anmeldung eines Benutzers zurück (Notfallzugang)')]
final class UserResetMfaCommand extends Command
{
    public function __construct(private readonly UserRepository $users, private readonly MfaService $mfa)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $user = $this->users->findOneByEmail(mb_strtolower((string) $input->getArgument('email')));
        if (null === $user) {
            $io->error('Benutzer nicht gefunden.');

            return Command::FAILURE;
        }
        $this->mfa->reset($user);
        $io->success('MFA zurückgesetzt. Die Person muss sie bei der nächsten Anmeldung neu einrichten.');

        return Command::SUCCESS;
    }
}
