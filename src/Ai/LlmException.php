<?php

declare(strict_types=1);

namespace App\Ai;

/**
 * Provider error with a message that is safe to show to end users (no secrets, no
 * internal endpoints). The optional technical detail is already redacted and meant
 * for administrators only (connection test, logs).
 */
final class LlmException extends \RuntimeException
{
    public function __construct(
        string $message,
        private readonly bool $retryable = false,
        ?\Throwable $previous = null,
        private readonly ?string $technicalDetail = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getTechnicalDetail(): ?string
    {
        return $this->technicalDetail;
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
