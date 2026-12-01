<?php

declare(strict_types=1);

namespace App\Ai;

use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\ToolCall;

final class ChatResponse
{
    /**
     * @param list<ToolCall>        $toolCalls
     * @param list<ResultInterface> $rawParts  parts to replay as assistant message when answering tool calls
     */
    public function __construct(
        public readonly string $text,
        public readonly array $toolCalls,
        public readonly int $promptTokens,
        public readonly int $completionTokens,
        public readonly array $rawParts = [],
    ) {
    }

    public function hasToolCalls(): bool
    {
        return [] !== $this->toolCalls;
    }
}
