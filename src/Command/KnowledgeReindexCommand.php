<?php

declare(strict_types=1);

namespace App\Command;

use App\Knowledge\KnowledgeService;
use App\Repository\KnowledgeBaseRepository;
use App\Repository\TenantRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:knowledge:reindex', description: 'Plant die Neuindizierung aller Dokumente eines Mandanten ein (z. B. nach Modellwechsel)')]
final class KnowledgeReindexCommand extends Command
{
    public function __construct(
        private readonly TenantRepository $tenants,
        private readonly KnowledgeBaseRepository $knowledgeBases,
        private readonly KnowledgeService $knowledge,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('tenant', InputArgument::REQUIRED, 'Kürzel des Unternehmens');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $tenant = $this->tenants->findOneBy(['slug' => (string) $input->getArgument('tenant')]);
        if (null === $tenant) {
            $io->error('Unternehmen nicht gefunden.');

            return Command::FAILURE;
        }
        $total = 0;
        foreach ($this->knowledgeBases->findAllForTenant($tenant) as $kb) {
            $total += $this->knowledge->reindexKnowledgeBase($kb);
        }
        $io->success(\sprintf('%d Dokumente zur Neuindizierung eingeplant. Der Worker (messenger:consume async) verarbeitet sie.', $total));

        return Command::SUCCESS;
    }
}
