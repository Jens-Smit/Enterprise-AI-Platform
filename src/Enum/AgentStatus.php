<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Places of the "agent_lifecycle" workflow (config/packages/workflow.yaml).
 */
enum AgentStatus: string
{
    case Draft = 'draft';
    case Testing = 'testing';
    case Review = 'review';
    case Active = 'active';
    case Retired = 'retired';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Entwurf',
            self::Testing => 'Test',
            self::Review => 'Review',
            self::Active => 'Aktiv',
            self::Retired => 'Zurückgezogen',
        };
    }
}
