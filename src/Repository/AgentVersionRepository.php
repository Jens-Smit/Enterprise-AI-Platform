<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\AgentVersion;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<AgentVersion>
 */
class AgentVersionRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AgentVersion::class);
    }

    /**
     * @return list<AgentVersion>
     */
    public function findForAgent(Agent $agent): array
    {
        return $this->findBy(['agent' => $agent], ['versionNumber' => 'DESC']);
    }

    public function nextVersionNumber(Agent $agent): int
    {
        $max = $this->createQueryBuilder('v')->select('MAX(v.versionNumber)')
            ->andWhere('v.agent = :agent')->setParameter('agent', $agent)
            ->getQuery()->getSingleScalarResult();

        return (int) $max + 1;
    }
}
