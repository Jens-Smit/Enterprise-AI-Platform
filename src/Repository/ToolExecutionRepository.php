<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ToolExecution;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<ToolExecution>
 */
class ToolExecutionRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ToolExecution::class);
    }
}
