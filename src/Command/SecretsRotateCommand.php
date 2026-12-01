<?php

declare(strict_types=1);

namespace App\Command;

use App\Security\Crypto\SecretBox;
use App\Service\ProviderService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:secrets:rotate', description: 'Verschlüsselt alle Geheimnisse (API-Schlüssel, TOTP) mit dem aktiven Schlüssel neu')]
final class SecretsRotateCommand extends Command
{
    public function __construct(private readonly ProviderService $providers, private readonly SecretBox $secretBox)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $count = $this->providers->rotateSecrets();
        $io->success(\sprintf('%d Geheimnisse mit Schlüssel "%s" neu verschlüsselt. Alte Schlüssel können nun aus APP_ENCRYPTION_KEYS entfernt werden.', $count, $this->secretBox->getActiveKeyId()));

        return Command::SUCCESS;
    }
}
