<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\LlmProvider;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<LlmProvider>
 */
class LlmProviderRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LlmProvider::class);
    }
}
