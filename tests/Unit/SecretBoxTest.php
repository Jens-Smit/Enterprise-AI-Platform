<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Security\Crypto\SecretBox;
use PHPUnit\Framework\TestCase;

final class SecretBoxTest extends TestCase
{
    private static function key(): string
    {
        return base64_encode(random_bytes(\SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    public function testRoundTripAndCiphertextIsNotPlain(): void
    {
        $box = new SecretBox('k1:'.self::key());
        $encrypted = $box->encrypt('sk-geheim-123');

        self::assertStringNotContainsString('sk-geheim-123', $encrypted);
        self::assertSame('sk-geheim-123', $box->decrypt($encrypted));
        self::assertNotSame($encrypted, $box->encrypt('sk-geheim-123'), 'nonce must be random');
    }

    public function testRotationKeepsOldSecretsReadableAndReencryptsWithActiveKey(): void
    {
        $old = self::key();
        $legacy = (new SecretBox('k1:'.$old))->encrypt('alt');

        $rotated = new SecretBox('k2:'.self::key().',k1:'.$old);
        self::assertSame('k2', $rotated->getActiveKeyId());
        self::assertSame('alt', $rotated->decrypt($legacy));
        self::assertTrue($rotated->needsRotation($legacy));
        self::assertFalse($rotated->needsRotation($rotated->encrypt('neu')));
    }

    public function testTamperedCiphertextIsRejected(): void
    {
        $box = new SecretBox('k1:'.self::key());
        $encrypted = $box->encrypt('wert');
        [$prefix, $keyId, $data] = explode(':', $encrypted, 3);
        $raw = base64_decode($data, true);
        self::assertIsString($raw);
        $raw[\strlen($raw) - 1] = \chr(\ord($raw[\strlen($raw) - 1]) ^ 0x01);
        $tampered = $prefix.':'.$keyId.':'.base64_encode($raw);

        $this->expectException(\RuntimeException::class);
        $box->decrypt($tampered);
    }

    public function testUnknownKeyIsRejected(): void
    {
        $encrypted = (new SecretBox('k1:'.self::key()))->encrypt('wert');

        $this->expectException(\RuntimeException::class);
        (new SecretBox('k9:'.self::key()))->decrypt($encrypted);
    }

    public function testInvalidKeyConfigurationFailsFast(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SecretBox('k1:'.base64_encode('zu-kurz'));
    }

    public function testUnconfiguredBoxRefusesToEncrypt(): void
    {
        $box = new SecretBox('');
        self::assertFalse($box->isConfigured());
        $this->expectException(\LogicException::class);
        $box->encrypt('x');
    }
}
