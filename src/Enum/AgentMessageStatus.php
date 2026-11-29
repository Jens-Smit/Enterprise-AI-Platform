<?php

declare(strict_types=1);

namespace App\Enum;

enum AgentMessageStatus: string
{
    case Delivered = 'delivered';
    case PendingApproval = 'pending_approval';
    case Denied = 'denied';
    case Rejected = 'rejected';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Delivered => 'Zugestellt',
            self::PendingApproval => 'Wartet auf Freigabe',
            self::Denied => 'Durch Regel verweigert',
            self::Rejected => 'Freigabe abgelehnt',
            self::Failed => 'Fehlgeschlagen',
        };
    }
}
