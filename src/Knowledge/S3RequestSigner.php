<?php

declare(strict_types=1);

namespace App\Knowledge;

/**
 * AWS Signature Version 4 for S3 requests (path-style). Kept dependency-free and pure:
 * given method, path, query, headers and payload hash it returns the headers that must
 * accompany the request (x-amz-date, x-amz-content-sha256, Authorization).
 *
 * Header names must be lowercase; the host header must be present. Port 80/443 are
 * omitted from the host header, other ports (e.g. MinIO on :9000) are kept.
 */
final class S3RequestSigner
{
    private const ALGORITHM = 'AWS4-HMAC-SHA256';

    /**
     * @param array<string, string> $headers lowercase header name => value (must contain "host")
     * @param array<string, string> $query   query parameters (raw values, will be RFC 3986 encoded)
     */
    public function __construct(
        private readonly string $accessKeyId,
        private readonly string $secretAccessKey,
        private readonly string $region,
    ) {
    }

    /**
     * Returns the signed request headers (a copy of $headers plus signature headers).
     *
     * @param array<string, string> $headers
     * @param array<string, string> $query
     *
     * @return array<string, string>
     */
    public function sign(string $method, string $path, array $headers, array $query, string $payloadHash, \DateTimeImmutable $now): array
    {
        $amzDate = $now->format('Ymd\THis\Z');
        $dateStamp = $now->format('Ymd');
        $headers = array_merge(array_change_key_case($headers, \CASE_LOWER), [
            'x-amz-date' => $amzDate,
            'x-amz-content-sha256' => $payloadHash,
        ]);
        ksort($headers);
        $canonicalHeaders = '';
        $signedHeaders = [];
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name.':'.trim((string) $value)."\n";
            $signedHeaders[] = $name;
        }
        $signedHeaderList = implode(';', $signedHeaders);

        $canonicalRequest = implode("\n", [
            $method,
            self::canonicalPath($path),
            self::canonicalQuery($query),
            $canonicalHeaders,
            $signedHeaderList,
            $payloadHash,
        ]);
        $scope = $dateStamp.'/'.$this->region.'/s3/aws4_request';
        $stringToSign = implode("\n", [self::ALGORITHM, $amzDate, $scope, hash('sha256', $canonicalRequest)]);

        $key = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac('sha256', $this->region, hash_hmac('sha256', $dateStamp, 'AWS4'.$this->secretAccessKey, true), true), true), true);
        $signature = hash_hmac('sha256', $stringToSign, $key);

        $headers['authorization'] = self::ALGORITHM.' Credential='.$this->accessKeyId.'/'.$scope.', SignedHeaders='.$signedHeaderList.', Signature='.$signature;

        return $headers;
    }

    private static function canonicalPath(string $path): string
    {
        $encoded = [];
        foreach (explode('/', ltrim($path, '/')) as $segment) {
            $encoded[] = rawurlencode($segment);
        }

        return '/'.implode('/', $encoded);
    }

    /**
     * @param array<string, string> $query
     */
    private static function canonicalQuery(array $query): string
    {
        if ([] === $query) {
            return '';
        }
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[] = rawurlencode((string) $name).'='.rawurlencode((string) $value);
        }
        sort($pairs);

        return implode('&', $pairs);
    }
}
