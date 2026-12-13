<?php

declare(strict_types=1);

namespace App\Knowledge;

use App\Entity\Tenant;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * S3-compatible object storage (AWS S3, MinIO, Ceph, …) via path-style requests signed
 * with AWS Signature V4. No SDK dependency: the three operations the platform needs
 * (PUT/GET/DELETE object) are plain HTTP calls on symfony/http-client, so the SSRF and
 * timeout behaviour stays in platform hands.
 *
 * Keys keep the local layout ("<tenant-uuid>/<random-uuid>.bin"); credentials come from
 * the environment and are validated lazily so the service can be wired in every
 * deployment, including those running on the local volume driver.
 */
final class S3Storage implements DocumentStorageInterface
{
    public function __construct(
        private readonly string $endpoint,
        private readonly string $bucket,
        private readonly string $region,
        private readonly string $accessKeyId,
        private readonly string $secretAccessKey,
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    public function store(Tenant $tenant, string $sourceFile): array
    {
        $content = @file_get_contents($sourceFile);
        if (false === $content) {
            throw new \RuntimeException('Die hochgeladene Datei konnte nicht gelesen werden.');
        }
        $relative = $tenant->getId()->toRfc4122().'/'.Uuid::v4()->toRfc4122().'.bin';
        $path = '/'.$this->bucket.'/'.$relative;
        $response = $this->httpClient->request('PUT', $this->url($relative), ['headers' => $this->sign('PUT', $path, $content), 'body' => $content]);
        if ($response->getStatusCode() >= 300) {
            throw new \RuntimeException('Die Datei konnte nicht im Objektspeicher gespeichert werden.');
        }

        return ['path' => $relative, 'sha256' => hash('sha256', $content), 'size' => \strlen($content)];
    }

    public function read(string $relative): string
    {
        $relative = self::validateKey($relative);
        $path = '/'.$this->bucket.'/'.$relative;
        $response = $this->httpClient->request('GET', $this->url($relative), ['headers' => $this->sign('GET', $path)]);
        if (404 === $response->getStatusCode()) {
            throw new \RuntimeException('Die gespeicherte Datei fehlt im Objektspeicher.');
        }

        return $response->getContent(true);
    }

    public function delete(string $relative): void
    {
        $relative = self::validateKey($relative);
        $path = '/'.$this->bucket.'/'.$relative;
        $response = $this->httpClient->request('DELETE', $this->url($relative), ['headers' => $this->sign('DELETE', $path), 'buffer' => false]);
        if (!\in_array($response->getStatusCode(), [200, 204, 404], true)) {
            throw new \RuntimeException('Die Datei konnte nicht aus dem Objektspeicher gelöscht werden.');
        }
    }

    /**
     * @param array<string, string> $extraHeaders
     *
     * @return array<string, string>
     */
    private function sign(string $method, string $path, ?string $body = null, array $extraHeaders = []): array
    {
        $this->assertConfigured();
        $url = rtrim($this->endpoint, '/').$path;
        $host = (string) (parse_url($url, \PHP_URL_HOST) ?? '');
        $port = parse_url($url, \PHP_URL_PORT);
        if (null !== $port && !\in_array($port, [80, 443], true)) {
            $host .= ':'.$port;
        }
        $headers = array_merge(['host' => $host], array_change_key_case($extraHeaders, \CASE_LOWER));
        if (null !== $body) {
            $headers['content-type'] = 'application/octet-stream';
        }

        return (new S3RequestSigner($this->accessKeyId, $this->secretAccessKey, $this->region))
            ->sign($method, $path, $headers, [], hash('sha256', (string) $body), new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    /**
     * HEAD on the bucket: any HTTP answer (including 403 without list permission) means
     * endpoint and credentials are wired and the service answers; transport errors or an
     * unconfigured backend report false.
     */
    public function isHealthy(): bool
    {
        try {
            $this->assertConfigured();
            $response = $this->httpClient->request('HEAD', rtrim($this->endpoint, '/').'/'.$this->bucket.'/', ['headers' => $this->sign('HEAD', '/'.$this->bucket.'/', null, ['content-length' => '0']), 'timeout' => 5]);

            return $response->getStatusCode() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    private function url(string $relative): string
    {
        return rtrim($this->endpoint, '/').'/'.$this->bucket.'/'.$relative;
    }

    private function assertConfigured(): void
    {
        if ('' === $this->endpoint || '' === $this->bucket || '' === $this->accessKeyId || '' === $this->secretAccessKey) {
            throw new \RuntimeException('Der S3-Objektspeicher ist unvollständig konfiguriert (S3_ENDPOINT, S3_BUCKET, S3_REGION, S3_ACCESS_KEY_ID, S3_SECRET_ACCESS_KEY).');
        }
        if (!\in_array(parse_url($this->endpoint, \PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new \RuntimeException('S3_ENDPOINT muss mit http:// oder https:// beginnen.');
        }
    }

    /**
     * Storage keys are server-generated "<uuid>/<uuid>.bin"; anything else is rejected
     * before it can reach a request path (no key injection).
     */
    private static function validateKey(string $relative): string
    {
        if (!preg_match('#^[0-9a-f-]{36}/[0-9a-f-]{36}\.bin$#', $relative)) {
            throw new \InvalidArgumentException('Invalid storage path.');
        }

        return $relative;
    }
}
