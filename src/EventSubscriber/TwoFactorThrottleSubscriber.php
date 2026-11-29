<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Brute-force protection for the second factor: at most 5 code submissions per
 * 5 minutes per session and client IP. Runs before the firewall (priority 16 > 8).
 */
final class TwoFactorThrottleSubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire(service: 'limiter.mfa_attempt')]
        private readonly RateLimiterFactory $mfaAttemptLimiter,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 16]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod('POST') || '/2fa_check' !== $request->getPathInfo()) {
            return;
        }
        $sessionId = $request->hasPreviousSession() ? $request->getSession()->getId() : 'none';
        $limit = $this->mfaAttemptLimiter->create(hash('sha256', $sessionId.'|'.$request->getClientIp()))->consume();
        if (!$limit->isAccepted()) {
            $event->setResponse(new Response(
                'Zu viele Fehlversuche. Bitte warten Sie einige Minuten und versuchen Sie es erneut.',
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Content-Type' => 'text/plain; charset=UTF-8', 'Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())],
            ));
        }
    }
}
