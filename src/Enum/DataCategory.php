<?php

declare(strict_types=1);

namespace App\Enum;

enum DataCategory: string
{
    case General = 'general';
    case Technical = 'technical';
    case Business = 'business';
    case Personal = 'personal';
    case Confidential = 'confidential';

    public function label(): string
    {
        return match ($this) {
            self::General => 'Allgemein',
            self::Technical => 'Technisch',
            self::Business => 'Geschäftlich / intern',
            self::Personal => 'Personenbezogen',
            self::Confidential => 'Vertraulich',
        };
    }

    /** Personal and confidential data may only be processed by providers cleared for personal data. */
    public function isSensitive(): bool
    {
        return self::Personal === $this || self::Confidential === $this;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
