<?php

declare(strict_types=1);

namespace App\Enum;

enum ApprovalStatus: string
{
    case Pending = 'pending';
    case Rejected = 'rejected';
    case Executed = 'executed';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Wartet auf Freigabe',
            self::Rejected => 'Abgelehnt',
            self::Executed => 'Freigegeben und ausgeführt',
            self::Failed => 'Freigegeben, Ausführung fehlgeschlagen',
        };
    }
}
