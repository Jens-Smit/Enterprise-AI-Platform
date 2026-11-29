<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UsageRecordRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Token accounting without any content. Basis for budgets and aggregated statistics.
 */
#[ORM\Entity(repositoryClass: UsageRecordRepository::class)]
#[ORM\Table(name: 'usage_record')]
#[ORM\Index(name: 'idx_usage_tenant_time', columns: ['tenant_id', 'created_at'])]
class UsageRecord implements TenantOwnedInterface
{
    public const PURPOSE_CHAT = 'chat';
    public const PURPOSE_EMBEDDING = 'embedding';
    public const PURPOSE_AGENT_CALL = 'agent_call';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Agent $agent;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?OrgUnit $orgUnit;

    #[ORM\Column(length: 200)]
    private string $modelLabel;

    #[ORM\Column(length: 20)]
    private string $purpose;

    #[ORM\Column]
    private int $promptTokens;

    #[ORM\Column]
    private int $completionTokens;

    #[ORM\Column(nullable: true)]
    private ?float $estimatedCost;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Tenant $tenant, ?User $user, ?Agent $agent, ?OrgUnit $orgUnit, string $modelLabel, string $purpose, int $promptTokens, int $completionTokens, ?float $estimatedCost)
    {
        $this->id = Uuid::v7();
        $this->tenant = $tenant;
        $this->user = $user;
        $this->agent = $agent;
        $this->orgUnit = $orgUnit;
        $this->modelLabel = mb_substr($modelLabel, 0, 200);
        $this->purpose = $purpose;
        $this->promptTokens = max(0, $promptTokens);
        $this->completionTokens = max(0, $completionTokens);
        $this->estimatedCost = $estimatedCost;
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

    public function getTotalTokens(): int
    {
        return $this->promptTokens + $this->completionTokens;
    }

    public function getPromptTokens(): int
    {
        return $this->promptTokens;
    }

    public function getCompletionTokens(): int
    {
        return $this->completionTokens;
    }

    public function getPurpose(): string
    {
        return $this->purpose;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
