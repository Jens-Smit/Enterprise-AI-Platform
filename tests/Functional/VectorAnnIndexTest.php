<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Knowledge\ChunkStore;
use App\Knowledge\VectorIndexService;

/**
 * ANN (HNSW) support over pgvector: per-dimension partial expression index, created
 * by the maintenance command; vectorSearch keeps returning correct results with and
 * without the index and uses the index-compatible ORDER BY once it exists.
 */
final class VectorAnnIndexTest extends FunctionalTestCase
{
    public function testEnsureIndexCreatesAnnIndexAndSearchStaysCorrect(): void
    {
        $models = $this->fx->provider();
        $kb = $this->fx->knowledgeBase('Handbuch', $models['embedding']);
        // The mock embedding produces 32-dim vectors (MockLlmHttpClient::embedding).
        $doc = $this->fx->document($kb, 'Urlaub', 'Mitarbeitende haben 30 Tage Urlaub pro Jahr.');
        $this->fx->service(\App\MessageHandler\IndexDocumentHandler::class)(
            new \App\Message\IndexDocument($doc->getId()->toRfc4122(), $this->fx->tenant->getId()->toRfc4122())
        );
        $this->em()->refresh($doc);

        $vectorIndex = $this->fx->service(VectorIndexService::class);
        self::assertInstanceOf(VectorIndexService::class, $vectorIndex);
        $chunks = $this->fx->service(ChunkStore::class);
        self::assertInstanceOf(ChunkStore::class, $chunks);

        $overview = $vectorIndex->dimensionOverview();
        self::assertCount(1, $overview);
        self::assertSame(32, $overview[0]['dims']);
        self::assertFalse($overview[0]['indexed'], 'no index before the maintenance run');

        // Without an index the exact scan runs and returns the chunk.
        $results = $chunks->vectorSearch($this->fx->tenant, [$kb->getId()->toRfc4122()], [], \App\Tests\Support\MockLlmHttpClient::embedding('Urlaub'), 5);
        self::assertSame([$doc->getId()->toRfc4122()], array_unique(array_map(static fn ($r): string => $r->documentId, $results)));

        // Threshold respected: with min-chunks above the chunk count nothing is created.
        self::assertSame([], $vectorIndex->ensureAllIndexes(100), 'below-threshold run creates nothing');

        // Above the threshold the same run creates the index.
        $created = $vectorIndex->ensureAllIndexes(1);
        self::assertSame([['dims' => 32, 'chunks' => $overview[0]['chunks']]], $created);
        self::assertTrue($vectorIndex->hasIndex(32));
        self::assertTrue($vectorIndex->dimensionOverview()[0]['indexed']);

        // With the index the search switches to the index-compatible expression
        // (planner uses it, verified via EXPLAIN) and still returns the chunk.
        $results = $chunks->vectorSearch($this->fx->tenant, [$kb->getId()->toRfc4122()], [], \App\Tests\Support\MockLlmHttpClient::embedding('Urlaub'), 5);
        self::assertSame([$doc->getId()->toRfc4122()], array_unique(array_map(static fn ($r): string => $r->documentId, $results)));

        // The planner only prefers the index scan over a sort when the table is big
        // enough; with one chunk a seq scan is genuinely cheaper.
        $conn = $this->em()->getConnection();
        $sql = 'INSERT INTO knowledge_chunk (id, tenant_id, knowledge_base_id, document_id, position, content, embedding, embedding_dims, created_at)'
            ." SELECT gen_random_uuid(), :tenant, :kb, :doc, g, 'filler', ('[' || g || repeat(',0', 31) || ']')::vector, 32, NOW()"
            .' FROM generate_series(1, 9000) g';
        $conn->executeStatement($sql, ['tenant' => $this->fx->tenant->getId()->toRfc4122(), 'kb' => $kb->getId()->toRfc4122(), 'doc' => $doc->getId()->toRfc4122()]);

        $explained = $this->em()->getConnection()->fetchAllAssociative(
            "EXPLAIN (COSTS OFF) SELECT id FROM knowledge_chunk WHERE embedding_dims = 32 ORDER BY (embedding::vector(32)) <=> CAST('[1,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0]' AS vector(32)) LIMIT 5",
        );
        $plan = implode(' ', array_map(static fn (array $row): string => (string) reset($row), $explained));
        self::assertStringContainsString('hnsw_embedding_32', $plan, 'the planner actually uses the HNSW index');
    }
}
