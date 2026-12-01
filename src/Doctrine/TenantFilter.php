<?php

declare(strict_types=1);

namespace App\Doctrine;

use App\Entity\TenantOwnedInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;

/**
 * Defence-in-depth: when enabled (for every request of a tenant user, see
 * App\EventSubscriber\TenantFilterSubscriber) all ORM reads of tenant-owned entities are
 * restricted to the current tenant at SQL level, in addition to explicit repository
 * scoping and voters.
 */
final class TenantFilter extends SQLFilter
{
    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        if (!$targetEntity->getReflectionClass()->implementsInterface(TenantOwnedInterface::class)) {
            return '';
        }
        if (!$this->hasParameter('tenant_id')) {
            // Fail closed: an enabled filter without tenant never returns rows.
            return '1 = 0';
        }

        return \sprintf('%s.tenant_id = %s', $targetTableAlias, $this->getParameter('tenant_id'));
    }
}
