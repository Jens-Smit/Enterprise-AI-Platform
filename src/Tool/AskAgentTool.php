<?php

declare(strict_types=1);

namespace App\Tool;

use App\Communication\AgentCommunicationMediator;
use App\Enum\DataCategory;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * @phpstan-import-type JsonSchema from Factory
 */
final class AskAgentTool implements ToolInterface
{
    /**
     * The mediator is resolved lazily: it depends on the agent runner, which depends on
     * the tool registry containing this tool (circular service graph otherwise).
     *
     * @param \Closure(): AgentCommunicationMediator $mediator
     */
    public function __construct(
        #[AutowireServiceClosure(AgentCommunicationMediator::class)]
        private readonly \Closure $mediator,
    ) {
    }

    public function getName(): string
    {
        return 'ask_agent';
    }

    public function getLabel(): string
    {
        return 'Anderen Fachagenten befragen (nur gemäß Kommunikationsregeln)';
    }

    public function getDescription(): string
    {
        return 'Stellt einem anderen Fachagenten eine Frage. Nur möglich, wenn eine Kommunikationsregel dies für die angegebene Datenkategorie erlaubt; manche Anfragen benötigen eine menschliche Freigabe. Übermittle nur die für die Frage notwendigen Informationen.';
    }

    /**
     * @return JsonSchema
     */
    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'agent' => ['type' => 'string', 'description' => 'Kennung (Slug) des Zielagenten', 'maxLength' => 80],
                'category' => ['type' => 'string', 'enum' => DataCategory::values(), 'description' => 'Datenkategorie der übermittelten Information'],
                'question' => ['type' => 'string', 'description' => 'Konkrete Frage an den anderen Agenten (keine unnötigen personenbezogenen Daten)', 'minLength' => 3, 'maxLength' => 4000],
            ],
            'required' => ['agent', 'category', 'question'],
            'additionalProperties' => false,
        ];
    }

    public function hasExternalEffect(): bool
    {
        return false;
    }

    public function execute(ToolContext $context, array $arguments): ToolResult
    {
        return ($this->mediator)()->request($context, (string) $arguments['agent'], DataCategory::from((string) $arguments['category']), (string) $arguments['question']);
    }
}
