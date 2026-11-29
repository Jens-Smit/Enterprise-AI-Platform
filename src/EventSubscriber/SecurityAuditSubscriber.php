<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Audit\AuditActor;
use App\Audit\AuditLogger;
use App\Entity\User;
use App\Enum\AuditOutcome;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Audit trail for authentication and authorization events.
 */
final class SecurityAuditSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly AuditLogger $audit, private readonly EntityManagerInterface $em)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'onLoginSuccess',
            LoginFailureEvent::class => 'onLoginFailure',
            LogoutEvent::class => 'onLogout',
            TwoFactorAuthenticationEvents::FAILURE => 'onTwoFactorFailure',
            TwoFactorAuthenticationEvents::COMPLETE => 'onTwoFactorComplete',
            KernelEvents::EXCEPTION => ['onException', 10],
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof User) {
            return;
        }
        $user->recordLogin();
        $this->em->flush();
        $this->audit->log('auth.login', AuditOutcome::Success, 'user', $user->getId()->toRfc4122(), ['mfaPending' => $user->isMfaEnabled()], $user->getTenant(), AuditActor::user($user));
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $identifier = (string) $event->getRequest()->request->get('email', '');
        $this->audit->log('auth.login', AuditOutcome::Failure, null, null, [
            'identifierHash' => hash('sha256', mb_strtolower($identifier)),
            'reason' => $event->getException()->getMessageKey(),
        ], null, AuditActor::anonymous('login attempt'));
    }

    public function onLogout(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();
        if ($user instanceof User) {
            $this->audit->log('auth.logout', AuditOutcome::Success, 'user', $user->getId()->toRfc4122(), [], $user->getTenant(), AuditActor::user($user));
        }
    }

    public function onTwoFactorFailure(TwoFactorAuthenticationEvent $event): void
    {
        $user = $event->getToken()->getUser();
        if ($user instanceof User) {
            $this->audit->log('auth.mfa', AuditOutcome::Failure, 'user', $user->getId()->toRfc4122(), [], $user->getTenant(), AuditActor::user($user));
        }
    }

    public function onTwoFactorComplete(TwoFactorAuthenticationEvent $event): void
    {
        $user = $event->getToken()->getUser();
        if ($user instanceof User) {
            $this->audit->log('auth.mfa', AuditOutcome::Success, 'user', $user->getId()->toRfc4122(), [], $user->getTenant(), AuditActor::user($user));
        }
    }

    public function onException(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();
        if (!$e instanceof AccessDeniedException) {
            return;
        }
        $request = $event->getRequest();
        $this->audit->log('access.denied', AuditOutcome::Denied, null, null, [
            'route' => $request->attributes->get('_route'),
            'method' => $request->getMethod(),
            'path' => $request->getPathInfo(),
            'attributes' => array_map(static fn (mixed $a): string => \is_string($a) ? $a : get_debug_type($a), $e->getAttributes()),
        ]);
    }
}
