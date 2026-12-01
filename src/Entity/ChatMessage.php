<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\MessageRole;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'chat_message')]
#[ORM\Index(name: 'idx_message_conversation', columns: ['conversation_id', 'created_at'])]
class ChatMessage
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'messages')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Conversation $conversation;

    #[ORM\Column]
    private int $sequence;

    #[ORM\Column(length: 20, enumType: MessageRole::class)]
    private MessageRole $role;

    #[ORM\Column(type: 'text')]
    private string $content;

    /** @var list<array{documentId: string, title: string, knowledgeBase: string, excerpt: string}> */
    #[ORM\Column(type: 'json')]
    private array $sources = [];

    /** @var list<array{tool: string, status: string, summary: string}> */
    #[ORM\Column(type: 'json')]
    private array $toolActivity = [];

    #[ORM\Column(nullable: true)]
    private ?int $promptTokens = null;

    #[ORM\Column(nullable: true)]
    private ?int $completionTokens = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Conversation $conversation, MessageRole $role, string $content)
    {
        $this->id = Uuid::v7();
        $this->conversation = $conversation;
        $this->sequence = $conversation->nextSequence();
        $this->role = $role;
        $this->content = $content;
        $this->createdAt = new \DateTimeImmutable();
        $conversation->addMessage($this);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getConversation(): Conversation
    {
        return $this->conversation;
    }

    public function getSequence(): int
    {
        return $this->sequence;
    }

    public function getRole(): MessageRole
    {
        return $this->role;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    /**
     * @return list<array{documentId: string, title: string, knowledgeBase: string, excerpt: string}>
     */
    public function getSources(): array
    {
        return $this->sources;
    }

    /**
     * @param list<array{documentId: string, title: string, knowledgeBase: string, excerpt: string}> $sources
     */
    public function setSources(array $sources): void
    {
        $this->sources = $sources;
    }

    /**
     * @return list<array{tool: string, status: string, summary: string}>
     */
    public function getToolActivity(): array
    {
        return $this->toolActivity;
    }

    /**
     * @param list<array{tool: string, status: string, summary: string}> $activity
     */
    public function setToolActivity(array $activity): void
    {
        $this->toolActivity = $activity;
    }

    public function setTokenUsage(?int $prompt, ?int $completion): void
    {
        $this->promptTokens = $prompt;
        $this->completionTokens = $completion;
    }

    public function getPromptTokens(): ?int
    {
        return $this->promptTokens;
    }

    public function getCompletionTokens(): ?int
    {
        return $this->completionTokens;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
