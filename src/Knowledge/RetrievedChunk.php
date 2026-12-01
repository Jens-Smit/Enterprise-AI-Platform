<?php

declare(strict_types=1);

namespace App\Knowledge;

final class RetrievedChunk
{
    public function __construct(
        public readonly string $chunkId,
        public readonly string $documentId,
        public readonly string $documentTitle,
        public readonly string $knowledgeBaseId,
        public readonly string $knowledgeBaseName,
        public readonly string $content,
        public readonly float $score,
    ) {
    }
}
