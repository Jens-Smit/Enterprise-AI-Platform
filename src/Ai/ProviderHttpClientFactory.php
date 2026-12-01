<?php

declare(strict_types=1);

namespace App\Ai;

use App\Entity\LlmProvider;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * HTTP client used for provider calls: per-provider timeouts and optional SSRF
 * protection (blocking private/link-local networks such as cloud metadata endpoints).
 */
class ProviderHttpClientFactory
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly bool $allowPrivateNetworks,
    ) {
    }

    public function create(LlmProvider $provider): HttpClientInterface
    {
        $client = $this->httpClient->withOptions([
            'timeout' => min(60, $provider->getTimeoutSeconds()),
            'max_duration' => $provider->getTimeoutSeconds(),
        ]);

        return $this->allowPrivateNetworks ? $client : new NoPrivateNetworkHttpClient($client);
    }
}
