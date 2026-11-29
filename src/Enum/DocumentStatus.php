<?php

declare(strict_types=1);

namespace App\Enum;

enum DocumentStatus: string
{
    case Pending = 'pending';
    case Indexing = 'indexing';
    case Indexed = 'indexed';
    case Failed = 'failed';
    case Revoked = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Wartet auf Indexierung',
            self::Indexing => 'Wird indexiert',
            self::Indexed => 'Indexiert',
            self::Failed => 'Fehlgeschlagen',
            self::Revoked => 'Widerrufen',
        };
    }
}
