<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class UserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof User) {
            return;
        }
        if (!$user->isActive()) {
            throw new CustomUserMessageAccountStatusException('Ihr Konto ist deaktiviert.');
        }
        if (null !== $user->getTenant() && !$user->getTenant()->isActive()) {
            throw new CustomUserMessageAccountStatusException('Ihr Unternehmen ist auf dieser Plattform deaktiviert.');
        }
        if (null === $user->getTenant() && !$user->isPlatformAdmin()) {
            throw new CustomUserMessageAccountStatusException('Ihr Konto ist keinem Unternehmen zugeordnet.');
        }
    }

    public function checkPostAuth(UserInterface $user, mixed $token = null): void
    {
    }
}
