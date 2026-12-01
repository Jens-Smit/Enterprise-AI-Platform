<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\DataCategory;
use App\Enum\ReviewStatus;
use App\Repository\KnowledgeProposalRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Human-in-the-loop: AI or users may propose knowledge, but only a reviewer can
 * turn a proposal into an indexed document.
 */
#[ORM\Entity(repositoryClass: KnowledgeProposalRepository::class)]
#[ORM\Table(name: 'knowledge_proposal')]
class KnowledgeProposal implements TenantOwnedInterface
{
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

    #[ORM\Column(type: 'text')]
    private string $content;

    #[ORM\Column(length: 20, enumType: DataCategory::class)]
    private DataCategory $dataCategory;

    /** Free text describing where the proposal came from (conversation, document, research). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $origin;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $proposedBy;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Agent $proposedViaAgent;

    #[ORM\Column(length: 20, enumType: ReviewStatus::class)]
    private ReviewStatus $status = ReviewStatus::Pending;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $reviewer = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $reviewedAt = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $reviewComment = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Document $resultingDocument = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(KnowledgeBase $knowledgeBase, string $title, string $content, DataCategory $category, ?User $proposedBy, ?Agent $viaAgent, ?string $origin)
    {
        $this->id = Uuid::v7();
        $this->knowledgeBase = $knowledgeBase;
        $this->tenant = $knowledgeBase->getTenant();
        $this->title = mb_substr($title, 0, 255);
        $this->content = $content;
        $this->dataCategory = $category;
        $this->proposedBy = $proposedBy;
        $this->proposedViaAgent = $viaAgent;
        $this->origin = null === $origin ? null : mb_substr($origin, 0, 255);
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

    public function getContent(): string
    {
        return $this->content;
    }

    public function setContent(string $content): void
    {
        $this->assertPending();
        $this->content = $content;
    }

    public function getDataCategory(): DataCategory
    {
        return $this->dataCategory;
    }

    public function getOrigin(): ?string
    {
        return $this->origin;
    }

    public function getProposedBy(): ?User
    {
        return $this->proposedBy;
    }

    public function getProposedViaAgent(): ?Agent
    {
        return $this->proposedViaAgent;
    }

    public function getStatus(): ReviewStatus
    {
        return $this->status;
    }

    public function approve(User $reviewer, Document $document, ?string $comment): void
    {
        $this->assertPending();
        $this->status = ReviewStatus::Approved;
        $this->reviewer = $reviewer;
        $this->reviewedAt = new \DateTimeImmutable();
        $this->reviewComment = $comment;
        $this->resultingDocument = $document;
    }

    public function reject(User $reviewer, ?string $comment): void
    {
        $this->assertPending();
        $this->status = ReviewStatus::Rejected;
        $this->reviewer = $reviewer;
        $this->reviewedAt = new \DateTimeImmutable();
        $this->reviewComment = $comment;
    }

    public function getReviewer(): ?User
    {
        return $this->reviewer;
    }

    public function getReviewedAt(): ?\DateTimeImmutable
    {
        return $this->reviewedAt;
    }

    public function getReviewComment(): ?string
    {
        return $this->reviewComment;
    }

    public function getResultingDocument(): ?Document
    {
        return $this->resultingDocument;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    private function assertPending(): void
    {
        if (ReviewStatus::Pending !== $this->status) {
            throw new \DomainException('The proposal has already been reviewed.');
        }
    }
}
