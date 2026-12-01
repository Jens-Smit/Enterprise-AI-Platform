<?php

declare(strict_types=1);

namespace App\Enum;

enum ApprovalStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Executed = 'executed';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Wartet auf Freigabe',
            self::Approved => 'Freigegeben, Ausführung läuft',
            self::Rejected => 'Abgelehnt',
            self::Cancelled => 'Zurückgezogen',
            self::Executed => 'Freigegeben und ausgeführt',
            self::Failed => 'Freigegeben, Ausführung fehlgeschlagen',
        };
    }
}
