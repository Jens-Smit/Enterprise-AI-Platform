<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ApprovalStatus;
use App\Enum\ApprovalType;
use App\Repository\ApprovalRequestRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Pending external action (email, agent-to-agent message) that a human must approve
 * before the platform executes it.
 */
#[ORM\Entity(repositoryClass: ApprovalRequestRepository::class)]
#[ORM\Table(name: 'approval_request')]
#[ORM\Index(name: 'idx_approval_status', columns: ['tenant_id', 'status'])]
class ApprovalRequest implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\Column(length: 30, enumType: ApprovalType::class)]
    private ApprovalType $type;

    #[ORM\Column(length: 20, enumType: ApprovalStatus::class)]
    private ApprovalStatus $status = ApprovalStatus::Pending;

    #[ORM\Column(length: 255)]
    private string $title;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    private array $payload;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $requestedBy;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Agent $agent;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Conversation $conversation;

    /** Unit whose approvers are responsible (agent's unit or target agent's unit). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?OrgUnit $approverUnit;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $decidedBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\OneToOne(mappedBy: 'approvalRequest', cascade: ['persist', 'remove'])]
    private ?ApprovalExecutionJob $executionJob = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $decisionComment = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $resultMessage = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(Tenant $tenant, ApprovalType $type, string $title, array $payload, ?User $requestedBy, ?Agent $agent, ?Conversation $conversation, ?OrgUnit $approverUnit)
    {
        $this->id = Uuid::v7();
        $this->tenant = $tenant;
        $this->type = $type;
        $this->title = mb_substr($title, 0, 255);
        $this->payload = $payload;
        $this->requestedBy = $requestedBy;
        $this->agent = $agent;
        $this->conversation = $conversation;
        $this->approverUnit = $approverUnit;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getType(): ApprovalType
    {
        return $this->type;
    }

    public function getStatus(): ApprovalStatus
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return ApprovalStatus::Pending === $this->status;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    public function getPayloadString(string $key): string
    {
        $value = $this->payload[$key] ?? '';

        return \is_scalar($value) ? (string) $value : '';
    }

    public function getRequestedBy(): ?User
    {
        return $this->requestedBy;
    }

    public function getAgent(): ?Agent
    {
        return $this->agent;
    }

    public function getConversation(): ?Conversation
    {
        return $this->conversation;
    }

    public function getApproverUnit(): ?OrgUnit
    {
        return $this->approverUnit;
    }

    public function reject(User $by, ?string $comment): void
    {
        $this->assertPending();
        $this->status = ApprovalStatus::Rejected;
        $this->decidedBy = $by;
        $this->decidedAt = new \DateTimeImmutable();
        $this->decisionComment = $comment;
    }

    /**
     * Human decision "yes". The external action is executed by the outbox job (P0.4),
     * never inside the decision transaction.
     */
    public function markApproved(User $by, ?string $comment): void
    {
        $this->assertPending();
        $this->status = ApprovalStatus::Approved;
        $this->decidedBy = $by;
        $this->decidedAt = new \DateTimeImmutable();
        $this->decisionComment = $comment;
    }

    public function isApproved(): bool
    {
        return ApprovalStatus::Approved === $this->status;
    }

    /** Withdraws a pending or approved request before its action has been executed. */
    public function cancel(User $by, ?string $comment): void
    {
        if (\in_array($this->status, [ApprovalStatus::Executed, ApprovalStatus::Failed, ApprovalStatus::Rejected], true)) {
            throw new \DomainException('The approval request has already been decided.');
        }
        $this->status = ApprovalStatus::Cancelled;
        $this->decidedBy = $by;
        $this->decidedAt = new \DateTimeImmutable();
        $this->decisionComment = $comment;
    }

    public function markExecuted(?string $comment, string $result): void
    {
        $this->assertDecided();
        $this->status = ApprovalStatus::Executed;
        $this->decisionComment = $comment;
        $this->resultMessage = $result;
    }

    public function markFailed(?string $comment, string $error): void
    {
        $this->assertDecided();
        $this->status = ApprovalStatus::Failed;
        $this->decisionComment = $comment;
        $this->resultMessage = mb_substr($error, 0, 2000);
    }

    public function getDecidedBy(): ?User
    {
        return $this->decidedBy;
    }

    public function getDecidedAt(): ?\DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function getDecisionComment(): ?string
    {
        return $this->decisionComment;
    }

    public function getResultMessage(): ?string
    {
        return $this->resultMessage;
    }

    public function getExecutionJob(): ?ApprovalExecutionJob
    {
        return $this->executionJob;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    private function assertPending(): void
    {
        if (!$this->isPending()) {
            throw new \DomainException('The approval request has already been decided.');
        }
    }

    private function assertDecided(): void
    {
        if (!$this->isApproved()) {
            throw new \DomainException('The approved action can no longer be finalized.');
        }
    }
}
