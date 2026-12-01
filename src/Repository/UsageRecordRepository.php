<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\Tenant;
use App\Entity\UsageRecord;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<UsageRecord>
 */
class UsageRecordRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UsageRecord::class);
    }

    public function sumTenant(Tenant $tenant, \DateTimeImmutable $since): int
    {
        return $this->sum('u.tenant = :tenant', ['tenant' => $tenant], $since);
    }

    public function sumAgent(Agent $agent, \DateTimeImmutable $since): int
    {
        return $this->sum('u.agent = :agent', ['agent' => $agent], $since);
    }

    /**
     * @param list<string> $unitIds
     */
    public function sumUnits(Tenant $tenant, array $unitIds, \DateTimeImmutable $since): int
    {
        if ([] === $unitIds) {
            return 0;
        }

        return $this->sum('u.tenant = :tenant AND IDENTITY(u.orgUnit) IN (:units)', ['tenant' => $tenant, 'units' => $unitIds], $since);
    }

    /**
     * Aggregated statistics without any content.
     *
     * @param list<string>|null $unitIds restrict to usage booked on these units (null = whole tenant)
     *
     * @return list<array{label: string, tokens: int, cost: float|null, requests: int}>
     */
    public function aggregate(Tenant $tenant, \DateTimeImmutable $since, string $groupBy, ?array $unitIds = null): array
    {
        $groupExpr = match ($groupBy) {
            'agent' => "COALESCE(a.name, '(gelöscht)')",
            'unit' => "COALESCE(o.name, '(ohne Einheit)')",
            'model' => 'u.modelLabel',
            'purpose' => 'u.purpose',
            default => throw new \InvalidArgumentException('Unsupported grouping.'),
        };
        $qb = $this->createQueryBuilder('u')
            ->select($groupExpr.' AS label', 'SUM(u.promptTokens + u.completionTokens) AS tokens', 'SUM(u.estimatedCost) AS cost', 'COUNT(u.id) AS requests')
            ->leftJoin('u.agent', 'a')
            ->leftJoin('u.orgUnit', 'o')
            ->andWhere('u.tenant = :tenant')->setParameter('tenant', $tenant)
            ->andWhere('u.createdAt >= :since')->setParameter('since', $since)
            ->groupBy('label')
            ->orderBy('tokens', \SortDirection::Descending);
        if (null !== $unitIds) {
            $qb->andWhere('IDENTITY(u.orgUnit) IN (:units)')->setParameter('units', [] === $unitIds ? ['00000000-0000-0000-0000-000000000000'] : $unitIds);
        }
        $rows = $qb->getQuery()->getArrayResult();

        return array_values(array_map(static fn (array $r): array => [
            'label' => (string) $r['label'],
            'tokens' => (int) $r['tokens'],
            'cost' => null === $r['cost'] ? null : (float) $r['cost'],
            'requests' => (int) $r['requests'],
        ], $rows));
    }

    /**
     * @param array<string, mixed> $params
     */
    private function sum(string $where, array $params, \DateTimeImmutable $since): int
    {
        $qb = $this->createQueryBuilder('u')
            ->select('COALESCE(SUM(u.promptTokens + u.completionTokens), 0)')
            ->andWhere($where)
            ->andWhere('u.createdAt >= :since')->setParameter('since', $since);
        foreach ($params as $k => $v) {
            $qb->setParameter($k, $v);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }
}
