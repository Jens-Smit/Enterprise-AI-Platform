<?php

declare(strict_types=1);

namespace App\Security\Oidc;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Minimal OIDC relying party (Authorization Code Flow + PKCE "S256"), without an SDK
 * dependency. Discovery document and JWKS are cached; the client secret only ever
 * travels to the token endpoint over the provider connection.
 *
 * The state and nonce are single-use and bound to the session; the verifier only
 * accepts tokens whose nonce matches — replayed or cross-session tokens fail.
 */
final class OidcClient
{
    private const CACHE_TTL = 600;

    public function __construct(
        #[Autowire('%app.oidc_enabled%')]
        private readonly bool $enabled,
        #[Autowire('%app.oidc_client_id%')]
        private readonly string $clientId,
        #[Autowire('%app.oidc_client_secret%')]
        private readonly string $clientSecret,
        #[Autowire('%app.oidc_discovery_url%')]
        private readonly string $discoveryUrl,
        #[Autowire('%app.oidc_scopes%')]
        private readonly string $scopes,
        private readonly HttpClientInterface $httpClient,
        private readonly CacheItemPoolInterface $cache,
        private readonly OidcTokenVerifier $verifier,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @return array{location: string, state: string, nonce: string, codeVerifier: string}
     */
    public function buildAuthorizationRequest(string $redirectUri): array
    {
        $metadata = $this->discovery();
        $state = self::base64urlEncode(random_bytes(24));
        $nonce = self::base64urlEncode(random_bytes(24));
        $codeVerifier = self::base64urlEncode(random_bytes(48));
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'scope' => trim($this->scopes),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::base64urlEncode(hash('sha256', $codeVerifier, true)),
            'code_challenge_method' => 'S256',
        ]);

        return [
            'location' => $metadata['authorization_endpoint'].'?'.$query,
            'state' => $state,
            'nonce' => $nonce,
            'codeVerifier' => $codeVerifier,
        ];
    }

    /**
     * Exchanges the authorization code and returns the verified ID token claims.
     *
     * @return array{sub: string, email: string, name: string}
     */
    public function exchangeCode(string $code, string $redirectUri, string $codeVerifier, string $state, string $expectedState, string $expectedNonce): array
    {
        if (!hash_equals($expectedState, $state)) {
            throw new OidcException('Die Anmeldung konnte nicht zugeordnet werden (ungültiger state). Bitte erneut versuchen.');
        }
        $metadata = $this->discovery();
        $response = $this->httpClient->request('POST', (string) $metadata['token_endpoint'], [
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'],
            'body' => http_build_query([
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $redirectUri,
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'code_verifier' => $codeVerifier,
            ]),
        ]);
        if (200 !== $response->getStatusCode()) {
            throw new OidcException('Der Anbieter hat den Anmeldecode abgelehnt. Bitte erneut versuchen.');
        }
        $token = $response->toArray();
        $claims = $this->verifier->verify(
            (string) ($token['id_token'] ?? ''),
            (string) $metadata['issuer'],
            $this->clientId,
            $expectedNonce,
            $this->jwks((string) ($metadata['jwks_uri'] ?? '')),
        );

        return ['sub' => $claims['sub'], 'email' => $claims['email'], 'name' => $claims['name']];
    }

    /**
     * @return array{issuer: string, authorization_endpoint: string, token_endpoint: string, jwks_uri: string}
     */
    private function discovery(): array
    {
        if (!$this->enabled) {
            throw new OidcException('SSO ist nicht aktiviert.');
        }
        $item = $this->cache->getItem('oidc.discovery.'.hash('sha256', $this->discoveryUrl));
        if ($item->isHit()) {
            /** @var array{issuer: string, authorization_endpoint: string, token_endpoint: string, jwks_uri: string} */
            return $item->get();
        }
        try {
            $metadata = $this->httpClient->request('GET', $this->discoveryUrl, ['headers' => ['Accept' => 'application/json']])->toArray();
        } catch (\Throwable) {
            throw new OidcException('Der SSO-Anbieter ist derzeit nicht erreichbar.');
        }
        foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
            if (!\is_string($metadata[$key] ?? null) || '' === $metadata[$key]) {
                throw new OidcException('Die Konfiguration des SSO-Anbieters ist unvollständig.');
            }
        }
        $item->set($metadata)->expiresAfter(self::CACHE_TTL);
        $this->cache->save($item);

        return $metadata;
    }

    /**
     * @return array<string, mixed>
     */
    private function jwks(string $uri): array
    {
        $item = $this->cache->getItem('oidc.jwks.'.hash('sha256', $uri));
        if ($item->isHit()) {
            /** @var array<string, mixed> */
            return $item->get();
        }
        try {
            $jwks = $this->httpClient->request('GET', $uri, ['headers' => ['Accept' => 'application/json']])->toArray();
        } catch (\Throwable) {
            throw new OidcException('Die Schlüssel des SSO-Anbieters sind derzeit nicht erreichbar.');
        }
        $item->set($jwks)->expiresAfter(self::CACHE_TTL);
        $this->cache->save($item);

        return $jwks;
    }

    public static function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
