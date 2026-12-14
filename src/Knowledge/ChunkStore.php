<?php

declare(strict_types=1);

namespace App\Knowledge;

use App\Entity\Document;
use App\Entity\Tenant;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Raw SQL access to knowledge_chunk (pgvector + tsvector).
 *
 * All searches enforce in SQL: tenant, allowed knowledge bases, document status,
 * knowledge base read scope and document-level restrictions — before anything is
 * handed to a language model.
 */
class ChunkStore
{
    /** @var array<int, bool> ANN index availability per dimension, cached for the request */
    private array $annIndex = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly VectorIndexService $vectorIndex,
    ) {
    }

    /**
     * @param list<array{content: string, embedding: list<float>|null}> $chunks
     */
    public function replaceChunks(Document $document, array $chunks): void
    {
        $this->connection->transactional(static function (Connection $conn) use ($document, $chunks): void {
            $conn->executeStatement('DELETE FROM knowledge_chunk WHERE document_id = ?', [$document->getId()->toRfc4122()]);
            foreach ($chunks as $position => $chunk) {
                $conn->executeStatement(
                    'INSERT INTO knowledge_chunk (id, tenant_id, knowledge_base_id, document_id, position, content, embedding, embedding_dims, created_at)
                     VALUES (:id, :tenant, :kb, :doc, :pos, :content, CAST(:embedding AS vector), :dims, NOW())',
                    [
                        'id' => Uuid::v7()->toRfc4122(),
                        'tenant' => $document->getTenant()->getId()->toRfc4122(),
                        'kb' => $document->getKnowledgeBase()->getId()->toRfc4122(),
                        'doc' => $document->getId()->toRfc4122(),
                        'pos' => $position,
                        'content' => $chunk['content'],
                        'embedding' => null === $chunk['embedding'] ? null : self::vectorLiteral($chunk['embedding']),
                        'dims' => null === $chunk['embedding'] ? null : \count($chunk['embedding']),
                    ],
                );
            }
        });
    }

    public function deleteForDocument(Document $document): void
    {
        $this->connection->executeStatement('DELETE FROM knowledge_chunk WHERE document_id = ?', [$document->getId()->toRfc4122()]);
    }

    /**
     * @param list<string> $knowledgeBaseIds
     * @param list<string> $membershipScope  unit ids (user units + ancestors)
     * @param list<float>  $queryVector
     *
     * @return list<RetrievedChunk>
     */
    public function vectorSearch(Tenant $tenant, array $knowledgeBaseIds, array $membershipScope, array $queryVector, int $limit): array
    {
        if ([] === $knowledgeBaseIds || [] === $queryVector) {
            return [];
        }
        $dims = \count($queryVector);
        // With an ANN index for this dimension the ORDER BY uses the same expression
        // the index is built on (otherwise the planner could not use it); without one,
        // the exact sequential distance scan runs as before.
        $distance = $this->hasAnnIndex($dims)
            ? '(c.embedding::vector(:dims)) <=> CAST(:q AS vector(:dims))'
            : '(c.embedding <=> CAST(:q AS vector))';
        $sql = $this->baseSelect($distance).'
            AND c.embedding IS NOT NULL AND c.embedding_dims = :dims
            ORDER BY score ASC LIMIT :limit';

        return $this->fetch($sql, [
            'tenant' => $tenant->getId()->toRfc4122(),
            'kbs' => self::uuidArray($knowledgeBaseIds),
            'scope' => self::uuidArray($membershipScope),
            'q' => self::vectorLiteral($queryVector),
            'dims' => $dims,
            'limit' => $limit,
        ]);
    }

    private function hasAnnIndex(int $dims): bool
    {
        return $this->annIndex[$dims] ??= $this->vectorIndex->hasIndex($dims);
    }

    /**
     * @param list<string> $knowledgeBaseIds
     * @param list<string> $membershipScope
     *
     * @return list<RetrievedChunk>
     */
    public function fullTextSearch(Tenant $tenant, array $knowledgeBaseIds, array $membershipScope, string $query, int $limit): array
    {
        $query = trim($query);
        if ([] === $knowledgeBaseIds || '' === $query) {
            return [];
        }
        // Words are OR-combined so that natural language questions still match.
        $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query)) ?: [], static fn (string $w): bool => mb_strlen($w) >= 3);
        if ([] === $words) {
            return [];
        }
        $tsQuery = implode(' | ', array_map(static fn (string $w): string => $w.':*', array_unique($words)));
        $sql = $this->baseSelect('ts_rank_cd(c.tsv, to_tsquery(\'simple\', :tsq))').'
            AND c.tsv @@ to_tsquery(\'simple\', :tsq)
            ORDER BY score DESC LIMIT :limit';

        return $this->fetch($sql, [
            'tenant' => $tenant->getId()->toRfc4122(),
            'kbs' => self::uuidArray($knowledgeBaseIds),
            'scope' => self::uuidArray($membershipScope),
            'tsq' => $tsQuery,
            'limit' => $limit,
        ]);
    }

    /**
     * @return array{chunks: int, documents: int}
     */
    public function statistics(Tenant $tenant): array
    {
        $row = $this->connection->fetchAssociative('SELECT COUNT(*) AS chunks, COUNT(DISTINCT document_id) AS documents FROM knowledge_chunk WHERE tenant_id = ?', [$tenant->getId()->toRfc4122()]);

        return ['chunks' => (int) ($row['chunks'] ?? 0), 'documents' => (int) ($row['documents'] ?? 0)];
    }

    /**
     * @param list<float> $vector
     */
    public static function vectorLiteral(array $vector): string
    {
        return '['.implode(',', array_map(static fn (float $f): string => rtrim(rtrim(\sprintf('%.8F', $f), '0'), '.') ?: '0', $vector)).']';
    }

    /**
     * @param list<string> $ids
     */
    private static function uuidArray(array $ids): string
    {
        $valid = array_filter($ids, static fn (string $id): bool => Uuid::isValid($id));

        return '{'.implode(',', $valid).'}';
    }

    private function baseSelect(string $scoreExpression): string
    {
        return 'SELECT c.id, c.document_id, c.content, c.position, d.title AS document_title, kb.id AS kb_id, kb.name AS kb_name, '.$scoreExpression.' AS score
            FROM knowledge_chunk c
            JOIN knowledge_document d ON d.id = c.document_id AND d.tenant_id = c.tenant_id
            JOIN knowledge_base kb ON kb.id = c.knowledge_base_id AND kb.tenant_id = c.tenant_id
            WHERE c.tenant_id = :tenant
              AND c.knowledge_base_id = ANY(CAST(:kbs AS uuid[]))
              AND d.status = \'indexed\'
              AND (kb.scope_unit_id IS NULL
                   OR kb.scope_unit_id = ANY(CAST(:scope AS uuid[]))
                   OR EXISTS (SELECT 1 FROM knowledge_base_reader_unit r WHERE r.knowledge_base_id = kb.id AND r.org_unit_id = ANY(CAST(:scope AS uuid[]))))
              AND (NOT EXISTS (SELECT 1 FROM knowledge_document_unit du WHERE du.document_id = d.id)
                   OR EXISTS (SELECT 1 FROM knowledge_document_unit du WHERE du.document_id = d.id AND du.org_unit_id = ANY(CAST(:scope AS uuid[]))))';
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<RetrievedChunk>
     */
    private function fetch(string $sql, array $params): array
    {
        $result = [];
        foreach ($this->connection->fetchAllAssociative($sql, $params) as $row) {
            $result[] = new RetrievedChunk(
                (string) $row['id'],
                (string) $row['document_id'],
                (string) $row['document_title'],
                (string) $row['kb_id'],
                (string) $row['kb_name'],
                (string) $row['content'],
                (float) $row['score'],
            );
        }

        return $result;
    }
}
