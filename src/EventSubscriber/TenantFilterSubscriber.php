<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enables the Doctrine tenant filter for all requests of tenant users.
 * Runs after the firewall (controller event) so the authenticated user is known.
 */
final class TenantFilterSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Security $security)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => ['onController', 100]];
    }

    public function onController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $user = $this->security->getUser();
        $filters = $this->em->getFilters();
        if ($user instanceof User && null !== $user->getTenant()) {
            $filter = $filters->enable('tenant');
            $filter->setParameter('tenant_id', $user->getTenant()->getId()->toRfc4122());
        } elseif ($filters->isEnabled('tenant')) {
            $filters->disable('tenant');
        }
    }
}
