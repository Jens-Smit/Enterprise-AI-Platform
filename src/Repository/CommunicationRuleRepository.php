<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\CommunicationRule;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<CommunicationRule>
 */
class CommunicationRuleRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CommunicationRule::class);
    }

    /**
     * @return list<CommunicationRule>
     */
    public function findForTarget(Agent $target): array
    {
        return $this->findBy(['tenant' => $target->getTenant(), 'targetAgent' => $target]);
    }

    /**
     * Target agents that the given source agent may contact at all (effective rules only).
     *
     * @return list<CommunicationRule>
     */
    public function findEffectiveForSource(Agent $source, \DateTimeImmutable $now): array
    {
        $rules = $this->findBy(['tenant' => $source->getTenant(), 'enabled' => true]);

        return array_values(array_filter($rules, static fn (CommunicationRule $r): bool => $r->isEffective($now) && $r->coversSource($source)));
    }
}
