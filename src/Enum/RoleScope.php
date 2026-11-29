<?php

declare(strict_types=1);

namespace App\Enum;

enum RoleScope: string
{
    /** Permissions apply to the whole tenant. */
    case Tenant = 'tenant';
    /** Unit-scopable permissions apply only to the holder's own units and their sub-units. */
    case OwnUnits = 'own_units';

    public function label(): string
    {
        return match ($this) {
            self::Tenant => 'Gesamtes Unternehmen',
            self::OwnUnits => 'Nur eigene Organisationseinheiten (inkl. Untereinheiten)',
        };
    }
}
