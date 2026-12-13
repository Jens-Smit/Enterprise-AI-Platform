<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Deterministic OIDC provider (IdP) for the test environment: serves discovery, JWKS and
 * the token endpoint, and signs ID tokens (RS256) with a key pair generated per run.
 *
 * The test drives the authorization step: it parses the redirect to the
 * authorization_endpoint and configures {@see $expectedNonce} / {@see $codeChallenge}
 * before calling the callback, exactly like a real provider would echo them back.
 */
final class MockOidpHttpClient extends MockHttpClient
{
    private const ISSUER = 'https://idp.test';

    public ?string $expectedNonce = null;
    public ?string $codeChallenge = null;
    public ?string $tokenEmail = null;
    public ?string $tokenName = null;
    /** @var list<array{grant_type: string, code: string, redirect_uri: string, client_id: string, code_verifier: string}> */
    public array $tokenRequests = [];

    private string $privateKey;
    /** @var array{n: string, e: string, kid: string, kty: string, alg: string, use: string} */
    private array $jwk;

    public function __construct()
    {
        $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        if (false === $resource) {
            throw new \RuntimeException('OpenSSL key generation failed.');
        }
        $details = openssl_pkey_get_details($resource);
        if (false === $details || !isset($details['rsa']['n'], $details['rsa']['e'])) {
            throw new \RuntimeException('OpenSSL key details unavailable.');
        }
        // Details['key'] contains the public key only; export the private key for signing.
        if (!openssl_pkey_export($resource, $privateKeyPem)) {
            throw new \RuntimeException('OpenSSL key export failed.');
        }
        $this->privateKey = $privateKeyPem;
        $modulus = self::base64urlEncode((string) $details['rsa']['n']);
        $this->jwk = [
            'kty' => 'RSA',
            'alg' => 'RS256',
            'use' => 'sig',
            'kid' => 'test-key-1',
            'n' => $modulus,
            'e' => self::base64urlEncode((string) $details['rsa']['e']),
        ];
        parent::__construct(fn (string $method, string $url, array $options): MockResponse => self::respond($this, $method, $url, $options));
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function respond(self $idp, string $method, string $url, array $options): MockResponse
    {
        $path = (string) (parse_url($url, \PHP_URL_PATH) ?: '/');
        if (str_ends_with($path, '/openid-configuration')) {
            return self::json([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::ISSUER.'/authorize',
                'token_endpoint' => self::ISSUER.'/token',
                'jwks_uri' => self::ISSUER.'/jwks.json',
                'response_types_supported' => ['code'],
                'code_challenge_methods_supported' => ['S256'],
            ]);
        }
        if (str_ends_with($path, '/jwks.json')) {
            return self::json(['keys' => [$idp->jwk]]);
        }
        if (str_ends_with($path, '/token')) {
            parse_str((string) ($options['body'] ?? ''), $body);
            $idp->tokenRequests[] = [
                'grant_type' => self::str($body['grant_type'] ?? null),
                'code' => self::str($body['code'] ?? null),
                'redirect_uri' => self::str($body['redirect_uri'] ?? null),
                'client_id' => self::str($body['client_id'] ?? null),
                'code_verifier' => self::str($body['code_verifier'] ?? null),
            ];
            if ('authorization_code' !== ($body['grant_type'] ?? '') || 'mock-code' !== ($body['code'] ?? '')) {
                return self::json(['error' => 'invalid_grant'], 400);
            }
            if (null !== $idp->codeChallenge && !hash_equals($idp->codeChallenge, self::base64urlEncode(hash('sha256', self::str($body['code_verifier'] ?? null), true)))) {
                return self::json(['error' => 'invalid_grant'], 400);
            }

            return self::json([
                'access_token' => 'mock-access-token',
                'token_type' => 'Bearer',
                'expires_in' => 300,
                'id_token' => $idp->signIdToken(email: $idp->tokenEmail, name: $idp->tokenName),
            ]);
        }

        return self::json(['error' => 'not_found'], 404);
    }

    /**
     * RS256-signed ID token with the claims the platform requires.
     */
    public function signIdToken(?string $email = null, ?string $name = null, ?string $nonce = null, ?int $expiresAt = null): string
    {
        $header = self::base64urlEncode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $this->jwk['kid']], \JSON_THROW_ON_ERROR));
        $payload = self::base64urlEncode((string) json_encode([
            'iss' => self::ISSUER,
            'sub' => 'user-123',
            'aud' => 'test-client',
            'exp' => $expiresAt ?? time() + 300,
            'iat' => time(),
            'email' => $email ?? 'neu@sso.test',
            'name' => $name ?? 'Neuer SSO-Benutzer',
            'nonce' => $nonce ?? $this->expectedNonce ?? '',
        ], \JSON_THROW_ON_ERROR));
        openssl_sign($header.'.'.$payload, $signature, $this->privateKey, \OPENSSL_ALGO_SHA256);

        return $header.'.'.$payload.'.'.self::base64urlEncode((string) $signature);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data, int $code = 200): MockResponse
    {
        return new MockResponse((string) json_encode($data, \JSON_THROW_ON_ERROR), ['http_code' => $code, 'response_headers' => ['content-type' => 'application/json']]);
    }

    private static function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function str(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
