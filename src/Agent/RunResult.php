<?php

declare(strict_types=1);

namespace App\Agent;

use App\Knowledge\RetrievedChunk;

final class RunResult
{
    /**
     * @param list<RetrievedChunk>                                       $sources
     * @param list<array{tool: string, status: string, summary: string}> $toolActivity
     */
    public function __construct(
        public readonly string $text,
        public readonly array $sources,
        public readonly array $toolActivity,
        public readonly int $promptTokens,
        public readonly int $completionTokens,
        public readonly string $executionId = '',
        public readonly int $durationMs = 0,
    ) {
    }
}
