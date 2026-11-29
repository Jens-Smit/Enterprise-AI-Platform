<?php

declare(strict_types=1);

namespace App\Tool;

use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class ToolRegistry
{
    /** @var array<string, ToolInterface> */
    private array $tools = [];

    /**
     * @param iterable<ToolInterface> $tools
     */
    public function __construct(iterable $tools, private readonly ArgumentValidator $validator)
    {
        foreach ($tools as $tool) {
            if (!preg_match('/^[a-z][a-z0-9_]{2,63}$/', $tool->getName())) {
                throw new \LogicException(\sprintf('Invalid tool name "%s".', $tool->getName()));
            }
            if (isset($this->tools[$tool->getName()])) {
                throw new \LogicException(\sprintf('Duplicate tool "%s".', $tool->getName()));
            }
            // Schemas are validated at registration (P1.3): unsupported JSON-schema
            // constructs must fail loudly, never weaken the runtime validation silently.
            $this->validator->assertSchema($tool->getParameters() ?? ['type' => 'object', 'properties' => [], 'additionalProperties' => false]);
            $this->tools[$tool->getName()] = $tool;
        }
        ksort($this->tools);
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    public function get(string $name): ?ToolInterface
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * @return array<string, ToolInterface>
     */
    public function all(): array
    {
        return $this->tools;
    }

    /**
     * Symfony AI tool definitions for the given names (unknown names are skipped).
     *
     * @param list<string> $names
     *
     * @return list<Tool>
     */
    public function definitions(array $names): array
    {
        $definitions = [];
        foreach ($names as $name) {
            $tool = $this->tools[$name] ?? null;
            if (null === $tool) {
                continue;
            }
            $definitions[] = new Tool(new ExecutionReference($tool::class, 'execute'), $tool->getName(), $tool->getDescription(), $tool->getParameters());
        }

        return $definitions;
    }
}
