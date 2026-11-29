<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AuditLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AuditLog>
 */
class AuditLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditLog::class);
    }

    /**
     * @param array{action?: string|null, outcome?: string|null, actor?: string|null} $filters
     *
     * @return list<AuditLog>
     */
    public function search(?string $tenantId, array $filters, int $page, int $perPage = 50): array
    {
        $qb = $this->createQueryBuilder('l')->orderBy('l.id', \SortDirection::Descending)
            ->setFirstResult(max(0, $page - 1) * $perPage)->setMaxResults($perPage);
        if (null !== $tenantId) {
            $qb->andWhere('l.tenantId = :tenant')->setParameter('tenant', $tenantId);
        }
        if (!empty($filters['action'])) {
            $qb->andWhere('l.action LIKE :action')->setParameter('action', addcslashes($filters['action'], '%_').'%');
        }
        if (!empty($filters['outcome'])) {
            $qb->andWhere('l.outcome = :outcome')->setParameter('outcome', $filters['outcome']);
        }
        if (!empty($filters['actor'])) {
            $qb->andWhere('LOWER(l.actorLabel) LIKE :actor')->setParameter('actor', '%'.addcslashes(mb_strtolower($filters['actor']), '%_').'%');
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Inspections of conversations owned by the given user (transparency for the data subject).
     *
     * @return list<AuditLog>
     */
    public function findInspectionsOfUser(string $tenantId, string $userId): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $ids = $conn->fetchFirstColumn(
            "SELECT id FROM audit_log WHERE tenant_id = :t AND action = 'conversation.inspect' AND context->>'ownerId' = :u ORDER BY id DESC LIMIT 100",
            ['t' => $tenantId, 'u' => $userId],
        );

        return [] === $ids ? [] : $this->findBy(['id' => $ids], ['id' => 'DESC']);
    }
}
