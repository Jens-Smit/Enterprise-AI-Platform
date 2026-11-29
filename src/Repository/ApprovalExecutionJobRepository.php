<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ApprovalExecutionJob;
use App\Entity\ApprovalRequest;
use App\Enum\ApprovalJobStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ApprovalExecutionJob>
 */
class ApprovalExecutionJobRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApprovalExecutionJob::class);
    }

    public function findOneByApproval(ApprovalRequest $request): ?ApprovalExecutionJob
    {
        return $this->findOneBy(['approvalRequest' => $request]);
    }

    /** @return list<ApprovalExecutionJob> */
    public function findExecutable(int $limit = 100): array
    {
        return $this->findBy(['status' => ApprovalJobStatus::Pending], ['createdAt' => 'ASC'], $limit);
    }
}
