<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Tenant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Repository base class whose lookups always require the tenant explicitly.
 * Combined with the Doctrine tenant filter and voters this gives defence in depth
 * against cross-tenant access through manipulated identifiers (IDOR/BOLA).
 *
 * @template T of object
 *
 * @extends ServiceEntityRepository<T>
 */
abstract class AbstractTenantRepository extends ServiceEntityRepository
{
    /**
     * @return T|null
     */
    public function findOneForTenant(Tenant $tenant, string|Uuid $id): ?object
    {
        if (\is_string($id)) {
            if (!Uuid::isValid($id)) {
                return null;
            }
            $id = Uuid::fromString($id);
        }

        return $this->findOneBy(['id' => $id, 'tenant' => $tenant]);
    }

    /**
     * @param array<string, 'ASC'|'DESC'> $orderBy
     *
     * @return list<T>
     */
    public function findAllForTenant(Tenant $tenant, array $orderBy = []): array
    {
        return $this->findBy(['tenant' => $tenant], $orderBy);
    }
}
