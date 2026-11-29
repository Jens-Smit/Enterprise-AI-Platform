<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\AgentMessageStatus;
use App\Enum\DataCategory;
use App\Repository\AgentMessageRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Log of every mediated agent-to-agent request.
 */
#[ORM\Entity(repositoryClass: AgentMessageRepository::class)]
#[ORM\Table(name: 'agent_message')]
class AgentMessage implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CommunicationRule $rule;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Agent $sourceAgent;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Agent $targetAgent;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $requestedBy;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Conversation $conversation;

    #[ORM\Column(length: 20, enumType: DataCategory::class)]
    private DataCategory $category;

    #[ORM\Column(length: 20, enumType: AgentMessageStatus::class)]
    private AgentMessageStatus $status;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $requestText;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $responseText = null;

    #[ORM\Column(length: 64)]
    private string $requestHash;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $reason = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ApprovalRequest $approval = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $completedAt = null;

    public function __construct(Tenant $tenant, ?CommunicationRule $rule, ?Agent $sourceAgent, ?Agent $targetAgent, ?User $requestedBy, ?Conversation $conversation, DataCategory $category, string $requestText, AgentMessageStatus $status)
    {
        $this->id = Uuid::v7();
        $this->tenant = $tenant;
        $this->rule = $rule;
        $this->sourceAgent = $sourceAgent;
        $this->targetAgent = $targetAgent;
        $this->requestedBy = $requestedBy;
        $this->conversation = $conversation;
        $this->category = $category;
        $this->requestText = $requestText;
        $this->requestHash = hash('sha256', $requestText);
        $this->status = $status;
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

    public function getRule(): ?CommunicationRule
    {
        return $this->rule;
    }

    public function getSourceAgent(): ?Agent
    {
        return $this->sourceAgent;
    }

    public function getTargetAgent(): ?Agent
    {
        return $this->targetAgent;
    }

    public function getRequestedBy(): ?User
    {
        return $this->requestedBy;
    }

    public function getConversation(): ?Conversation
    {
        return $this->conversation;
    }

    public function getCategory(): DataCategory
    {
        return $this->category;
    }

    public function getStatus(): AgentMessageStatus
    {
        return $this->status;
    }

    public function getRequestText(): ?string
    {
        return $this->requestText;
    }

    public function getResponseText(): ?string
    {
        return $this->responseText;
    }

    public function getRequestHash(): string
    {
        return $this->requestHash;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getApproval(): ?ApprovalRequest
    {
        return $this->approval;
    }

    public function awaitApproval(ApprovalRequest $approval): void
    {
        $this->status = AgentMessageStatus::PendingApproval;
        $this->approval = $approval;
    }

    public function deliver(string $response, bool $retainContent): void
    {
        $this->status = AgentMessageStatus::Delivered;
        $this->responseText = $retainContent ? $response : null;
        if (!$retainContent) {
            $this->requestText = null;
        }
        $this->completedAt = new \DateTimeImmutable();
    }

    public function close(AgentMessageStatus $status, string $reason): void
    {
        $this->status = $status;
        $this->reason = mb_substr($reason, 0, 2000);
        $this->requestText = null !== $this->rule && $this->rule->isLogContent() ? $this->requestText : null;
        $this->completedAt = new \DateTimeImmutable();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCompletedAt(): ?\DateTimeImmutable
    {
        return $this->completedAt;
    }
}
