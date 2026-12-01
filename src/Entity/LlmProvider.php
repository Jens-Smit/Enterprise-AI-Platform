<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\DataCategory;
use App\Enum\ProviderType;
use App\Repository\LlmProviderRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[UniqueEntity(fields: ['tenant', 'name'], message: 'Ein Provider mit diesem Namen existiert bereits.', errorPath: 'name')]
#[ORM\Entity(repositoryClass: LlmProviderRepository::class)]
#[ORM\Table(name: 'llm_provider')]
#[ORM\UniqueConstraint(name: 'uniq_provider_name', columns: ['tenant_id', 'name'])]
class LlmProvider implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\Column(length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $name;

    #[ORM\Column(length: 30, enumType: ProviderType::class)]
    private ProviderType $type;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Url(requireTld: false)]
    #[Assert\Length(max: 255)]
    private ?string $baseUrl = null;

    /** API key encrypted with App\Security\Crypto\SecretBox. Never rendered or logged. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $apiKeyEncrypted = null;

    /** Last four characters of the key for recognition in the UI. */
    #[ORM\Column(length: 8, nullable: true)]
    private ?string $apiKeyHint = null;

    #[ORM\Column]
    private bool $enabled = true;

    /** Documented provider approval: may personal data be sent to this provider? */
    #[ORM\Column]
    private bool $allowPersonalData = false;

    #[ORM\Column(length: 120, nullable: true)]
    #[Assert\Length(max: 120)]
    private ?string $dataRegion = null;

    /** Contract / DPA / retention / training terms as checked by the company. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $contractNotes = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $approvedBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $approvedAt = null;

    /** @var Collection<int, OrgUnit> Empty = available for the whole tenant. */
    #[ORM\ManyToMany(targetEntity: OrgUnit::class)]
    #[ORM\JoinTable(name: 'llm_provider_unit')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $allowedUnits;

    #[ORM\Column]
    #[Assert\Range(min: 5, max: 600)]
    private int $timeoutSeconds = 90;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Tenant $tenant, string $name, ProviderType $type)
    {
        $this->id = Uuid::v7();
        $this->tenant = $tenant;
        $this->name = $name;
        $this->type = $type;
        $this->allowedUnits = new ArrayCollection();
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

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getType(): ProviderType
    {
        return $this->type;
    }

    public function setType(ProviderType $type): void
    {
        $this->type = $type;
    }

    public function getBaseUrl(): ?string
    {
        return $this->baseUrl;
    }

    public function setBaseUrl(?string $baseUrl): void
    {
        $this->baseUrl = null === $baseUrl || '' === trim($baseUrl) ? null : rtrim(trim($baseUrl), '/');
    }

    public function getApiKeyEncrypted(): ?string
    {
        return $this->apiKeyEncrypted;
    }

    public function setEncryptedApiKey(?string $encrypted, ?string $hint): void
    {
        $this->apiKeyEncrypted = $encrypted;
        $this->apiKeyHint = $hint;
    }

    public function hasApiKey(): bool
    {
        return null !== $this->apiKeyEncrypted;
    }

    public function getApiKeyHint(): ?string
    {
        return $this->apiKeyHint;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    public function isAllowPersonalData(): bool
    {
        return $this->allowPersonalData;
    }

    public function mayProcess(DataCategory $category): bool
    {
        return !$category->isSensitive() || $this->allowPersonalData;
    }

    public function setAllowPersonalData(bool $allow): void
    {
        $this->allowPersonalData = $allow;
    }

    public function getDataRegion(): ?string
    {
        return $this->dataRegion;
    }

    public function setDataRegion(?string $region): void
    {
        $this->dataRegion = $region;
    }

    public function getContractNotes(): ?string
    {
        return $this->contractNotes;
    }

    public function setContractNotes(?string $notes): void
    {
        $this->contractNotes = $notes;
    }

    public function getApprovedBy(): ?User
    {
        return $this->approvedBy;
    }

    public function getApprovedAt(): ?\DateTimeImmutable
    {
        return $this->approvedAt;
    }

    public function approve(User $by): void
    {
        $this->approvedBy = $by;
        $this->approvedAt = new \DateTimeImmutable();
    }

    public function revokeApproval(): void
    {
        $this->approvedBy = null;
        $this->approvedAt = null;
    }

    public function isApproved(): bool
    {
        return null !== $this->approvedAt;
    }

    /**
     * @return Collection<int, OrgUnit>
     */
    public function getAllowedUnits(): Collection
    {
        return $this->allowedUnits;
    }

    public function getTimeoutSeconds(): int
    {
        return $this->timeoutSeconds;
    }

    public function setTimeoutSeconds(int $seconds): void
    {
        $this->timeoutSeconds = $seconds;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function __toString(): string
    {
        return $this->name.' ('.$this->type->label().')';
    }
}
