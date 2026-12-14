<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\DocumentStatus;
use App\Repository\DocumentRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: DocumentRepository::class)]
#[ORM\Table(name: 'knowledge_document')]
#[ORM\Index(name: 'idx_document_kb', columns: ['knowledge_base_id'])]
class Document implements TenantOwnedInterface
{
    public const SOURCE_UPLOAD = 'upload';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_PROPOSAL = 'proposal';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private KnowledgeBase $knowledgeBase;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(length: 20)]
    private string $sourceType;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $originalFilename = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $mimeType = null;

    /** Path relative to the storage directory. Never derived from user input. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $storagePath = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $sha256 = null;

    #[ORM\Column(nullable: true)]
    private ?int $sizeBytes = null;

    /** Text of manually created entries and approved proposals. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $content = null;

    #[ORM\Column(length: 20, enumType: DocumentStatus::class)]
    private DocumentStatus $status = DocumentStatus::Pending;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $errorMessage = null;

    #[ORM\Column]
    private int $chunkCount = 0;

    /** True when the text came from OCR because the PDF had no text layer. */
    #[ORM\Column(nullable: true)]
    private ?bool $ocrUsed = null;

    /**
     * Personal data pre-screening: counts per category (never the values).
     *
     * @var list<array{category: string, count: int}>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $piiFindings = null;

    #[ORM\Column]
    private int $version = 1;

    /** @var Collection<int, OrgUnit> If not empty, only members of these units (or sub-units) may retrieve the document. */
    #[ORM\ManyToMany(targetEntity: OrgUnit::class)]
    #[ORM\JoinTable(name: 'knowledge_document_unit')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $restrictedUnits;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $indexedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $revokedBy = null;

    public function __construct(KnowledgeBase $knowledgeBase, string $title, string $sourceType, ?User $createdBy)
    {
        if (!\in_array($sourceType, [self::SOURCE_UPLOAD, self::SOURCE_MANUAL, self::SOURCE_PROPOSAL], true)) {
            throw new \InvalidArgumentException('Unknown source type.');
        }
        $this->id = Uuid::v7();
        $this->knowledgeBase = $knowledgeBase;
        $this->tenant = $knowledgeBase->getTenant();
        $this->title = mb_substr($title, 0, 255);
        $this->sourceType = $sourceType;
        $this->createdBy = $createdBy;
        $this->restrictedUnits = new ArrayCollection();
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

    public function getKnowledgeBase(): KnowledgeBase
    {
        return $this->knowledgeBase;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): void
    {
        $this->title = mb_substr($title, 0, 255);
    }

    public function getSourceType(): string
    {
        return $this->sourceType;
    }

    public function attachFile(string $originalFilename, string $mimeType, string $storagePath, string $sha256, int $sizeBytes): void
    {
        $this->originalFilename = mb_substr($originalFilename, 0, 255);
        $this->mimeType = $mimeType;
        $this->storagePath = $storagePath;
        $this->sha256 = $sha256;
        $this->sizeBytes = $sizeBytes;
    }

    public function getOriginalFilename(): ?string
    {
        return $this->originalFilename;
    }

    public function getMimeType(): ?string
    {
        return $this->mimeType;
    }

    public function getStoragePath(): ?string
    {
        return $this->storagePath;
    }

    public function getSha256(): ?string
    {
        return $this->sha256;
    }

    public function getSizeBytes(): ?int
    {
        return $this->sizeBytes;
    }

    public function getContent(): ?string
    {
        return $this->content;
    }

    public function setContent(?string $content): void
    {
        $this->content = $content;
    }

    public function getStatus(): DocumentStatus
    {
        return $this->status;
    }

    public function markIndexing(): void
    {
        $this->status = DocumentStatus::Indexing;
        $this->errorMessage = null;
    }

    public function getOcrUsed(): ?bool
    {
        return $this->ocrUsed;
    }

    public function markOcrUsed(): void
    {
        $this->ocrUsed = true;
    }

    /** @return list<array{category: string, count: int}>|null */
    public function getPiiFindings(): ?array
    {
        return $this->piiFindings;
    }

    /** @param list<array{category: string, count: int}> $findings */
    public function setPiiFindings(array $findings): void
    {
        $this->piiFindings = [] === $findings ? null : $findings;
    }

    public function markIndexed(int $chunkCount): void
    {
        $this->status = DocumentStatus::Indexed;
        $this->chunkCount = $chunkCount;
        $this->indexedAt = new \DateTimeImmutable();
        $this->errorMessage = null;
    }

    public function markFailed(string $message): void
    {
        $this->status = DocumentStatus::Failed;
        $this->errorMessage = mb_substr($message, 0, 2000);
    }

    public function markPending(): void
    {
        $this->status = DocumentStatus::Pending;
        $this->errorMessage = null;
    }

    public function revoke(User $by): void
    {
        $this->status = DocumentStatus::Revoked;
        $this->revokedAt = new \DateTimeImmutable();
        $this->revokedBy = $by;
        $this->chunkCount = 0;
    }

    public function restore(): void
    {
        $this->revokedAt = null;
        $this->revokedBy = null;
        $this->status = DocumentStatus::Pending;
        ++$this->version;
    }

    public function isRevoked(): bool
    {
        return DocumentStatus::Revoked === $this->status;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function getChunkCount(): int
    {
        return $this->chunkCount;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function incrementVersion(): void
    {
        ++$this->version;
    }

    /**
     * @return Collection<int, OrgUnit>
     */
    public function getRestrictedUnits(): Collection
    {
        return $this->restrictedUnits;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getIndexedAt(): ?\DateTimeImmutable
    {
        return $this->indexedAt;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function getRevokedBy(): ?User
    {
        return $this->revokedBy;
    }
}
