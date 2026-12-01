<?php

declare(strict_types=1);

namespace App\Tool;

use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\Component\Clock\ClockInterface;

/**
 * @phpstan-import-type JsonSchema from Factory
 */
final class CurrentDateTimeTool implements ToolInterface
{
    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function getName(): string
    {
        return 'current_datetime';
    }

    public function getLabel(): string
    {
        return 'Aktuelles Datum und Uhrzeit';
    }

    public function getDescription(): string
    {
        return 'Liefert das aktuelle Datum, die Uhrzeit und den Wochentag in der Zeitzone des Unternehmens.';
    }

    /**
     * @return JsonSchema|null
     */
    public function getParameters(): ?array
    {
        return null;
    }

    public function hasExternalEffect(): bool
    {
        return false;
    }

    public function execute(ToolContext $context, array $arguments): ToolResult
    {
        $tz = new \DateTimeZone($context->user->requireTenant()->getTimezone());
        $now = $this->clock->now()->setTimezone($tz);
        $days = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];

        return new ToolResult(\sprintf('%s, %s (Zeitzone %s, ISO 8601: %s, Kalenderwoche %s)', $days[(int) $now->format('w')], $now->format('d.m.Y H:i'), $tz->getName(), $now->format(\DATE_ATOM), $now->format('W')), summary: $now->format('d.m.Y H:i'));
    }
}
