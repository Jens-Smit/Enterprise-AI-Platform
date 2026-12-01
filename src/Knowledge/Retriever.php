<?php

declare(strict_types=1);

namespace App\Knowledge;

use App\Ai\LlmException;
use App\Ai\LlmGateway;
use App\Ai\ProviderPolicy;
use App\Entity\Agent;
use App\Entity\KnowledgeBase;
use App\Entity\User;
use App\Security\PermissionChecker;
use App\Service\UsageRecorder;
use Psr\Log\LoggerInterface;

/**
 * Hybrid retrieval: vector search per embedding model plus full-text search,
 * merged with Reciprocal Rank Fusion. Access control is applied inside the SQL queries.
 */
class Retriever
{
    private const RRF_K = 60;

    public function __construct(
        private readonly ChunkStore $chunks,
        private readonly LlmGateway $gateway,
        private readonly PermissionChecker $permissions,
        private readonly UsageRecorder $usage,
        private readonly LoggerInterface $logger,
        private readonly ProviderPolicy $providerPolicy,
    ) {
    }

    /**
     * @param list<KnowledgeBase> $knowledgeBases knowledge bases assigned to the agent
     *
     * @return list<RetrievedChunk>
     */
    public function retrieve(User $user, array $knowledgeBases, string $query, int $topK, ?Agent $agent = null): array
    {
        $tenant = $user->requireTenant();
        $knowledgeBases = array_values(array_filter($knowledgeBases, static fn (KnowledgeBase $kb): bool => $user->belongsTo($kb->getTenant())));
        if ([] === $knowledgeBases || '' === trim($query) || $topK < 1) {
            return [];
        }
        $scope = $this->permissions->membershipScope($user);
        $allIds = array_map(static fn (KnowledgeBase $kb): string => $kb->getId()->toRfc4122(), $knowledgeBases);

        $rankings = [$this->chunks->fullTextSearch($tenant, $allIds, $scope, $query, $topK * 2)];

        // Group knowledge bases by embedding model, embed the query once per model.
        $byModel = [];
        foreach ($knowledgeBases as $kb) {
            $model = $kb->getEmbeddingModel();
            if (null !== $model && $model->isUsable() && $this->providerPolicy->isAvailableFor($model->getProvider(), $kb->getScopeUnit())
                && $this->providerPolicy->allowsCategory($model->getProvider(), $kb->getDataCategory())) {
                $byModel[$model->getId()->toRfc4122()]['model'] = $model;
                $byModel[$model->getId()->toRfc4122()]['ids'][] = $kb->getId()->toRfc4122();
            }
        }
        foreach ($byModel as $group) {
            try {
                $embedding = $this->gateway->embed($group['model'], mb_substr($query, 0, 8000));
                $this->usage->record($tenant, $user, $agent, $group['model'], 'embedding', $embedding['tokens'], 0);
                $rankings[] = $this->chunks->vectorSearch($tenant, $group['ids'], $scope, $embedding['vector'], $topK * 2);
            } catch (LlmException $e) {
                // Degrade gracefully to full-text results.
                $this->logger->warning('Query embedding failed, using full-text search only.', ['error' => $e->getMessage()]);
            }
        }

        return self::fuse($rankings, $topK);
    }

    /**
     * Reciprocal Rank Fusion over several ranked lists.
     *
     * @param list<list<RetrievedChunk>> $rankings
     *
     * @return list<RetrievedChunk>
     */
    public static function fuse(array $rankings, int $topK): array
    {
        $scores = [];
        $items = [];
        foreach ($rankings as $ranking) {
            foreach ($ranking as $rank => $chunk) {
                $scores[$chunk->chunkId] = ($scores[$chunk->chunkId] ?? 0.0) + 1.0 / (self::RRF_K + $rank + 1);
                $items[$chunk->chunkId] ??= $chunk;
            }
        }
        arsort($scores);

        return array_map(static fn (string $id): RetrievedChunk => $items[$id], \array_slice(array_keys($scores), 0, $topK));
    }
}
