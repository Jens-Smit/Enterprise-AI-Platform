<?php

declare(strict_types=1);

namespace App\Command;

use App\Audit\AuditActor;
use App\Audit\AuditLogger;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\Crypto\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * First-time setup: verifies the configuration and creates the platform administrator.
 * Run "doctrine:migrations:migrate" before.
 */
#[AsCommand(name: 'app:install', description: 'Prüft die Konfiguration und legt den Plattform-Administrator an')]
final class InstallCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly SecretBox $secretBox,
        private readonly ValidatorInterface $validator,
        private readonly AuditLogger $audit,
        #[Autowire('%app.storage_dir%')] private readonly string $storageDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'E-Mail des Plattform-Administrators')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Anzeigename', 'Plattform-Administrator')
            ->addOption('password-env', null, InputOption::VALUE_REQUIRED, 'Name einer Umgebungsvariablen mit dem Passwort (für nicht-interaktive Installation)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Enterprise AI Platform – Installation');

        if (!$this->secretBox->isConfigured()) {
            $io->error('APP_ENCRYPTION_KEYS ist nicht gesetzt. Erzeugen Sie einen Schlüssel mit "bin/console app:secrets:generate-key".');

            return Command::FAILURE;
        }
        $io->writeln('✔ Verschlüsselungsschlüssel konfiguriert (aktiv: '.$this->secretBox->getActiveKeyId().')');

        if (!is_dir($this->storageDir) && !@mkdir($this->storageDir, 0o770, true) && !is_dir($this->storageDir)) {
            $io->error('Speicherverzeichnis konnte nicht angelegt werden: '.$this->storageDir);

            return Command::FAILURE;
        }
        if (!is_writable($this->storageDir)) {
            $io->error('Speicherverzeichnis ist nicht beschreibbar: '.$this->storageDir);

            return Command::FAILURE;
        }
        $io->writeln('✔ Speicherverzeichnis beschreibbar ('.$this->storageDir.')');

        if ([] !== $this->users->findPlatformAdmins()) {
            $io->success('Es existiert bereits ein Plattform-Administrator. Nichts zu tun.');

            return Command::SUCCESS;
        }

        $email = $input->getOption('email');
        if (!\is_string($email) || '' === $email) {
            $email = (string) $io->ask('E-Mail des Plattform-Administrators');
        }
        $email = mb_strtolower(trim($email));
        if (\count($this->validator->validate($email, [new Assert\NotBlank(), new Assert\Email()])) > 0) {
            $io->error('Ungültige E-Mail-Adresse.');

            return Command::INVALID;
        }

        $passwordEnv = $input->getOption('password-env');
        if (\is_string($passwordEnv) && '' !== $passwordEnv) {
            $password = (string) getenv($passwordEnv);
        } else {
            $password = (string) $io->askHidden('Passwort (mind. 12 Zeichen)');
            if ($password !== (string) $io->askHidden('Passwort wiederholen')) {
                $io->error('Die Passwörter stimmen nicht überein.');

                return Command::INVALID;
            }
        }
        $violations = $this->validator->validate($password, [new Assert\Length(min: 12, max: 4096), new Assert\PasswordStrength(minScore: Assert\PasswordStrength::STRENGTH_MEDIUM)]);
        if (\count($violations) > 0) {
            $io->error('Das Passwort ist zu kurz oder zu schwach.');

            return Command::INVALID;
        }

        $admin = new User(null, $email, (string) $input->getOption('name'));
        $admin->setPlatformAdmin(true);
        $admin->setPassword($this->hasher->hashPassword($admin, $password));
        $this->em->persist($admin);
        $this->em->flush();
        $this->audit->log('platform.install', resourceType: 'user', resourceId: $admin->getId()->toRfc4122(), context: ['email' => $email], actor: AuditActor::system('install'));

        $io->success([
            'Plattform-Administrator angelegt: '.$email,
            'Melden Sie sich an und richten Sie die Zwei-Faktor-Anmeldung ein (Pflicht).',
            'Anschließend unter "Unternehmen" den ersten Mandanten anlegen.',
        ]);

        return Command::SUCCESS;
    }
}
