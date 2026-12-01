<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\DataCategory;
use App\Repository\CommunicationRuleRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Explicit permission for an agent (or all agents of a unit) to ask a target agent.
 * Without a matching, enabled and unexpired rule, agent-to-agent communication is denied.
 */
#[ORM\Entity(repositoryClass: CommunicationRuleRepository::class)]
#[ORM\Table(name: 'communication_rule')]
class CommunicationRule implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    /** Either a concrete source agent or a source unit (all agents owned by it or its sub-units). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Agent $sourceAgent = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?OrgUnit $sourceUnit = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Agent $targetAgent;

    #[ORM\Column(type: 'text')]
    #[Assert\NotBlank]
    #[Assert\Length(max: 1000)]
    private string $purpose;

    /** @var list<string> DataCategory values */
    #[ORM\Column(type: 'json')]
    private array $allowedCategories = [];

    #[ORM\Column]
    private bool $requiresApproval = true;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $validUntil = null;

    #[ORM\Column]
    private bool $enabled = true;

    /** true = request and answer text are retained in the communication log; false = metadata only. */
    #[ORM\Column]
    private bool $logContent = false;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Tenant $tenant, Agent $targetAgent, string $purpose, ?User $createdBy)
    {
        $this->id = Uuid::v7();
        $this->tenant = $tenant;
        $this->targetAgent = $targetAgent;
        $this->purpose = $purpose;
        $this->createdBy = $createdBy;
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

    public function getSourceAgent(): ?Agent
    {
        return $this->sourceAgent;
    }

    public function setSourceAgent(?Agent $agent): void
    {
        $this->sourceAgent = $agent;
    }

    public function getSourceUnit(): ?OrgUnit
    {
        return $this->sourceUnit;
    }

    public function setSourceUnit(?OrgUnit $unit): void
    {
        $this->sourceUnit = $unit;
    }

    public function getTargetAgent(): Agent
    {
        return $this->targetAgent;
    }

    public function setTargetAgent(Agent $agent): void
    {
        $this->targetAgent = $agent;
    }

    public function getPurpose(): string
    {
        return $this->purpose;
    }

    public function setPurpose(string $purpose): void
    {
        $this->purpose = $purpose;
    }

    /**
     * @return list<DataCategory>
     */
    public function getAllowedCategories(): array
    {
        return array_values(array_filter(array_map(static fn (string $c): ?DataCategory => DataCategory::tryFrom($c), $this->allowedCategories)));
    }

    /**
     * @param iterable<DataCategory> $categories
     */
    public function setAllowedCategories(iterable $categories): void
    {
        $values = [];
        foreach ($categories as $category) {
            $values[] = $category->value;
        }
        $this->allowedCategories = array_values(array_unique($values));
    }

    public function allowsCategory(DataCategory $category): bool
    {
        return \in_array($category->value, $this->allowedCategories, true);
    }

    public function isRequiresApproval(): bool
    {
        return $this->requiresApproval;
    }

    public function setRequiresApproval(bool $requires): void
    {
        $this->requiresApproval = $requires;
    }

    public function getValidUntil(): ?\DateTimeImmutable
    {
        return $this->validUntil;
    }

    public function setValidUntil(?\DateTimeImmutable $validUntil): void
    {
        $this->validUntil = $validUntil;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    public function isLogContent(): bool
    {
        return $this->logContent;
    }

    public function setLogContent(bool $logContent): void
    {
        $this->logContent = $logContent;
    }

    public function isEffective(\DateTimeInterface $now): bool
    {
        return $this->enabled && (null === $this->validUntil || $this->validUntil > $now);
    }

    /** Does this rule cover the given source agent? */
    public function coversSource(Agent $source): bool
    {
        if (null !== $this->sourceAgent) {
            return $this->sourceAgent->getId()->equals($source->getId());
        }
        if (null !== $this->sourceUnit) {
            foreach ($source->getOrgUnit()->getAncestorsOrSelf() as $unit) {
                if ($unit->getId()->equals($this->sourceUnit->getId())) {
                    return true;
                }
            }
        }

        return false;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function describeSource(): string
    {
        return null !== $this->sourceAgent ? 'Agent: '.$this->sourceAgent->getName() : 'Einheit: '.($this->sourceUnit?->getPath() ?? '–');
    }
}
