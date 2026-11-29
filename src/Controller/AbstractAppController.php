<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Tenant;
use App\Entity\User;
use App\Enum\Permission;
use App\Repository\AbstractTenantRepository;
use App\Security\Voter\AppVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Shared helpers for tenant-facing controllers. Every lookup goes through the
 * tenant-aware repositories so that foreign IDs answer with 404, never with data.
 */
abstract class AbstractAppController extends AbstractController
{
    protected function currentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /** The authenticated user, guaranteed to be a member of a tenant (platform admins are rejected). */
    protected function member(): User
    {
        $user = $this->currentUser();
        if (null === $user->getTenant()) {
            throw $this->createAccessDeniedException('Plattform-Administratoren haben keinen Zugriff auf Mandantendaten.');
        }

        return $user;
    }

    protected function tenant(): Tenant
    {
        return $this->member()->requireTenant();
    }

    /**
     * @template T of object
     *
     * @param AbstractTenantRepository<T> $repository
     *
     * @return T
     */
    protected function findOr404(AbstractTenantRepository $repository, string $id): object
    {
        return $repository->findOneForTenant($this->tenant(), $id) ?? throw $this->createNotFoundException();
    }

    protected function denyUnlessPermission(Permission $permission, ?object $subject = null): void
    {
        $this->denyAccessUnlessGranted(AppVoter::perm($permission), $subject);
    }

    protected function isPermitted(Permission $permission, ?object $subject = null): bool
    {
        return $this->isGranted(AppVoter::perm($permission), $subject);
    }

    /** Validates the CSRF token of a plain (non-Form-component) POST request. */
    protected function requireCsrf(Request $request, string $tokenId): void
    {
        $token = $request->request->get('_token');
        if (!\is_string($token) || !$this->isCsrfTokenValid($tokenId, $token)) {
            throw new AccessDeniedHttpException('Ungültiges oder abgelaufenes Formular-Token. Bitte laden Sie die Seite neu.');
        }
    }

    /**
     * Runs a domain operation and converts expected business rule violations into a flash message.
     *
     * @param string|\Closure(): string $successMessage a closure is evaluated after the operation
     *                                                  (for messages reflecting the new state)
     */
    protected function attempt(callable $operation, string|\Closure $successMessage): bool
    {
        try {
            $operation();
        } catch (\DomainException|\InvalidArgumentException $e) {
            $this->addFlash('error', $e->getMessage());

            return false;
        }
        $this->addFlash('success', $successMessage instanceof \Closure ? $successMessage() : $successMessage);

        return true;
    }

    protected function optionalString(Request $request, string $key, int $maxLength = 2000): ?string
    {
        $value = $request->request->get($key);
        if (!\is_string($value)) {
            return null;
        }
        $value = trim($value);

        return '' === $value ? null : mb_substr($value, 0, $maxLength);
    }
}
