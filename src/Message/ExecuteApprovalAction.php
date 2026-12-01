<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Executes the external action of an approved request (transactional outbox, P0.4).
 * The message is dispatched only after the decision and its job row are committed.
 */
final class ExecuteApprovalAction
{
    public function __construct(
        public readonly string $approvalId,
    ) {
    }
}
