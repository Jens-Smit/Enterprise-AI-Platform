<?php

declare(strict_types=1);

namespace App\Command;

use App\Security\Crypto\SecretBox;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:secrets:generate-key', description: 'Erzeugt einen neuen Verschlüsselungsschlüssel für APP_ENCRYPTION_KEYS')]
final class SecretsGenerateKeyCommand extends Command
{
    public function __construct(private readonly SecretBox $secretBox)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('id', null, InputOption::VALUE_REQUIRED, 'Schlüssel-ID (Standard: Datum)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = $input->getOption('id');
        $id = \is_string($id) && '' !== $id ? $id : 'k'.date('Ymd');
        if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $id)) {
            $output->writeln('<error>Ungültige Schlüssel-ID.</error>');

            return Command::INVALID;
        }
        $entry = $id.':'.base64_encode(random_bytes(\SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $output->writeln($entry);
        if ($output->isVerbose() || $this->secretBox->isConfigured()) {
            $output->writeln('', OutputInterface::VERBOSITY_NORMAL);
            $output->writeln('<comment>Zum Rotieren den neuen Eintrag VORNE anstellen, z. B.:</comment>');
            $output->writeln('<comment>APP_ENCRYPTION_KEYS="'.$id.':…,'.$this->secretBox->getActiveKeyId().':…"</comment>');
            $output->writeln('<comment>und danach "bin/console app:secrets:rotate" ausführen.</comment>');
        }

        return Command::SUCCESS;
    }
}
