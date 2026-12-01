<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Lifecycle of the outbox job that executes an approved external action exactly once:
 * pending → processing → executed | failed. Transitions out of "pending" are guarded
 * by a conditional database update so that only one worker can claim a job.
 */
enum ApprovalJobStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Executed = 'executed';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Wartet auf Ausführung',
            self::Processing => 'Wird ausgeführt',
            self::Executed => 'Ausgeführt',
            self::Failed => 'Ausführung fehlgeschlagen',
        };
    }
}
