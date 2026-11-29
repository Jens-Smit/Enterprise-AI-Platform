<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ApprovalRequest;
use App\Entity\Tenant;
use App\Entity\User;
use App\Enum\ApprovalStatus;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<ApprovalRequest>
 */
class ApprovalRequestRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApprovalRequest::class);
    }

    /**
     * @return list<ApprovalRequest>
     */
    public function findPending(Tenant $tenant): array
    {
        return $this->findBy(['tenant' => $tenant, 'status' => ApprovalStatus::Pending], ['createdAt' => 'ASC']);
    }

    /**
     * @return list<ApprovalRequest>
     */
    public function findDecided(Tenant $tenant, int $limit = 100): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.tenant = :tenant')->setParameter('tenant', $tenant)
            ->andWhere('a.status != :pending')->setParameter('pending', ApprovalStatus::Pending)
            ->orderBy('a.decidedAt', \SortDirection::Descending)->setMaxResults($limit)
            ->getQuery()->getResult();
    }

    /**
     * @return list<ApprovalRequest>
     */
    public function findRequestedBy(User $user, int $limit = 50): array
    {
        return $this->findBy(['requestedBy' => $user], ['createdAt' => 'DESC'], $limit);
    }
}
