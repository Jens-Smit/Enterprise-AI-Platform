<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\LlmModel;
use App\Entity\LlmProvider;
use App\Entity\Tenant;
use App\Enum\ModelKind;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<LlmModel>
 */
class LlmModelRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LlmModel::class);
    }

    /**
     * @return list<LlmModel>
     */
    public function findUsable(Tenant $tenant, ModelKind $kind): array
    {
        return $this->createQueryBuilder('m')
            ->join('m.provider', 'p')->addSelect('p')
            ->andWhere('m.tenant = :tenant')->setParameter('tenant', $tenant)
            ->andWhere('m.kind = :kind')->setParameter('kind', $kind)
            ->andWhere('m.enabled = true')->andWhere('p.enabled = true')
            ->orderBy('p.name', \SortDirection::Ascending)->addOrderBy('m.label', \SortDirection::Ascending)
            ->getQuery()->getResult();
    }

    /**
     * @return list<LlmModel>
     */
    public function findByProvider(LlmProvider $provider): array
    {
        return $this->findBy(['provider' => $provider], ['kind' => 'ASC', 'label' => 'ASC']);
    }
}
