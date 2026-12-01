<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ConversationRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Conversations are private to their owner. Administrative access requires the
 * conversation.inspect permission, a written reason and is audit-logged.
 */
#[ORM\Entity(repositoryClass: ConversationRepository::class)]
#[ORM\Table(name: 'conversation')]
#[ORM\Index(name: 'idx_conversation_user', columns: ['user_id', 'updated_at'])]
class Conversation implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Agent $agent;

    /** Null for test conversations against the working draft. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?AgentVersion $agentVersion;

    #[ORM\Column]
    private bool $test;

    #[ORM\Column(length: 200)]
    private string $title = 'Neues Gespräch';

    /** @var Collection<int, ChatMessage> */
    #[ORM\OneToMany(targetEntity: ChatMessage::class, mappedBy: 'conversation', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['createdAt' => \SortDirection::Ascending, 'sequence' => \SortDirection::Ascending])]
    private Collection $messages;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(User $user, Agent $agent, ?AgentVersion $agentVersion, bool $test)
    {
        if (!$user->belongsTo($agent->getTenant())) {
            throw new \DomainException('User and agent belong to different tenants.');
        }
        if (!$test && null === $agentVersion) {
            throw new \DomainException('Production conversations require a published agent version.');
        }
        $this->id = Uuid::v7();
        $this->tenant = $agent->getTenant();
        $this->user = $user;
        $this->agent = $agent;
        $this->agentVersion = $agentVersion;
        $this->test = $test;
        $this->messages = new ArrayCollection();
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

    public function getUser(): User
    {
        return $this->user;
    }

    public function getAgent(): Agent
    {
        return $this->agent;
    }

    public function getAgentVersion(): ?AgentVersion
    {
        return $this->agentVersion;
    }

    public function isTest(): bool
    {
        return $this->test;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): void
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
        $this->title = '' === $title ? 'Neues Gespräch' : mb_substr($title, 0, 200);
    }

    /**
     * @return Collection<int, ChatMessage>
     */
    public function getMessages(): Collection
    {
        return $this->messages;
    }

    public function addMessage(ChatMessage $message): void
    {
        $this->messages->add($message);
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function nextSequence(): int
    {
        return $this->messages->count() + 1;
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user->getId()->equals($user->getId());
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
