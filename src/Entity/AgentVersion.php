<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AgentVersionRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Immutable, approved snapshot of an agent configuration.
 */
#[ORM\Entity(repositoryClass: AgentVersionRepository::class, readOnly: true)]
#[ORM\Table(name: 'agent_version')]
#[ORM\UniqueConstraint(name: 'uniq_agent_version', columns: ['agent_id', 'version_number'])]
class AgentVersion implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Agent $agent;

    #[ORM\Column]
    private int $versionNumber;

    /** @var array{name: string, description: ?string, systemPrompt: string, chatModelId: ?string, temperature: ?float, maxOutputTokens: ?int, knowledgeBaseIds: list<string>, retrievalTopK: int, tools: list<string>, maxToolIterations: int} */
    #[ORM\Column(type: 'json')]
    private array $snapshot;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $submittedBy;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $approvedBy;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $note;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param array{name: string, description: ?string, systemPrompt: string, chatModelId: ?string, temperature: ?float, maxOutputTokens: ?int, knowledgeBaseIds: list<string>, retrievalTopK: int, tools: list<string>, maxToolIterations: int} $snapshot
     */
    public function __construct(Agent $agent, int $versionNumber, array $snapshot, ?User $submittedBy, ?User $approvedBy, ?string $note = null)
    {
        $this->id = Uuid::v7();
        $this->agent = $agent;
        $this->tenant = $agent->getTenant();
        $this->versionNumber = $versionNumber;
        $this->snapshot = $snapshot;
        $this->submittedBy = $submittedBy;
        $this->approvedBy = $approvedBy;
        $this->note = $note;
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

    public function getAgent(): Agent
    {
        return $this->agent;
    }

    public function getVersionNumber(): int
    {
        return $this->versionNumber;
    }

    /**
     * @return array{name: string, description: ?string, systemPrompt: string, chatModelId: ?string, temperature: ?float, maxOutputTokens: ?int, knowledgeBaseIds: list<string>, retrievalTopK: int, tools: list<string>, maxToolIterations: int}
     */
    public function getSnapshot(): array
    {
        return $this->snapshot;
    }

    public function getSubmittedBy(): ?User
    {
        return $this->submittedBy;
    }

    public function getApprovedBy(): ?User
    {
        return $this->approvedBy;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
