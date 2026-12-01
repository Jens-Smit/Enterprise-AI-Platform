<?php

declare(strict_types=1);

namespace App\Enum;

enum ToolExecutionStatus: string
{
    case Executed = 'executed';
    case Denied = 'denied';
    case Failed = 'failed';
    case PendingApproval = 'pending_approval';

    public function label(): string
    {
        return match ($this) {
            self::Executed => 'Ausgeführt',
            self::Denied => 'Verweigert',
            self::Failed => 'Fehlgeschlagen',
            self::PendingApproval => 'Wartet auf Freigabe',
        };
    }
}
