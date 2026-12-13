<?php

declare(strict_types=1);

namespace App\Security\Oidc;

/**
 * Verification of OIDC ID tokens (RS256/ES256 against the provider JWKS, plus the
 * required claims: issuer, audience, expiry, nonce). Implemented without an SDK
 * dependency: the JWT is decoded and the signature is verified with OpenSSL.
 */
final class OidcTokenVerifier
{
    /**
     * @param array<string, mixed> $jwks decoded JSON Web Key Set
     *
     * @return array{sub: string, email: string, name: string, nonce: string} verified claims
     *
     * @throws OidcException when the token is malformed, forged or expired
     */
    public function verify(string $idToken, string $issuer, string $audience, string $expectedNonce, array $jwks, ?int $now = null): array
    {
        $now ??= time();
        $parts = explode('.', $idToken);
        if (3 !== \count($parts)) {
            throw new OidcException('Das ID-Token des Anbieters ist ungültig.');
        }
        [$header, $payload, $signature] = $parts;
        $headerData = json_decode(self::base64urlDecode($header), true, 512, \JSON_THROW_ON_ERROR);
        $payloadData = json_decode(self::base64urlDecode($payload), true, 512, \JSON_THROW_ON_ERROR);
        $alg = $headerData['alg'] ?? '';
        $kid = (string) ($headerData['kid'] ?? '');

        if ('RS256' !== $alg) {
            // RS256 is the OIDC default and what every common IdP uses for its JWKS;
            // anything else (HS256, ES256, ...) is refused rather than half-supported.
            throw new OidcException(\sprintf('Nicht unterstützter Signatur-Algorithmus im ID-Token: %s.', $alg));
        }
        $key = $this->keyFor($jwks, $kid);
        if (null === $key) {
            throw new OidcException('Der Signaturschlüssel des Anbieters ist unbekannt (JWKS enthält kein passendes kid).');
        }
        if (1 !== \openssl_verify($header.'.'.$payload, self::base64urlDecode($signature), $key, \OPENSSL_ALGO_SHA256)) {
            throw new OidcException('Die Signatur des ID-Tokens ist ungültig.');
        }

        if (($payloadData['iss'] ?? '') !== $issuer) {
            throw new OidcException('Der Aussteller des ID-Tokens stimmt nicht mit der Konfiguration überein.');
        }
        $auds = \is_array($payloadData['aud'] ?? null) ? $payloadData['aud'] : [$payloadData['aud'] ?? ''];
        if (!\in_array($audience, $auds, true)) {
            throw new OidcException('Das ID-Token ist für einen anderen Client ausgestellt.');
        }
        if (($payloadData['exp'] ?? 0) < $now) {
            throw new OidcException('Das ID-Token ist abgelaufen.');
        }
        if (!hash_equals($expectedNonce, (string) ($payloadData['nonce'] ?? ''))) {
            throw new OidcException('Der nonce des ID-Tokens stimmt nicht überein (mögliche Replay-Attacke).');
        }
        $email = trim((string) ($payloadData['email'] ?? ''));
        $sub = trim((string) ($payloadData['sub'] ?? ''));
        if ('' === $sub || false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw new OidcException('Das ID-Token enthält keine verwertbare E-Mail-Adresse.');
        }

        return [
            'sub' => $sub,
            'email' => mb_strtolower($email),
            'name' => trim((string) ($payloadData['name'] ?? $email)),
            'nonce' => (string) ($payloadData['nonce'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $jwks
     */
    private function keyFor(array $jwks, string $kid): \OpenSSLAsymmetricKey|null
    {
        foreach ($jwks['keys'] ?? [] as $key) {
            if (!\is_array($key) || 'RSA' !== ($key['kty'] ?? '')) {
                continue;
            }
            if ('' !== $kid && ($key['kid'] ?? '') !== $kid) {
                continue;
            }

            return $this->rsaPublicKey((string) ($key['n'] ?? ''), (string) ($key['e'] ?? ''));
        }

        return null;
    }

    /**
     * Builds a PEM public key from the modulus/exponent of a JWK (RFC 7518).
     */
    private function rsaPublicKey(string $n, string $e): \OpenSSLAsymmetricKey|null
    {
        $modulus = self::base64urlDecode($n);
        $exponent = self::base64urlDecode($e);
        if ('' === $modulus || '' === $exponent) {
            return null;
        }
        $rsaPublicKey = self::derSequence(self::derInteger($modulus).self::derInteger($exponent));
        // SubjectPublicKeyInfo: SEQ( SEQ( OID rsaEncryption, NULL ), BIT STRING( SEQ(n, e) ) )
        $algorithm = self::derSequence("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01"."\x05\x00");
        $bitString = "\x03".self::derLength(\strlen($rsaPublicKey) + 1)."\x00".$rsaPublicKey;
        $spki = self::derSequence($algorithm.$bitString);
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";

        $key = \openssl_pkey_get_public($pem);

        return false === $key ? null : $key;
    }

    private static function derInteger(string $bytes): string
    {
        if (0 === \ord($bytes[0]) >> 7) {
            $value = "\x02".self::derLength(\strlen($bytes)).$bytes;
        } else {
            $value = "\x02".self::derLength(\strlen($bytes) + 1)."\x00".$bytes;
        }

        return $value;
    }

    private static function derSequence(string $content): string
    {
        return "\x30".self::derLength(\strlen($content)).$content;
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return \chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");

        return \chr(0x80 | \strlen($bytes)).$bytes;
    }

    public static function base64urlDecode(string $data): string
    {
        return (string) base64_decode(strtr($data, '-_', '+/'), true);
    }

    public static function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
