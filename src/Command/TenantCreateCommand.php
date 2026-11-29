<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\UserToken;
use App\Repository\TenantRepository;
use App\Repository\UserRepository;
use App\Service\AccountMailer;
use App\Service\TenantProvisioner;
use App\Service\UserTokenService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:tenant:create', description: 'Legt ein Unternehmen (Mandant) mit Standardrollen an und lädt den Administrator ein')]
final class TenantCreateCommand extends Command
{
    public function __construct(
        private readonly TenantProvisioner $provisioner,
        private readonly TenantRepository $tenants,
        private readonly UserRepository $users,
        private readonly UserTokenService $tokens,
        private readonly AccountMailer $mailer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Unternehmensname')
            ->addArgument('slug', InputArgument::REQUIRED, 'Kürzel (a-z, 0-9, -)')
            ->addArgument('admin-email', InputArgument::REQUIRED, 'E-Mail des Unternehmensadministrators')
            ->addArgument('admin-name', InputArgument::REQUIRED, 'Name des Unternehmensadministrators')
            ->addOption('no-mail', null, InputOption::VALUE_NONE, 'Keine E-Mail senden, nur den Einladungslink ausgeben');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $slug = (string) $input->getArgument('slug');
        $email = mb_strtolower(trim((string) $input->getArgument('admin-email')));
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,78}[a-z0-9]$/', $slug)) {
            $io->error('Ungültiges Kürzel.');

            return Command::INVALID;
        }
        if (!filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            $io->error('Ungültige E-Mail-Adresse.');

            return Command::INVALID;
        }
        if (null !== $this->tenants->findOneBy(['slug' => $slug]) || null !== $this->users->findOneByEmail($email)) {
            $io->error('Kürzel oder E-Mail-Adresse ist bereits vergeben.');

            return Command::FAILURE;
        }

        $result = $this->provisioner->provision((string) $input->getArgument('name'), $slug, $email, (string) $input->getArgument('admin-name'), null);
        $token = $this->tokens->issue($result['admin'], UserToken::PURPOSE_INVITE, new \DateInterval('P7D'));
        $link = $this->mailer->invitationLink($token);
        if (!$input->getOption('no-mail')) {
            try {
                $this->mailer->sendInvitation($result['admin'], $link, 'Plattformbetrieb');
                $io->writeln('Einladung per E-Mail versendet.');
            } catch (\Throwable $e) {
                $io->warning('E-Mail konnte nicht versendet werden: '.$e->getMessage());
            }
        }
        $io->success(['Unternehmen angelegt: '.$result['tenant']->getName(), 'Einladungslink (7 Tage gültig):', $link]);

        return Command::SUCCESS;
    }
}
