<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Knowledge\S3RequestSigner;
use PHPUnit\Framework\TestCase;

/**
 * Verified against the official AWS Signature Version 4 example
 * (Amazon S3 documentation, "GET /test.txt" with a range header).
 */
final class S3RequestSignerTest extends TestCase
{
    private const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    public function testMatchesTheOfficialAwsExampleVector(): void
    {
        $signer = new S3RequestSigner('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1');
        $headers = $signer->sign('GET', '/test.txt', [
            'host' => 'examplebucket.s3.amazonaws.com',
            'range' => 'bytes=0-9',
        ], [], self::EMPTY_SHA256, new \DateTimeImmutable('2013-05-24T00:00:00+00:00'));

        self::assertSame('20130524T000000Z', $headers['x-amz-date']);
        self::assertSame(self::EMPTY_SHA256, $headers['x-amz-content-sha256']);
        self::assertSame(
            'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, SignedHeaders=host;range;x-amz-content-sha256;x-amz-date, Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
            $headers['authorization'],
        );
    }

    public function testSignsHeadersInLowerCaseSortedOrderAndEncodesTheScope(): void
    {
        $signer = new S3RequestSigner('AKID', 'secret', 'eu-central-1');
        $signed = $signer->sign('GET', '/bucket/obj', ['HOST' => 's3.example.org', 'Range' => 'bytes=0-1'], [], self::EMPTY_SHA256, new \DateTimeImmutable('2020-01-01T00:00:00+00:00'));

        self::assertSame('host;range;x-amz-content-sha256;x-amz-date', $this->signedHeaders($signed['authorization']));
        self::assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKID/20200101/eu-central-1/s3/aws4_request', $signed['authorization']);
        self::assertMatchesRegularExpression('/, Signature=[0-9a-f]{64}$/', $signed['authorization']);
    }

    /**
     * @return string the SignedHeaders list without the surrounding header parts
     */
    private function signedHeaders(string $authorization): string
    {
        self::assertMatchesRegularExpression('/SignedHeaders=[a-z0-9;-]+, Signature=/', $authorization);

        return (string) preg_replace('/.*SignedHeaders=([a-z0-9;-]+), Signature=.*/s', '$1', $authorization);
    }
}
