<?php

declare(strict_types=1);

namespace App\Enum;

enum AuditOutcome: string
{
    case Success = 'success';
    case Denied = 'denied';
    case Failure = 'failure';

    public function label(): string
    {
        return match ($this) {
            self::Success => 'Erfolgreich',
            self::Denied => 'Verweigert',
            self::Failure => 'Fehlgeschlagen',
        };
    }
}
