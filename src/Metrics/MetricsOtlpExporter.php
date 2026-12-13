<?php

declare(strict_types=1);

namespace App\Metrics;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Pushes the durable counters as an OTLP/HTTP JSON export
 * (https://opentelemetry.io/docs/specs/otlp/#otlphttp, application/json) to a
 * collector endpoint. Without an SDK dependency: the payload contains one
 * cumulative sum data point per counter, which every OTLP-capable backend
 * (OpenTelemetry Collector, Grafana Alloy, ...) accepts.
 */
final class MetricsOtlpExporter
{
    public function __construct(
        private readonly MetricsRegistry $registry,
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%app.otel_metrics_url%')]
        private readonly string $endpoint,
        #[Autowire('%app.otel_metrics_token%')]
        private readonly string $token,
    ) {
    }

    /**
     * @throws \RuntimeException when no endpoint is configured or the collector rejects the export
     */
    public function push(): int
    {
        if ('' === trim($this->endpoint)) {
            throw new \RuntimeException('Kein OTLP-Endpunkt konfiguriert (OTEL_METRICS_URL).');
        }
        $rows = $this->registry->rows();
        if ([] === $rows) {
            return 0;
        }
        $metrics = [];
        foreach ($rows as $row) {
            $attributes = [];
            foreach ($row['labels'] as $key => $value) {
                $attributes[] = ['key' => (string) $key, 'value' => ['stringValue' => (string) $value]];
            }
            $metrics[] = [
                'name' => $row['name'],
                'sum' => [
                    'dataPoints' => [[
                        'asInt' => (string) $row['value'],
                        'timeUnixNano' => (string) (int) (microtime(true) * 1e9),
                        'attributes' => $attributes,
                    ]],
                    'aggregationTemporality' => 'AGGREGATION_TEMPORALITY_CUMULATIVE',
                    'isMonotonic' => true,
                ],
            ];
        }
        $payload = ['resourceMetrics' => [[
            'resource' => ['attributes' => [['key' => 'service.name', 'value' => ['stringValue' => 'enterprise-ai-platform']]]],
            'scopeMetrics' => [[
                'scope' => ['name' => 'app.metrics', 'version' => '1.0'],
                'metrics' => $metrics,
            ]],
            'schemaUrl' => 'https://opentelemetry.io/schemas/1.24.0',
        ]]];

        $headers = ['Content-Type' => 'application/json'];
        if ('' !== trim($this->token)) {
            $headers['Authorization'] = 'Bearer '.trim($this->token);
        }
        $response = $this->httpClient->request('POST', $this->endpoint, ['headers' => $headers, 'json' => $payload]);
        if ($response->getStatusCode() >= 300) {
            throw new \RuntimeException(\sprintf('OTLP-Collector hat den Export mit HTTP %d abgelehnt.', $response->getStatusCode()));
        }

        return \count($metrics);
    }
}
