<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UserTokenRepository;
use App\Service\RetentionService;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Daily housekeeping (run via the scheduler container or cron):
 * chat retention, expired tokens, expired sessions.
 */
#[AsCommand(name: 'app:maintenance', description: 'Tägliche Wartung: Aufbewahrungsfristen, abgelaufene Tokens und Sitzungen')]
final class MaintenanceCommand extends Command
{
    public function __construct(
        private readonly RetentionService $retention,
        private readonly UserTokenRepository $tokens,
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $now = new \DateTimeImmutable();

        foreach ($this->retention->purge($now) as $tenant => $deleted) {
            $io->writeln(\sprintf('Aufbewahrung %s: %d Unterhaltungen gelöscht', $tenant, $deleted));
        }
        $io->writeln(\sprintf('Abgelaufene Tokens gelöscht: %d', $this->tokens->deleteExpired($now)));
        $sessions = (int) $this->connection->executeStatement('DELETE FROM sessions WHERE sess_lifetime < ?', [time()]);
        $io->writeln(\sprintf('Abgelaufene Sitzungen gelöscht: %d', $sessions));
        $io->success('Wartung abgeschlossen.');

        return Command::SUCCESS;
    }
}
