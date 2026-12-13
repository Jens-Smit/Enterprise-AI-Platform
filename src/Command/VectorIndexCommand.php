<?php

declare(strict_types=1);

namespace App\Command;

use App\Knowledge\VectorIndexService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Creates an HNSW index (ANN) per used embedding dimension. Intended for the
 * scheduler; below the chunk threshold the exact scan is faster, so indexes are
 * created only from --min-chunks (default 500). Idempotent.
 */
#[AsCommand(name: 'app:vector:ensure-indexes', description: 'Erzeugt HNSW-Indizes für genutzte Embedding-Dimensionen (ANN-Suche).')]
final class VectorIndexCommand extends Command
{
    public function __construct(private readonly VectorIndexService $vectorIndex)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('min-chunks', null, InputOption::VALUE_REQUIRED, 'Mindestanzahl Chunks pro Dimension (Standard 500)', '500');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $minChunks = max(1, (int) $input->getOption('min-chunks'));

        $created = $this->vectorIndex->ensureAllIndexes($minChunks);
        foreach ($this->vectorIndex->dimensionOverview() as $row) {
            $io->text(\sprintf(
                '<info>%s</info> Dimension %d: %d Chunks%s',
                $row['indexed'] || \in_array($row, $created, true) ? '✓' : '·',
                $row['dims'],
                $row['chunks'],
                $row['indexed'] ? ' (HNSW vorhanden)' : ($row['chunks'] < $minChunks ? \sprintf(' (unter Schwelle %d, exakte Suche)', $minChunks) : ' (neu indiziert)'),
            ));
        }
        $io->success(\sprintf('%d HNSW-Index/Indizes erzeugt.', \count($created)));

        return Command::SUCCESS;
    }
}
