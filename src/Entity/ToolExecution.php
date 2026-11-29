<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ToolExecutionStatus;
use App\Repository\ToolExecutionRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: ToolExecutionRepository::class)]
#[ORM\Table(name: 'tool_execution')]
#[ORM\Index(name: 'idx_tool_execution_tenant', columns: ['tenant_id', 'created_at'])]
class ToolExecution implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Conversation $conversation;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Agent $agent;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $user;

    #[ORM\Column(length: 80)]
    private string $toolName;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    private array $arguments;

    #[ORM\Column(length: 20, enumType: ToolExecutionStatus::class)]
    private ToolExecutionStatus $status;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $resultSummary;

    #[ORM\Column]
    private int $durationMs;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param array<string, mixed> $arguments
     */
    public function __construct(Tenant $tenant, ?Conversation $conversation, ?Agent $agent, ?User $user, string $toolName, array $arguments, ToolExecutionStatus $status, ?string $resultSummary, int $durationMs)
    {
        $this->id = Uuid::v7();
        $this->tenant = $tenant;
        $this->conversation = $conversation;
        $this->agent = $agent;
        $this->user = $user;
        $this->toolName = mb_substr($toolName, 0, 80);
        $this->arguments = $arguments;
        $this->status = $status;
        $this->resultSummary = null === $resultSummary ? null : mb_substr($resultSummary, 0, 2000);
        $this->durationMs = $durationMs;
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

    public function getConversation(): ?Conversation
    {
        return $this->conversation;
    }

    public function getAgent(): ?Agent
    {
        return $this->agent;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function getToolName(): string
    {
        return $this->toolName;
    }

    /**
     * @return array<string, mixed>
     */
    public function getArguments(): array
    {
        return $this->arguments;
    }

    public function getStatus(): ToolExecutionStatus
    {
        return $this->status;
    }

    public function getResultSummary(): ?string
    {
        return $this->resultSummary;
    }

    public function getDurationMs(): int
    {
        return $this->durationMs;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
