<?php

declare(strict_types=1);

namespace App\Tool;

use App\Knowledge\Retriever;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;

/**
 * @phpstan-import-type JsonSchema from Factory
 */
final class KnowledgeSearchTool implements ToolInterface
{
    public function __construct(private readonly Retriever $retriever)
    {
    }

    public function getName(): string
    {
        return 'knowledge_search';
    }

    public function getLabel(): string
    {
        return 'Wissenssuche (zusätzliche Recherche in zugewiesenen Wissensdatenbanken)';
    }

    public function getDescription(): string
    {
        return 'Durchsucht die dem Agenten zugewiesenen Wissensdatenbanken nach weiteren Informationen. Liefert nummerierte Textauszüge mit Quellenangabe.';
    }

    /**
     * @return JsonSchema
     */
    public function getParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => 'Suchanfrage in natürlicher Sprache', 'minLength' => 2, 'maxLength' => 500],
                'top_k' => ['type' => 'integer', 'description' => 'Anzahl der Treffer (1-10)', 'minimum' => 1, 'maximum' => 10],
            ],
            'required' => ['query'],
            'additionalProperties' => false,
        ];
    }

    public function hasExternalEffect(): bool
    {
        return false;
    }

    public function execute(ToolContext $context, array $arguments): ToolResult
    {
        $topK = \is_int($arguments['top_k'] ?? null) ? $arguments['top_k'] : 5;
        $chunks = $this->retriever->retrieve($context->user, $context->agent->knowledgeBases, (string) $arguments['query'], $topK, $context->agent->agent);
        if ([] === $chunks) {
            return new ToolResult('Keine passenden Inhalte gefunden, auf die der Benutzer Zugriff hat.', summary: 'Keine Treffer');
        }
        $lines = [];
        foreach ($chunks as $i => $chunk) {
            $lines[] = \sprintf("[S%d] %s (%s):\n%s", $i + 1, $chunk->documentTitle, $chunk->knowledgeBaseName, $chunk->content);
        }

        return new ToolResult(implode("\n\n", $lines), summary: \sprintf('%d Treffer', \count($chunks)), sources: $chunks);
    }
}
