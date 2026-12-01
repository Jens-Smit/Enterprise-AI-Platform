<?php

declare(strict_types=1);

namespace App\Tool;

use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A capability an agent may use. Tools are privileged interfaces: every call is
 * validated against the declared schema and authorized server-side by ToolExecutor,
 * independent of what the language model requests.
 *
 * @phpstan-import-type JsonSchema from Factory
 */
#[AutoconfigureTag('app.tool')]
interface ToolInterface
{
    /** Stable identifier used in agent configurations and by the model. */
    public function getName(): string;

    public function getLabel(): string;

    /** Description for the model. */
    public function getDescription(): string;

    /**
     * JSON schema (object) describing the arguments, or null for tools without arguments.
     *
     * @return JsonSchema|null
     */
    public function getParameters(): ?array;

    /** Whether the tool can trigger external side effects (shown in the agent builder). */
    public function hasExternalEffect(): bool;

    /**
     * @param array<string, mixed> $arguments already validated against getParameters()
     */
    public function execute(ToolContext $context, array $arguments): ToolResult;
}
