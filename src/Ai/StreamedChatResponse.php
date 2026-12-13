<?php

declare(strict_types=1);

namespace App\Ai;

use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\TokenUsage\TokenUsageAggregation;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * Lazy view of one streaming model invocation. The HTTP request is only started when the
 * deltas are first iterated; provider failures are translated to {@see LlmException} at
 * that point (never inside the constructor), so callers can build the response cheaply.
 *
 * After the deltas have been consumed exactly once, the aggregated assistant turn,
 * tool calls and token usage are available. Never iterate deltas() twice.
 */
final class StreamedChatResponse
{
    private ?StreamResult $result = null;
    private string $text = '';
    private bool $finished = false;

    /** @var list<ToolCall> */
    private array $toolCalls = [];

    private int $promptTokens = 0;
    private int $completionTokens = 0;

    /**
     * @param \Closure(): StreamResult                          $invoke     starts the provider request and returns the stream
     * @param \Closure(\Throwable): \Throwable                  $mapError   translates provider failures raised while streaming
     */
    public function __construct(private readonly \Closure $invoke, private readonly \Closure $mapError)
    {
    }

    /**
     * Text deltas, in provider order. Non-text deltas (thinking, tool input, usage
     * metadata) are skipped here; they still reach the assistant turn aggregation.
     *
     * @return \Generator<int, string>
     */
    public function deltas(): \Generator
    {
        if ($this->finished) {
            return;
        }
        $result = $this->result ??= ($this->invoke)();

        try {
            foreach ($result->getContent() as $delta) {
                if ($delta instanceof TextDelta) {
                    $this->text .= $delta->getText();
                    yield $delta->getText();
                }
            }
        } catch (\Throwable $e) {
            throw ($this->mapError)($e);
        }

        $this->toolCalls = $result->getAssistantMessage()->getToolCalls();
        $this->promptTokens = 0;
        $this->completionTokens = 0;
        $usage = $result->getMetadata()->get('token_usage');
        $usages = match (true) {
            $usage instanceof TokenUsageAggregation => $usage->getTokenUsages(),
            $usage instanceof TokenUsageInterface => [$usage],
            default => [],
        };
        foreach ($usages as $u) {
            $this->promptTokens += (int) $u->getPromptTokens();
            $this->completionTokens += (int) $u->getCompletionTokens() + (int) $u->getThinkingTokens();
        }
        $this->finished = true;
    }

    /**
     * Aggregated answer text once streaming has finished. Reading it mid-stream drains
     * the remaining deltas; read it only after the delta loop has ended.
     */
    public function text(): string
    {
        return $this->text;
    }

    /**
     * @return list<ToolCall>
     */
    public function toolCalls(): array
    {
        return $this->toolCalls;
    }

    /**
     * @return list<\Symfony\AI\Platform\Message\Content\ContentInterface> parts for the conversation history
     */
    public function contentParts(): array
    {
        return null !== $this->result ? $this->result->getAssistantMessage()->getContent() : [];
    }

    public function isFinished(): bool
    {
        return $this->finished;
    }

    public function promptTokens(): int
    {
        return $this->promptTokens;
    }

    public function completionTokens(): int
    {
        return $this->completionTokens;
    }
}
