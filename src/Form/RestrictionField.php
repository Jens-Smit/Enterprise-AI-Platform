<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\OrgUnit;

/**
 * Shared options of the document-level access restriction field.
 */
final class RestrictionField
{
    /**
     * @param list<OrgUnit> $units
     *
     * @return array<string, mixed>
     */
    public static function options(array $units): array
    {
        return [
            'label' => 'Zugriff einschränken auf',
            'class' => OrgUnit::class,
            'choices' => $units,
            'choice_label' => static fn (OrgUnit $u): string => $u->getPath(),
            'multiple' => true,
            'expanded' => true,
            'required' => false,
            'mapped' => false,
            'help' => 'Leer = alle Leser der Wissensdatenbank. Sonst nur Mitglieder der gewählten Einheiten (inkl. Unterheiten) – das gilt auch für Antworten der Agenten.',
        ];
    }
}
