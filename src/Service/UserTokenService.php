<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Entity\UserToken;
use App\Repository\UserTokenRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Selector/verifier tokens for invitations and password resets.
 * The plain token is returned once (for the e-mail/link) and never stored.
 */
class UserTokenService
{
    public function __construct(private readonly UserTokenRepository $tokens, private readonly EntityManagerInterface $em)
    {
    }

    public function issue(User $user, string $purpose, \DateInterval $validity): string
    {
        $this->tokens->invalidateForUser($user);
        $selector = bin2hex(random_bytes(12));
        $verifier = bin2hex(random_bytes(24));
        $this->em->persist(new UserToken($user, $selector, hash('sha256', $verifier), $purpose, (new \DateTimeImmutable())->add($validity)));
        $this->em->flush();

        return $selector.'.'.$verifier;
    }

    /** Validates without consuming. */
    public function find(string $token, string $purpose): ?UserToken
    {
        $parts = explode('.', $token, 2);
        if (2 !== \count($parts) || !ctype_xdigit($parts[0]) || !ctype_xdigit($parts[1])) {
            return null;
        }
        $entity = $this->tokens->findOneBySelector($parts[0]);
        if (null === $entity || $entity->getPurpose() !== $purpose || !$entity->isUsable(new \DateTimeImmutable())) {
            return null;
        }
        if (!hash_equals($entity->getVerifierHash(), hash('sha256', $parts[1]))) {
            return null;
        }

        return $entity;
    }

    public function consume(UserToken $token): void
    {
        $token->markUsed();
        $this->em->flush();
    }
}
