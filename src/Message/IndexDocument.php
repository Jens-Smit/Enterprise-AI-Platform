<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Asynchronous indexing job. Carries the tenant explicitly so that the handler can
 * verify the tenant context instead of trusting the document id alone.
 */
final class IndexDocument
{
    public function __construct(
        public readonly string $documentId,
        public readonly string $tenantId,
    ) {
    }
}
