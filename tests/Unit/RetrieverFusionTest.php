<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Knowledge\RetrievedChunk;
use App\Knowledge\Retriever;
use PHPUnit\Framework\TestCase;

final class RetrieverFusionTest extends TestCase
{
    private static function chunk(string $id): RetrievedChunk
    {
        return new RetrievedChunk($id, 'doc-'.$id, 'Titel '.$id, 'kb', 'KB', 'Inhalt '.$id, 0.0);
    }

    public function testChunksRankedHighInBothListsWin(): void
    {
        $fullText = [self::chunk('a'), self::chunk('b'), self::chunk('c')];
        $vector = [self::chunk('b'), self::chunk('d'), self::chunk('a')];

        $ids = array_map(static fn (RetrievedChunk $c): string => $c->chunkId, Retriever::fuse([$fullText, $vector], 3));

        self::assertSame(['b', 'a'], \array_slice($ids, 0, 2));
        self::assertCount(3, $ids);
    }

    public function testEmptyRankings(): void
    {
        self::assertSame([], Retriever::fuse([[], []], 5));
    }
}
