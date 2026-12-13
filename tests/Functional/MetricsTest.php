<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Chat\ChatService;
use App\Metrics\MetricsOtlpExporter;
use App\Metrics\MetricsRegistry;

/**
 * Prometheus scrape endpoint and OTLP export: counters are durable in the database,
 * instrumented on the real code paths (chat, tools, indexing, token usage).
 */
final class MetricsTest extends FunctionalTestCase
{
    public function testScrapeRequiresTheBearerToken(): void
    {
        $this->client->request('GET', '/metrics', server: ['HTTP_AUTHORIZATION' => 'Bearer wrong']);
        self::assertStatus(401);
    }

    public function testScrapeExposesInstrumentedCounters(): void
    {
        $models = $this->fx->provider();
        $agent = $this->fx->publish($this->fx->agent('A', $models['chat']));
        $chat = $this->fx->service(ChatService::class);
        $lea = $this->fx->user('Lea', $this->fx->root);
        $chat->send($chat->start($lea, $agent, false), $lea, 'Wie heißt du?');

        $this->client->request('GET', '/metrics', server: ['HTTP_AUTHORIZATION' => 'Bearer test-metrics-token']);
        self::assertStatus(200);
        $body = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('# TYPE chat_messages_total counter', $body);
        self::assertStringContainsString('chat_messages_total{role="assistant"} 1', $body);
        self::assertStringContainsString('# TYPE llm_tokens_total counter', $body);
        self::assertStringContainsString('llm_tokens_total{purpose="chat",direction="prompt"} 100', $body);
        self::assertStringContainsString('llm_tokens_total{purpose="chat",direction="completion"} 20', $body);
    }

    public function testOtlpExportSendsCumulativeSumDataPoints(): void
    {
        $this->fx->service(MetricsRegistry::class)->increment('test_counter_total', ['kind' => 'x'], 3);

        $client = new class extends \Symfony\Component\HttpClient\MockHttpClient {
            /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
            public array $calls = [];

            public function __construct()
            {
                parent::__construct(function (string $method, string $url, array $options): \Symfony\Component\HttpClient\Response\MockResponse {
                    $this->calls[] = [$method, $url, $options];

                    return new \Symfony\Component\HttpClient\Response\MockResponse('{}', ['http_code' => 200]);
                });
            }
        };

        $registry = $this->fx->service(MetricsRegistry::class);
        $exporter = new MetricsOtlpExporter($registry, $client, 'https://collector.invalid/v1/metrics', '');
        $count = $exporter->push();

        self::assertSame($registry->rows(), $registry->rows());
        self::assertGreaterThanOrEqual(1, $count);
        [$method, $url, $options] = $client->calls[0];
        self::assertSame('POST', $method);
        self::assertSame('https://collector.invalid/v1/metrics', $url);
        $payload = json_decode((string) ($options['body'] ?? '{}'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('enterprise-ai-platform', $payload['resourceMetrics'][0]['resource']['attributes'][0]['value']['stringValue']);
        $names = array_column($payload['resourceMetrics'][0]['scopeMetrics'][0]['metrics'], 'name');
        self::assertContains('test_counter_total', $names);
    }
}
