<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\AgentStatus;
use App\Repository\AgentRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * An agent has a mutable working configuration (edited in the builder) and an immutable
 * published snapshot (activeVersion) that production conversations use. Editing never
 * changes what users get until the new configuration has passed review and approval.
 */
#[UniqueEntity(fields: ['tenant', 'slug'], message: 'Dieses Kürzel ist bereits vergeben.', errorPath: 'slug')]
#[ORM\Entity(repositoryClass: AgentRepository::class)]
#[ORM\Table(name: 'agent')]
#[ORM\UniqueConstraint(name: 'uniq_agent_slug', columns: ['tenant_id', 'slug'])]
class Agent implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private OrgUnit $orgUnit;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $owner;

    #[ORM\Column(length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $name;

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[a-z0-9][a-z0-9_-]{1,78}[a-z0-9]$/', message: 'Nur Kleinbuchstaben, Ziffern, "-" und "_" (3–80 Zeichen).')]
    private string $slug;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Assert\Length(max: 2000)]
    private ?string $description = null;

    #[ORM\Column(type: 'text')]
    #[Assert\NotBlank]
    #[Assert\Length(max: 20000)]
    private string $systemPrompt = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LlmModel $chatModel = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 0, max: 2)]
    private ?float $temperature = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 1, max: 200000)]
    private ?int $maxOutputTokens = null;

    /** @var Collection<int, KnowledgeBase> */
    #[ORM\ManyToMany(targetEntity: KnowledgeBase::class)]
    #[ORM\JoinTable(name: 'agent_knowledge_base')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $knowledgeBases;

    #[ORM\Column]
    #[Assert\Range(min: 1, max: 20)]
    private int $retrievalTopK = 5;

    /** @var list<string> Names of tools from App\Tool\ToolRegistry. */
    #[ORM\Column(type: 'json')]
    private array $tools = [];

    #[ORM\Column]
    #[Assert\Range(min: 0, max: 10)]
    private int $maxToolIterations = 4;

    #[ORM\Column(nullable: true)]
    #[Assert\PositiveOrZero]
    private ?int $monthlyTokenLimit = null;

    /** @var Collection<int, OrgUnit> Units whose members may use the agent. Empty = whole tenant. */
    #[ORM\ManyToMany(targetEntity: OrgUnit::class)]
    #[ORM\JoinTable(name: 'agent_visible_unit')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $visibleUnits;

    /** Marking of the "agent_lifecycle" workflow. */
    #[ORM\Column(length: 20)]
    private string $status = 'draft';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?AgentVersion $activeVersion = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $lastEditedBy = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $submittedBy = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Tenant $tenant, OrgUnit $orgUnit, string $name, string $slug, ?User $owner)
    {
        $this->id = Uuid::v7();
        $this->tenant = $tenant;
        $this->orgUnit = $orgUnit;
        $this->name = $name;
        $this->slug = $slug;
        $this->owner = $owner;
        $this->knowledgeBases = new ArrayCollection();
        $this->visibleUnits = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getTenant(): Tenant
    {
        return $this->tenant;
    }

    public function getOrgUnit(): OrgUnit
    {
        return $this->orgUnit;
    }

    public function setOrgUnit(OrgUnit $orgUnit): void
    {
        $this->orgUnit = $orgUnit;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(?User $owner): void
    {
        $this->owner = $owner;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): void
    {
        $this->slug = $slug;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }

    public function getSystemPrompt(): string
    {
        return $this->systemPrompt;
    }

    public function setSystemPrompt(string $systemPrompt): void
    {
        $this->systemPrompt = $systemPrompt;
    }

    public function getChatModel(): ?LlmModel
    {
        return $this->chatModel;
    }

    public function setChatModel(?LlmModel $chatModel): void
    {
        $this->chatModel = $chatModel;
    }

    public function getTemperature(): ?float
    {
        return $this->temperature;
    }

    public function setTemperature(?float $temperature): void
    {
        $this->temperature = $temperature;
    }

    public function getMaxOutputTokens(): ?int
    {
        return $this->maxOutputTokens;
    }

    public function setMaxOutputTokens(?int $maxOutputTokens): void
    {
        $this->maxOutputTokens = $maxOutputTokens;
    }

    /**
     * @return Collection<int, KnowledgeBase>
     */
    public function getKnowledgeBases(): Collection
    {
        return $this->knowledgeBases;
    }

    public function getRetrievalTopK(): int
    {
        return $this->retrievalTopK;
    }

    public function setRetrievalTopK(int $topK): void
    {
        $this->retrievalTopK = $topK;
    }

    /**
     * @return list<string>
     */
    public function getTools(): array
    {
        return $this->tools;
    }

    /**
     * @param list<string> $tools
     */
    public function setTools(array $tools): void
    {
        $tools = array_values(array_unique($tools));
        sort($tools);
        $this->tools = $tools;
    }

    public function getMaxToolIterations(): int
    {
        return $this->maxToolIterations;
    }

    public function setMaxToolIterations(int $iterations): void
    {
        $this->maxToolIterations = $iterations;
    }

    public function getMonthlyTokenLimit(): ?int
    {
        return $this->monthlyTokenLimit;
    }

    public function setMonthlyTokenLimit(?int $limit): void
    {
        $this->monthlyTokenLimit = $limit;
    }

    /**
     * @return Collection<int, OrgUnit>
     */
    public function getVisibleUnits(): Collection
    {
        return $this->visibleUnits;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function getStatusEnum(): AgentStatus
    {
        return AgentStatus::from($this->status);
    }

    public function getActiveVersion(): ?AgentVersion
    {
        return $this->activeVersion;
    }

    public function setActiveVersion(?AgentVersion $version): void
    {
        $this->activeVersion = $version;
    }

    /** Usable by end users: a published version exists and the agent is not retired. */
    public function isPublished(): bool
    {
        return null !== $this->activeVersion && AgentStatus::Retired->value !== $this->status;
    }

    public function getLastEditedBy(): ?User
    {
        return $this->lastEditedBy;
    }

    public function touch(?User $editor): void
    {
        $this->lastEditedBy = $editor;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getSubmittedBy(): ?User
    {
        return $this->submittedBy;
    }

    public function setSubmittedBy(?User $user): void
    {
        $this->submittedBy = $user;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Immutable representation of the working configuration, stored in AgentVersion.
     *
     * @return array{name: string, description: ?string, systemPrompt: string, chatModelId: ?string, temperature: ?float, maxOutputTokens: ?int, knowledgeBaseIds: list<string>, retrievalTopK: int, tools: list<string>, maxToolIterations: int}
     */
    public function createSnapshot(): array
    {
        $kbIds = array_map(static fn (KnowledgeBase $kb): string => $kb->getId()->toRfc4122(), $this->knowledgeBases->toArray());
        sort($kbIds);

        return [
            'name' => $this->name,
            'description' => $this->description,
            'systemPrompt' => $this->systemPrompt,
            'chatModelId' => $this->chatModel?->getId()->toRfc4122(),
            'temperature' => $this->temperature,
            'maxOutputTokens' => $this->maxOutputTokens,
            'knowledgeBaseIds' => $kbIds,
            'retrievalTopK' => $this->retrievalTopK,
            'tools' => $this->tools,
            'maxToolIterations' => $this->maxToolIterations,
        ];
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
