<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\KnowledgeBase;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<KnowledgeBase>
 */
class KnowledgeBaseRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KnowledgeBase::class);
    }
}
