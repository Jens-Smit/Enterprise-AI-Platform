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