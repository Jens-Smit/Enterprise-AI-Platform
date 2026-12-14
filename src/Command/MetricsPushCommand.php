<?php

declare(strict_types=1);

namespace App\Command;

use App\Metrics\MetricsOtlpExporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Pushes all durable counters once to the configured OTLP/HTTP endpoint
 * (OTEL_METRICS_URL). Meant for the scheduler (e.g. every minute); the push is
 * idempotent because counter values are cumulative.
 */
#[AsCommand(name: 'app:metrics:push', description: 'Exportiert die Zähler als OTLP/HTTP-JSON an den konfigurierten Collector.')]
final class MetricsPushCommand extends Command
{
    public function __construct(private readonly MetricsOtlpExporter $exporter)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $count = $this->exporter->push();
        } catch (\RuntimeException $e) {
            $output->writeln('<error>'.$e->getMessage().'</error>');

            return Command::FAILURE;
        }
        $output->writeln(\sprintf('<info>%d Zähler exportiert.</info>', $count));

        return Command::SUCCESS;
    }
}
