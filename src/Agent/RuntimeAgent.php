<?php

declare(strict_types=1);

namespace App\Agent;

use App\Entity\Agent;
use App\Entity\AgentVersion;
use App\Entity\KnowledgeBase;
use App\Entity\LlmModel;

/**
 * Fully resolved agent configuration used for one run (published version or test draft).
 */
final class RuntimeAgent
{
    /**
     * @param list<KnowledgeBase> $knowledgeBases
     * @param list<string>        $tools
     */
    public function __construct(
        public readonly Agent $agent,
        public readonly ?AgentVersion $version,
        public readonly string $name,
        public readonly string $systemPrompt,
        public readonly LlmModel $model,
        public readonly ?float $temperature,
        public readonly ?int $maxOutputTokens,
        public readonly array $knowledgeBases,
        public readonly int $retrievalTopK,
        public readonly array $tools,
        public readonly int $maxToolIterations,
    ) {
    }

    public function allowsTool(string $name): bool
    {
        return \in_array($name, $this->tools, true);
    }

    public function findKnowledgeBase(string $idOrName): ?KnowledgeBase
    {
        foreach ($this->knowledgeBases as $kb) {
            if ($kb->getId()->toRfc4122() === $idOrName || 0 === strcasecmp($kb->getName(), $idOrName)) {
                return $kb;
            }
        }

        return null;
    }
}
