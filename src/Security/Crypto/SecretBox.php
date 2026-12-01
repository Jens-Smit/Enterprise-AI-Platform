<?php

declare(strict_types=1);

namespace App\Security\Crypto;

/**
 * Authenticated symmetric encryption (libsodium XSalsa20-Poly1305) for secrets at rest
 * (provider API keys, TOTP secrets). The key ring comes from APP_ENCRYPTION_KEYS and
 * is never stored in the database, so database dumps alone do not reveal secrets.
 *
 * Format: "v1:<keyId>:<base64(nonce|ciphertext)>". The first key in the ring encrypts,
 * all keys decrypt, which allows rotation (see app:secrets:rotate).
 */
final class SecretBox
{
    private const PREFIX = 'v1';

    /** @var array<string, string> keyId => raw key */
    private array $keys = [];

    private string $activeKeyId = '';

    public function __construct(#[\SensitiveParameter] string $encryptionKeys)
    {
        foreach (array_filter(array_map('trim', explode(',', $encryptionKeys))) as $entry) {
            $parts = explode(':', $entry, 2);
            if (2 !== \count($parts) || !preg_match('/^[A-Za-z0-9_-]{1,32}$/', $parts[0])) {
                throw new \InvalidArgumentException('APP_ENCRYPTION_KEYS entries must look like "<keyId>:<base64 key>".');
            }
            $raw = base64_decode($parts[1], true);
            if (false === $raw || \SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== \strlen($raw)) {
                throw new \InvalidArgumentException(\sprintf('Encryption key "%s" must be %d bytes, base64 encoded.', $parts[0], \SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
            }
            if (isset($this->keys[$parts[0]])) {
                throw new \InvalidArgumentException(\sprintf('Duplicate encryption key id "%s".', $parts[0]));
            }
            $this->keys[$parts[0]] = $raw;
            if ('' === $this->activeKeyId) {
                $this->activeKeyId = $parts[0];
            }
        }
    }

    public static function generateKey(): string
    {
        return base64_encode(sodium_crypto_secretbox_keygen());
    }

    public function isConfigured(): bool
    {
        return '' !== $this->activeKeyId;
    }

    public function getActiveKeyId(): string
    {
        $this->assertConfigured();

        return $this->activeKeyId;
    }

    public function encrypt(#[\SensitiveParameter] string $plaintext): string
    {
        $this->assertConfigured();
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, $this->keys[$this->activeKeyId]);

        return self::PREFIX.':'.$this->activeKeyId.':'.base64_encode($nonce.$cipher);
    }

    public function decrypt(string $payload): string
    {
        $this->assertConfigured();
        $parts = explode(':', $payload, 3);
        if (3 !== \count($parts) || self::PREFIX !== $parts[0]) {
            throw new DecryptionException('Unsupported secret format.');
        }
        $key = $this->keys[$parts[1]] ?? throw new DecryptionException(\sprintf('Unknown encryption key "%s". Was it removed from APP_ENCRYPTION_KEYS?', $parts[1]));
        $raw = base64_decode($parts[2], true);
        if (false === $raw || \strlen($raw) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new DecryptionException('Corrupted secret.');
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
        if (false === $plain) {
            throw new DecryptionException('Secret could not be authenticated (tampered or wrong key).');
        }

        return $plain;
    }

    public function keyIdOf(string $payload): ?string
    {
        $parts = explode(':', $payload, 3);

        return 3 === \count($parts) ? $parts[1] : null;
    }

    public function needsRotation(string $payload): bool
    {
        return $this->keyIdOf($payload) !== $this->getActiveKeyId();
    }

    public static function hint(#[\SensitiveParameter] string $secret): string
    {
        return \strlen($secret) <= 8 ? '••••' : '••••'.substr($secret, -4);
    }

    private function assertConfigured(): void
    {
        if ('' === $this->activeKeyId) {
            throw new \LogicException('APP_ENCRYPTION_KEYS is not configured. Generate a key with "bin/console app:secrets:generate-key".');
        }
    }
}
