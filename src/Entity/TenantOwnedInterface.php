<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Marker for entities that belong to exactly one tenant.
 * The Doctrine "tenant" filter and the voters rely on it.
 */
interface TenantOwnedInterface
{
    public function getTenant(): Tenant;
}
