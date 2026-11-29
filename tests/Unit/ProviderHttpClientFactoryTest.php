<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Ai\ProviderHttpClientFactory;
use App\Entity\LlmProvider;
use App\Entity\Tenant;
use App\Enum\ProviderType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ProviderHttpClientFactoryTest extends TestCase
{
    private static function provider(): LlmProvider
    {
        return new LlmProvider(new Tenant('Firma', 'firma'), 'P', ProviderType::OpenAiCompatible);
    }

    public function testRedirectToPrivateNetworkIsBlocked(): void
    {
        $redirect = new MockResponse('', ['http_code' => 302, 'response_headers' => ['content-type' => 'text/plain', 'location' => 'http://169.254.169.254/latest/meta-data/']]);
        $client = (new ProviderHttpClientFactory(new MockHttpClient($redirect), false))->create(self::provider());

        $this->expectException(TransportException::class);
        $client->request('GET', 'http://93.184.216.34/')->getContent();
    }

    public function testIpv6LoopbackAndPrivateRangesAreBlocked(): void
    {
        $client = (new ProviderHttpClientFactory(new MockHttpClient(new MockResponse('{}')), false))->create(self::provider());

        foreach (['http://[::1]:8080/', 'http://[fe80::1]/', 'http://[fd00::1]/', 'http://[::ffff:127.0.0.1]/'] as $url) {
            try {
                $client->request('GET', $url)->getContent();
                self::fail('Request to '.$url.' was not blocked.');
            } catch (TransportException $e) {
                self::assertStringContainsString('blocked', $e->getMessage());
            }
        }
    }

    public function testPublicNetworkTargetIsAllowedWithProtectionEnabled(): void
    {
        $client = (new ProviderHttpClientFactory(new MockHttpClient(new MockResponse('{"ok":true}')), false))->create(self::provider());

        self::assertSame('{"ok":true}', $client->request('GET', 'http://93.184.216.34/v1/models')->getContent());
    }

    public function testBlocksPrivateNetworkTargetsBySsrfDefault(): void
    {
        $client = (new ProviderHttpClientFactory(new MockHttpClient(new MockResponse('{}')), false))->create(self::provider());

        foreach (['http://169.254.169.254/latest/meta-data/', 'http://127.0.0.1:5432/', 'http://10.0.0.5/v1/chat/completions'] as $url) {
            try {
                $client->request('GET', $url)->getContent();
                self::fail('Request to '.$url.' was not blocked.');
            } catch (TransportException $e) {
                self::assertStringContainsString('blocked', $e->getMessage());
            }
        }
    }

    public function testPrivateNetworksCanBeAllowedForLocalModels(): void
    {
        $client = (new ProviderHttpClientFactory(new MockHttpClient(new MockResponse('{"ok":true}')), true))->create(self::provider());

        self::assertSame('{"ok":true}', $client->request('GET', 'http://127.0.0.1:11434/api/tags')->getContent());
    }
}
