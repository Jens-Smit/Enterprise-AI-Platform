<?php

declare(strict_types=1);

namespace App\Audit;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Uid\Uuid;

/**
 * Assigns a correlation id to each request (or accepts a well-formed X-Request-Id from
 * the reverse proxy) and returns it in the response for support and audit correlation.
 */
final class CorrelationId
{
    public const ATTRIBUTE = '_correlation_id';
    private const HEADER = 'X-Request-Id';

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 512)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $incoming = (string) $event->getRequest()->headers->get(self::HEADER, '');
        $id = preg_match('/^[A-Za-z0-9._-]{8,64}$/', $incoming) ? $incoming : Uuid::v4()->toRfc4122();
        $event->getRequest()->attributes->set(self::ATTRIBUTE, $id);
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        $id = $event->getRequest()->attributes->get(self::ATTRIBUTE);
        if ($event->isMainRequest() && \is_string($id)) {
            $event->getResponse()->headers->set(self::HEADER, $id);
        }
    }
}
