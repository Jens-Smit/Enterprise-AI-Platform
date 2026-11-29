<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Conversation;
use App\Entity\Tenant;
use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<Conversation>
 */
class ConversationRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Conversation::class);
    }

    /**
     * @return list<Conversation>
     */
    public function findForUser(User $user, int $limit = 50): array
    {
        return $this->createQueryBuilder('c')
            ->join('c.agent', 'a')->addSelect('a')
            ->andWhere('c.user = :user')->setParameter('user', $user)
            ->orderBy('c.updatedAt', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()->getResult();
    }

    /**
     * Metadata listing for administrators (no message content).
     *
     * @return list<Conversation>
     */
    public function findRecentForTenant(Tenant $tenant, int $limit = 100): array
    {
        return $this->createQueryBuilder('c')
            ->join('c.agent', 'a')->addSelect('a')
            ->join('c.user', 'u')->addSelect('u')
            ->andWhere('c.tenant = :tenant')->setParameter('tenant', $tenant)
            ->orderBy('c.updatedAt', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()->getResult();
    }

    public function deleteOlderThan(Tenant $tenant, \DateTimeImmutable $threshold): int
    {
        return (int) $this->getEntityManager()->createQuery(
            'DELETE FROM App\Entity\Conversation c WHERE c.tenant = :tenant AND c.updatedAt < :threshold'
        )->setParameter('tenant', $tenant)->setParameter('threshold', $threshold)->execute();
    }
}
