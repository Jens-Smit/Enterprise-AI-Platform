<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Security\PermissionChecker;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Users with administrative permissions (and all users of tenants that require MFA)
 * must set up TOTP before they can use anything else.
 */
final class MfaEnforcementSubscriber implements EventSubscriberInterface
{
    private const ALLOWED_ROUTES = ['app_account_mfa', 'app_logout', 'app_login', '2fa_login', '2fa_login_check', 'app_health_live', 'app_health_ready'];

    public function __construct(
        private readonly Security $security,
        private readonly PermissionChecker $permissions,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // After the firewall (priority 8).
        return [KernelEvents::REQUEST => ['onRequest', 0]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $route = (string) $event->getRequest()->attributes->get('_route', '');
        if ('' === $route || \in_array($route, self::ALLOWED_ROUTES, true) || str_starts_with($route, '_')) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User || $user->isMfaEnabled() || !$this->isMfaRequired($user)) {
            return;
        }
        if ('json' === $event->getRequest()->getPreferredFormat() || $event->getRequest()->isXmlHttpRequest()) {
            $event->setResponse(new JsonResponse(['error' => 'Zwei-Faktor-Authentifizierung muss eingerichtet werden.'], 403));

            return;
        }
        $event->setResponse(new RedirectResponse($this->urls->generate('app_account_mfa')));
    }

    public function isMfaRequired(User $user): bool
    {
        return $this->permissions->isPrivileged($user) || ($user->getTenant()?->isMfaRequiredForAll() ?? false);
    }
}
