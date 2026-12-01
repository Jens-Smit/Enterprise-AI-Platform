<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\KnowledgeProposal;
use App\Entity\Tenant;
use App\Enum\ReviewStatus;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractTenantRepository<KnowledgeProposal>
 */
class KnowledgeProposalRepository extends AbstractTenantRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KnowledgeProposal::class);
    }

    /**
     * @return list<KnowledgeProposal>
     */
    public function findByStatus(Tenant $tenant, ReviewStatus $status, int $limit = 200): array
    {
        return $this->findBy(['tenant' => $tenant, 'status' => $status], ['createdAt' => 'DESC'], $limit);
    }
}
