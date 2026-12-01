<?php

declare(strict_types=1);

namespace App\Enum;

enum OrgUnitType: string
{
    case Location = 'location';
    case Division = 'division';
    case Department = 'department';
    case Team = 'team';

    public function label(): string
    {
        return match ($this) {
            self::Location => 'Standort',
            self::Division => 'Geschäftsbereich',
            self::Department => 'Abteilung',
            self::Team => 'Team',
        };
    }
}
