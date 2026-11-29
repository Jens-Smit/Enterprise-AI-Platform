<?php

declare(strict_types=1);

namespace App\Command;

use App\Audit\AuditChainVerifier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:audit:verify', description: 'Prüft die Hash-Kette des Audit-Logs auf Manipulation (Exit-Code 1 bei Verletzung)')]
final class AuditVerifyCommand extends Command
{
    public function __construct(private readonly AuditChainVerifier $verifier)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $result = $this->verifier->verify();
        if ($result['valid']) {
            $io->success(\sprintf('Audit-Log intakt (%d Einträge geprüft).', $result['checked']));

            return Command::SUCCESS;
        }
        $io->error(\sprintf('Integritätsverletzung bei Eintrag %s: %s', $result['brokenAtId'], $result['reason']));

        return Command::FAILURE;
    }
}
