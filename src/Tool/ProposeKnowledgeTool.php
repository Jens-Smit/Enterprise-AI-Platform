<?php

declare(strict_types=1);

namespace App\Tool;

use App\Enum\DataCategory;
use App\Knowledge\KnowledgeService;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;

/**
 * Human-in-the-loop: the agent can only create a proposal; a reviewer decides.
 *
 * @phpstan-import-type JsonSchema from Factory
 */
final class ProposeKnowledgeTool implements ToolInterface
{
    public function __construct(private readonly KnowledgeService $knowledge)
    {
    }

    public function getName(): string
    {
        return 'propose_knowledge';
    }

    public function getLabel(): string
    {
        return 'Wissensvorschlag erstellen (Review durch Verantwortliche erforderlich)';
    }

    public function getDescription(): string
    {
        return 'Schlägt einen neuen Wissenseintrag für eine zugewiesene Wissensdatenbank vor. Der Eintrag wird erst nach menschlicher Prüfung und Freigabe übernommen. Nur verwenden, wenn der Benutzer dies wünscht oder eine gesicherte, dauerhaft nützliche Erkenntnis vorliegt.';
    }

    /**
     * @return JsonSchema
     */
    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'knowledge_base' => ['type' => 'string', 'description' => 'Name der Ziel-Wissensdatenbank', 'maxLength' => 160],
                'title' => ['type' => 'string', 'description' => 'Kurzer Titel des Wissenseintrags', 'minLength' => 3, 'maxLength' => 200],
                'content' => ['type' => 'string', 'description' => 'Vorgeschlagener Inhalt (wird vor Übernahme von einem Menschen geprüft)', 'minLength' => 10, 'maxLength' => 20000],
                'category' => ['type' => 'string', 'enum' => DataCategory::values(), 'description' => 'Datenkategorie des Inhalts'],
            ],
            'required' => ['knowledge_base', 'title', 'content', 'category'],
            'additionalProperties' => false,
        ];
    }

    public function hasExternalEffect(): bool
    {
        return false;
    }

    public function execute(ToolContext $context, array $arguments): ToolResult
    {
        $kb = $context->agent->findKnowledgeBase((string) $arguments['knowledge_base']);
        if (null === $kb) {
            $names = implode(', ', array_map(static fn ($k): string => $k->getName(), $context->agent->knowledgeBases));

            return ToolResult::denied('Die Wissensdatenbank ist diesem Agenten nicht zugewiesen. Verfügbar: '.('' === $names ? 'keine' : $names));
        }
        $proposal = $this->knowledge->propose(
            $kb,
            (string) $arguments['title'],
            (string) $arguments['content'],
            DataCategory::from((string) $arguments['category']),
            $context->user,
            $context->agent->agent,
            null !== $context->conversation ? 'Gespräch '.$context->conversation->getId()->toRfc4122() : 'Agent '.$context->agent->name,
        );

        return new ToolResult(\sprintf('Wissensvorschlag "%s" wurde zur Prüfung eingereicht (ID %s). Er wird erst nach Freigabe genutzt.', $proposal->getTitle(), $proposal->getId()->toRfc4122()), summary: 'Vorschlag eingereicht: '.$proposal->getTitle());
    }
}
