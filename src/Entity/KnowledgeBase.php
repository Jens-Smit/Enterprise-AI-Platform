<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\DataCategory;
use App\Repository\KnowledgeBaseRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Read access: scopeUnit null = every tenant member; otherwise members of scopeUnit
 * (or its sub-units) and members of readerUnits (or their sub-units).
 * Documents may further restrict access (Document::$restrictedUnits).
 */
#[ORM\Entity(repositoryClass: KnowledgeBaseRepository::class)]
#[ORM\Table(name: 'knowledge_base')]
class KnowledgeBase implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?OrgUnit $scopeUnit;

    /** @var Collection<int, OrgUnit> */
    #[ORM\ManyToMany(targetEntity: OrgUnit::class)]
    #[ORM\JoinTable(name: 'knowledge_base_reader_unit')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $readerUnits;

    #[ORM\Column(length: 160)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 160)]
    private string $name;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    /** Null = full text search only. Changing it requires re-indexing. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LlmModel $embeddingModel = null;

    /** Highest data category of the content; sensitive categories restrict which providers may see it. */
    #[ORM\Column(length: 20, enumType: DataCategory::class, options: ['default' => 'general'])]
    private DataCategory $dataCategory = DataCategory::General;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Tenant $tenant, string $name, ?OrgUnit $scopeUnit)
    {
        $this->id = Uuid::v7();
        $this->tenant = $tenant;
        $this->name = $name;
        $this->scopeUnit = $scopeUnit;
        $this->readerUnits = new ArrayCollection();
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

    public function getScopeUnit(): ?OrgUnit
    {
        return $this->scopeUnit;
    }

    public function setScopeUnit(?OrgUnit $unit): void
    {
        $this->scopeUnit = $unit;
    }

    /**
     * @return Collection<int, OrgUnit>
     */
    public function getReaderUnits(): Collection
    {
        return $this->readerUnits;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }

    public function getEmbeddingModel(): ?LlmModel
    {
        return $this->embeddingModel;
    }

    public function setEmbeddingModel(?LlmModel $model): void
    {
        $this->embeddingModel = $model;
    }

    public function getDataCategory(): DataCategory
    {
        return $this->dataCategory;
    }

    public function setDataCategory(DataCategory $category): void
    {
        $this->dataCategory = $category;
    }

    #[Assert\Callback]
    public function validateDataFlow(ExecutionContextInterface $context): void
    {
        if (null !== $this->embeddingModel && !$this->embeddingModel->getProvider()->mayProcess($this->dataCategory)) {
            $context->buildViolation(\sprintf('Der Provider "%s" ist nicht für personenbezogene oder vertrauliche Daten freigegeben und darf diese Inhalte nicht indizieren.', $this->embeddingModel->getProvider()->getName()))
                ->atPath('embeddingModel')
                ->addViolation();
        }
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
