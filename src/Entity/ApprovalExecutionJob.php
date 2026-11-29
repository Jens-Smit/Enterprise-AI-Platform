<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ApprovalJobStatus;
use App\Repository\ApprovalExecutionJobRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Transactional-outbox job for an approved external action (e-mail, agent-to-agent call).
 *
 * The approval decision and this job row are committed atomically; the external action
 * runs only after that commit. The unique constraint on the approval request is the
 * idempotency key: one approval can never own two jobs.
 */
#[ORM\Entity(repositoryClass: ApprovalExecutionJobRepository::class)]
#[ORM\Table(name: 'approval_execution_job')]
#[ORM\UniqueConstraint(name: 'uniq_approval_execution_job_approval', columns: ['approval_request_id'])]
class ApprovalExecutionJob
{
    private const MAX_ATTEMPTS = 5;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\OneToOne(inversedBy: 'executionJob')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ApprovalRequest $approvalRequest;

    #[ORM\Column(length: 20, enumType: ApprovalJobStatus::class)]
    private ApprovalJobStatus $status = ApprovalJobStatus::Pending;

    #[ORM\Column]
    private int $attempts = 0;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    public function __construct(ApprovalRequest $approvalRequest)
    {
        $this->id = Uuid::v7();
        $this->approvalRequest = $approvalRequest;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getApprovalRequest(): ApprovalRequest
    {
        return $this->approvalRequest;
    }

    public function getStatus(): ApprovalJobStatus
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return ApprovalJobStatus::Pending === $this->status;
    }

    public function isProcessing(): bool
    {
        return ApprovalJobStatus::Processing === $this->status;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function attemptsExhausted(): bool
    {
        return $this->attempts >= self::MAX_ATTEMPTS;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function markExecuted(): void
    {
        $this->finish(ApprovalJobStatus::Executed, null);
    }

    public function markFailed(string $error): void
    {
        $this->finish(ApprovalJobStatus::Failed, mb_substr($error, 0, 2000));
    }

    /**
     * Releases a claimed job back to "pending" so that a controlled retry can pick it up
     * again (temporary provider outage). The claim counter is not reset.
     */
    public function releaseForRetry(): void
    {
        $this->status = ApprovalJobStatus::Pending;
        $this->startedAt = null;
    }

    private function finish(ApprovalJobStatus $status, ?string $error): void
    {
        $this->status = $status;
        $this->lastError = $error;
        $this->finishedAt = new \DateTimeImmutable();
    }
}
