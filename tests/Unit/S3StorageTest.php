<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Tenant;
use App\Knowledge\S3Storage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Uuid;

/**
 * S3 object storage over a mocked HTTP transport: request shape (path-style URLs,
 * SigV4 authorization, payload hash) and error handling.
 */
final class S3StorageTest extends TestCase
{
    public function testStorePutsTheFileUnderATenantKeyAndReturnsIntegrityData(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('', ['http_code' => 200]);
        });
        $tenant = new Tenant('Acme', 'acme');
        $source = tempnam(sys_get_temp_dir(), 's3t');
        file_put_contents((string) $source, 'file-content');

        $storage = new S3Storage('https://s3.example.org', 'docs', 'eu-central-1', 'AKID', 'secret', $client);
        $stored = $storage->store($tenant, (string) $source);
        unlink((string) $source);

        self::assertMatchesRegularExpression('#^[0-9a-f-]{36}/[0-9a-f-]{36}\.bin$#', $stored['path']);
        self::assertSame(hash('sha256', 'file-content'), $stored['sha256']);
        self::assertSame(12, $stored['size']);
        self::assertCount(1, $requests);
        self::assertSame('PUT', $requests[0]['method']);
        self::assertSame('https://s3.example.org/docs/'.$stored['path'], $requests[0]['url']);
        self::assertSame('file-content', $requests[0]['options']['body']);
        $headers = self::headers($requests[0]['options']);
        self::assertSame('application/octet-stream', $headers['content-type']);
        self::assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKID/', $headers['authorization']);
        self::assertSame(hash('sha256', 'file-content'), $headers['x-amz-content-sha256']);
    }

    public function testReadReturnsObjectContentAndTranslatesMissingObjects(): void
    {
        $missing = Uuid::v4()->toRfc4122().'/'.Uuid::v4()->toRfc4122().'.bin';
        $client = new MockHttpClient(static function (string $method, string $url) use ($missing): MockResponse {
            self::assertSame('GET', $method);

            return str_ends_with($url, '/'.$missing)
                ? new MockResponse('', ['http_code' => 404])
                : new MockResponse('object-body', ['http_code' => 200]);
        });
        $storage = new S3Storage('https://s3.example.org', 'docs', 'eu-central-1', 'AKID', 'secret', $client);
        $tenantId = Uuid::v4()->toRfc4122();

        self::assertSame('object-body', $storage->read($tenantId.'/'.Uuid::v4()->toRfc4122().'.bin'));
        $this->expectException(\RuntimeException::class);
        $storage->read($missing);
    }

    public function testDeleteToleratesMissingObjects(): void
    {
        $client = new MockHttpClient(static fn (string $method, string $url): MockResponse => new MockResponse('', ['http_code' => 404]));
        $storage = new S3Storage('https://s3.example.org', 'docs', 'eu-central-1', 'AKID', 'secret', $client);

        $storage->delete(Uuid::v4()->toRfc4122().'/'.Uuid::v4()->toRfc4122().'.bin');
        $this->expectNotToPerformAssertions();
    }

    /**
     * Storage keys are server-generated; anything else never reaches a request path.
     */
    public function testRejectsInjectedKeys(): void
    {
        $storage = new S3Storage('https://s3.example.org', 'docs', 'eu-central-1', 'AKID', 'secret', new MockHttpClient());

        $this->expectException(\InvalidArgumentException::class);
        $storage->read('../other-tenant/'.Uuid::v4()->toRfc4122().'.bin');
    }

    public function testUnconfiguredBackendIsReportedUnhealthy(): void
    {
        $storage = new S3Storage('', '', '', '', '', new MockHttpClient());

        self::assertFalse($storage->isHealthy());
    }

    public function testHealthyBackendAnswersOnTheBucket(): void
    {
        $seen = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$seen): MockResponse {
            $seen[] = [$method, $url];

            return new MockResponse('', ['http_code' => 403]);
        });
        $storage = new S3Storage('http://minio:9000', 'docs', 'eu-central-1', 'AKID', 'secret', $client);

        self::assertTrue($storage->isHealthy());
        self::assertSame('HEAD', $seen[0][0]);
        self::assertSame('http://minio:9000/docs/', $seen[0][1]);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, string>
     */
    private static function headers(array $options): array
    {
        $headers = [];
        foreach ($options['headers'] ?? [] as $header) {
            if (\is_string($header) && str_contains($header, ':')) {
                [$name, $value] = explode(':', $header, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }

        return $headers;
    }
}
