<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\Tenant;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<Agent>
 */
class AgentRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Agent::class);
    }

    public function findOneBySlug(Tenant $tenant, string $slug): ?Agent
    {
        return $this->findOneBy(['tenant' => $tenant, 'slug' => $slug]);
    }

    /**
     * @return list<Agent>
     */
    public function findPublished(Tenant $tenant): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.tenant = :tenant')->setParameter('tenant', $tenant)
            ->andWhere('a.activeVersion IS NOT NULL')
            ->andWhere('a.status != :retired')->setParameter('retired', 'retired')
            ->orderBy('a.name', \SortDirection::Ascending)
            ->getQuery()->getResult();
    }
}
