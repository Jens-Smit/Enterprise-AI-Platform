<?php

declare(strict_types=1);

namespace App\Metrics;

use Doctrine\DBAL\Connection;

/**
 * Process-independent, durable counters in the PostgreSQL table "metrics_counter"
 * (UPSERT per increment). Counters survive restarts and are consistent across
 * php-fpm workers, messenger workers and the scheduler — in contrast to in-memory
 * counters, which a Prometheus scrape would reset on every process restart.
 *
 * Exposed as Prometheus text format ({@see MetricsController}) and as OTLP JSON
 * ({@see MetricsOtlpExporter}); values are monotonic by definition.
 */
final class MetricsRegistry
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param array<string, string> $labels values must be non-empty strings
     */
    public function increment(string $name, array $labels = [], int $by = 1): void
    {
        $clean = [];
        foreach ($labels as $key => $value) {
            $value = trim((string) $value);
            if ('' !== $value) {
                $clean[self::labelName($key)] = $value;
            }
        }
        ksort($clean);

        try {
            $this->connection->executeStatement(
                'INSERT INTO metrics_counter (name, labels, value, updated_at)
                 VALUES (:name, CAST(:labels AS jsonb), :by, NOW())
                 ON CONFLICT (name, labels) DO UPDATE SET value = metrics_counter.value + EXCLUDED.value, updated_at = NOW()',
                ['name' => self::metricName($name), 'labels' => '[]' === json_encode($clean, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) ? '{}' : json_encode($clean, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR), 'by' => $by],
            );
        } catch (\Throwable) {
            // Metrics must never break a user-facing request; a broken counter is
            // surfaced by the /metrics scrape instead.
        }
    }

    /**
     * All counters, sorted for a stable scrape output.
     *
     * @return list<array{name: string, labels: array<string, string>, value: int}>
     */
    public function rows(): array
    {
        try {
            $result = $this->connection->fetchAllAssociative('SELECT name, labels, value FROM metrics_counter ORDER BY name, labels');
        } catch (\Throwable) {
            return [];
        }
        $rows = [];
        foreach ($result as $row) {
            $labels = json_decode((string) $row['labels'], true) ?? [];
            $rows[] = ['name' => (string) $row['name'], 'labels' => \is_array($labels) ? $labels : [], 'value' => (int) $row['value']];
        }

        return $rows;
    }

    /**
     * Prometheus text exposition format:
     *   name{label="value",...} value
     * with a TYPE line per metric family.
     */
    public function renderPrometheus(): string
    {
        $families = [];
        foreach ($this->rows() as $row) {
            $families[$row['name']][] = $row;
        }
        ksort($families);
        $out = '';
        foreach ($families as $name => $rows) {
            $out .= '# TYPE '.$name." counter\n";
            foreach ($rows as $row) {
                $pairs = [];
                foreach ($row['labels'] as $key => $value) {
                    $pairs[] = $key.'="'.str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], (string) $value).'"';
                }
                $out .= $name.([] === $pairs ? '' : '{'.implode(',', $pairs).'}').' '.$row['value']."\n";
            }
        }

        return $out;
    }

    private static function metricName(string $name): string
    {
        $name = (string) preg_replace('/[^a-zA-Z0-9_:]/', '_', $name);

        return '' !== $name ? $name : 'unnamed';
    }

    private static function labelName(string $name): string
    {
        return (string) preg_replace('/[^a-zA-Z0-9_]/', '_', $name);
    }
}
