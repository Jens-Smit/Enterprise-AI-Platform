<?php

declare(strict_types=1);

namespace App\Service;

use App\Audit\AuditActor;
use App\Audit\AuditLogger;
use App\Entity\LlmProvider;
use App\Entity\User;
use App\Security\Crypto\SecretBox;
use Doctrine\ORM\EntityManagerInterface;

class ProviderService
{
    public function __construct(
        private readonly SecretBox $secretBox,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param string|null $newApiKey null = keep existing key, '' = keep, any other value replaces it
     */
    public function save(LlmProvider $provider, #[\SensitiveParameter] ?string $newApiKey, bool $removeKey, bool $approve, User $user): void
    {
        $keyChanged = false;
        if ($removeKey) {
            $provider->setEncryptedApiKey(null, null);
            $keyChanged = true;
        } elseif (null !== $newApiKey && '' !== trim($newApiKey)) {
            $key = trim($newApiKey);
            $provider->setEncryptedApiKey($this->secretBox->encrypt($key), SecretBox::hint($key));
            $keyChanged = true;
        }
        $isNew = !$this->em->contains($provider);
        if ($approve && !$provider->isApproved()) {
            $provider->approve($user);
        } elseif (!$approve && $provider->isApproved()) {
            $provider->revokeApproval();
        }
        $this->em->persist($provider);
        $this->em->flush();
        $this->audit->log($isNew ? 'provider.create' : 'provider.update', resourceType: 'provider', resourceId: $provider->getId()->toRfc4122(), context: [
            'type' => $provider->getType()->value,
            'keyChanged' => $keyChanged,
            'approved' => $provider->isApproved(),
            'enabled' => $provider->isEnabled(),
            'allowPersonalData' => $provider->isAllowPersonalData(),
        ], tenant: $provider->getTenant(), actor: AuditActor::user($user));
    }

    /**
     * Re-encrypts all secrets with the active key. Returns number of re-encrypted values.
     */
    public function rotateSecrets(): int
    {
        $count = 0;
        foreach ($this->em->getRepository(LlmProvider::class)->findAll() as $provider) {
            $enc = $provider->getApiKeyEncrypted();
            if (null !== $enc && $this->secretBox->needsRotation($enc)) {
                $provider->setEncryptedApiKey($this->secretBox->encrypt($this->secretBox->decrypt($enc)), $provider->getApiKeyHint());
                ++$count;
            }
        }
        foreach ($this->em->getRepository(User::class)->findAll() as $user) {
            $enc = $user->getTotpSecretEncrypted();
            if (null !== $enc && $this->secretBox->needsRotation($enc)) {
                $plain = $this->secretBox->decrypt($enc);
                $enabled = $user->isMfaEnabled();
                $user->setTotpSecret($this->secretBox->encrypt($plain), $plain);
                $user->setMfaEnabled($enabled);
                ++$count;
            }
        }
        $this->em->flush();
        $this->audit->log('secrets.rotate', context: ['count' => $count, 'activeKey' => $this->secretBox->getActiveKeyId()]);

        return $count;
    }
}
