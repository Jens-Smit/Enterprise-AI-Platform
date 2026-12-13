<?php

declare(strict_types=1);

namespace App\Chat;

use App\Agent\AgentRunner;
use App\Agent\AgentRuntimeResolver;
use App\Ai\LlmException;
use App\Audit\AuditActor;
use App\Audit\AuditLogger;
use App\Entity\Agent;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\MessageRole;
use App\Metrics\MetricsRegistry;
use App\Service\BudgetExceededException;
use App\Service\BudgetGuard;
use App\Service\UsageRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageInterface;

class ChatService
{
    private const HISTORY_MESSAGES = 20;
    public const MAX_INPUT_CHARS = 16000;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AgentRuntimeResolver $resolver,
        private readonly AgentRunner $runner,
        private readonly BudgetGuard $budget,
        private readonly UsageRecorder $usage,
        private readonly AuditLogger $audit,
        private readonly MetricsRegistry $metrics,
    ) {
    }

    public function start(User $user, Agent $agent, bool $test): Conversation
    {
        $conversation = new Conversation($user, $agent, $test ? null : $agent->getActiveVersion(), $test);
        $this->em->persist($conversation);
        $this->em->flush();

        return $conversation;
    }

    /**
     * Processes a user message and returns the stored assistant (or error notice) message.
     */
    public function send(Conversation $conversation, User $user, string $text): ChatMessage
    {
        $stream = $this->sendStream($conversation, $user, $text);
        foreach ($stream as $_) {
        }

        return $stream->getReturn();
    }

    /**
     * Streams the assistant answer while it is being generated. Yields the same event
     * arrays as {@see AgentRunner::runStream()} ('delta' and 'tool'); the generator
     * returns the persisted {@see ChatMessage} (assistant answer or error notice).
     * The user message is persisted before the first event, so a lost connection still
     * leaves a consistent conversation; the answer is only persisted when complete.
     *
     * @return \Generator<int, array<string, mixed>, null, ChatMessage>
     */
    public function sendStream(Conversation $conversation, User $user, string $text): \Generator
    {
        if (!$conversation->isOwnedBy($user)) {
            throw new \DomainException('Only the owner can write into a conversation.');
        }
        $text = trim($text);
        if ('' === $text || mb_strlen($text) > self::MAX_INPUT_CHARS) {
            throw new \InvalidArgumentException(\sprintf('Die Nachricht muss zwischen 1 und %d Zeichen lang sein.', self::MAX_INPUT_CHARS));
        }
        $agent = $conversation->getAgent();
        if (!$conversation->isTest() && !$agent->isPublished()) {
            throw new \DomainException('Dieser Agent ist nicht mehr freigegeben.');
        }

        $history = $this->history($conversation);
        $userMessage = new ChatMessage($conversation, MessageRole::User, $text);
        if (1 === $userMessage->getSequence()) {
            $conversation->setTitle(mb_substr($text, 0, 80));
        }
        $this->em->persist($userMessage);
        $this->em->flush();

        try {
            $this->budget->assertWithinBudget($user, $agent);
            $runtime = $this->resolver->forConversation($conversation);
            $resultStream = $this->runner->runStream($runtime, $user, $history, $text, $conversation);
            foreach ($resultStream as $event) {
                yield $event;
            }
            $result = $resultStream->getReturn();
        } catch (LlmException|BudgetExceededException $e) {
            $notice = new ChatMessage($conversation, MessageRole::Notice, $e->getMessage());
            $this->em->persist($notice);
            $this->em->flush();
            $this->metrics->increment('chat_messages_total', ['role' => 'notice']);

            return $notice;
        }

        $answer = new ChatMessage($conversation, MessageRole::Assistant, $result->text);
        $answer->setSources(array_map(static fn ($c): array => [
            'documentId' => $c->documentId,
            'title' => $c->documentTitle,
            'knowledgeBase' => $c->knowledgeBaseName,
            'excerpt' => mb_substr($c->content, 0, 300),
        ], $result->sources));
        $answer->setToolActivity($result->toolActivity);
        $answer->setTokenUsage($result->promptTokens, $result->completionTokens);
        $this->em->persist($answer);
        $this->em->flush();

        $this->usage->record($conversation->getTenant(), $user, $agent, $runtime->model, 'chat', $result->promptTokens, $result->completionTokens);
        $this->metrics->increment('chat_messages_total', ['role' => 'assistant']);

        return $answer;
    }

    public function delete(Conversation $conversation, User $user): void
    {
        if (!$conversation->isOwnedBy($user)) {
            throw new \DomainException('Only the owner can delete a conversation.');
        }
        $id = $conversation->getId()->toRfc4122();
        $this->em->remove($conversation);
        $this->em->flush();
        $this->audit->log('conversation.delete', resourceType: 'conversation', resourceId: $id, tenant: $conversation->getTenant(), actor: AuditActor::user($user));
    }

    /**
     * @return list<MessageInterface>
     */
    private function history(Conversation $conversation): array
    {
        $relevant = array_values(array_filter(
            $conversation->getMessages()->toArray(),
            static fn (ChatMessage $m): bool => MessageRole::Notice !== $m->getRole(),
        ));
        $relevant = \array_slice($relevant, -self::HISTORY_MESSAGES);

        return array_map(
            static fn (ChatMessage $m): MessageInterface => MessageRole::User === $m->getRole() ? Message::ofUser($m->getContent()) : Message::ofAssistant($m->getContent()),
            $relevant,
        );
    }
}
