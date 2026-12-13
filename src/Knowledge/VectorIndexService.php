<?php

declare(strict_types=1);

namespace App\Knowledge;

use Doctrine\DBAL\Connection;

/**
 * Approximate nearest neighbour (ANN) support for pgvector, closing the documented
 * "exact sequential scan only" limitation.
 *
 * knowledge_chunk stores embeddings of arbitrary dimension in one untyped vector
 * column, so a single HNSW index is impossible. Instead, one partial expression
 * index per used dimension is created:
 *
 *   CREATE INDEX hnsw_embedding_<dims> ON knowledge_chunk
 *     USING hnsw ((embedding::vector(<dims>)) vector_cosine_ops)
 *     WHERE embedding_dims = <dims>
 *
 * ChunkStore::vectorSearch() switches its ORDER BY to the same expression when the
 * index exists, which makes the planner use it (verified with EXPLAIN). Indexes
 * only pay off from a certain chunk count, so they are created by the
 * app:vector:ensure-indexes maintenance command, not per write.
 */
final class VectorIndexService
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return list<array{dims: int, chunks: int, indexed: bool}>
     */
    public function dimensionOverview(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT c.embedding_dims AS dims, COUNT(*) AS chunks,
                    EXISTS (SELECT 1 FROM pg_indexes i WHERE i.indexname = 'hnsw_embedding_' || c.embedding_dims) AS indexed
             FROM knowledge_chunk c
             WHERE c.embedding IS NOT NULL AND c.embedding_dims IS NOT NULL
             GROUP BY c.embedding_dims
             ORDER BY c.embedding_dims",
        );
        $result = [];
        foreach ($rows as $row) {
            $result[] = ['dims' => (int) $row['dims'], 'chunks' => (int) $row['chunks'], 'indexed' => (bool) $row['indexed']];
        }

        return $result;
    }

    /**
     * Creates the HNSW expression index for one dimension (idempotent).
     */
    public function ensureIndex(int $dims): void
    {
        if ($dims < 1 || $dims > 2000) {
            throw new \InvalidArgumentException(\sprintf('Unsinnige Embedding-Dimension: %d.', $dims));
        }
        $this->connection->executeStatement(\sprintf(
            'CREATE INDEX IF NOT EXISTS hnsw_embedding_%1$d ON knowledge_chunk USING hnsw ((embedding::vector(%1$d)) vector_cosine_ops) WHERE embedding_dims = %1$d',
            $dims,
        ));
    }

    public function hasIndex(int $dims): bool
    {
        return 1 === (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM pg_indexes WHERE indexname = ?',
            ['hnsw_embedding_'.(int) $dims],
        );
    }

    /**
     * Creates indexes for every dimension at or above the chunk threshold.
     *
     * @return list<array{dims: int, chunks: int}> created indexes
     */
    public function ensureAllIndexes(int $minChunks): array
    {
        $created = [];
        foreach ($this->dimensionOverview() as $row) {
            if ($row['chunks'] >= $minChunks && !$row['indexed']) {
                $this->ensureIndex($row['dims']);
                $created[] = ['dims' => $row['dims'], 'chunks' => $row['chunks']];
            }
        }

        return $created;
    }
}
