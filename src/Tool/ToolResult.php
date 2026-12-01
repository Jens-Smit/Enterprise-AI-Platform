<?php

declare(strict_types=1);

namespace App\Tool;

use App\Enum\ToolExecutionStatus;
use App\Knowledge\RetrievedChunk;

final class ToolResult
{
    /**
     * @param list<RetrievedChunk> $sources
     */
    public function __construct(
        public readonly string $content,
        public readonly ToolExecutionStatus $status = ToolExecutionStatus::Executed,
        public readonly ?string $summary = null,
        public readonly array $sources = [],
    ) {
    }

    public static function denied(string $reason): self
    {
        return new self('Verweigert: '.$reason, ToolExecutionStatus::Denied, $reason);
    }

    public static function failed(string $reason): self
    {
        return new self('Fehler: '.$reason, ToolExecutionStatus::Failed, $reason);
    }
}
