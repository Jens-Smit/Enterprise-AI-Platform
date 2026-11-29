<?php

declare(strict_types=1);

namespace App\Doctrine;

use App\Entity\User;
use App\Security\Crypto\DecryptionException;
use App\Security\Crypto\SecretBox;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;

/**
 * Decrypts the TOTP secret into a transient property when a user is loaded,
 * so that the 2FA provider can verify codes. The plain secret is never persisted.
 */
#[AsEntityListener(event: Events::postLoad, method: 'postLoad', entity: User::class)]
final class UserTotpSecretListener
{
    public function __construct(private readonly SecretBox $secretBox, private readonly LoggerInterface $logger)
    {
    }

    public function postLoad(User $user): void
    {
        $encrypted = $user->getTotpSecretEncrypted();
        if (null === $encrypted) {
            return;
        }
        try {
            $user->setPlainTotpSecret($this->secretBox->decrypt($encrypted));
        } catch (DecryptionException $e) {
            // MFA cannot be verified -> 2FA provider fails closed (login impossible until reset).
            $this->logger->critical('TOTP secret of a user could not be decrypted.', ['user' => $user->getId()->toRfc4122(), 'error' => $e->getMessage()]);
        }
    }
}
