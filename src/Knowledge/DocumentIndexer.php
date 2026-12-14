<?php

declare(strict_types=1);

namespace App\Knowledge;

use App\Ai\LlmGateway;
use App\Ai\ProviderPolicy;
use App\Entity\Document;
use App\Metrics\MetricsRegistry;
use App\Service\UsageRecorder;
use Doctrine\ORM\EntityManagerInterface;

class DocumentIndexer
{
    public function __construct(
        private readonly DocumentStorageInterface $storage,
        private readonly TextExtractor $extractor,
        private readonly TextChunker $chunker,
        private readonly ChunkStore $chunks,
        private readonly LlmGateway $gateway,
        private readonly UsageRecorder $usage,
        private readonly EntityManagerInterface $em,
        private readonly ProviderPolicy $providerPolicy,
        private readonly MetricsRegistry $metrics,
        private readonly OcrService $ocr,
        private readonly PiiDetector $pii,
    ) {
    }

    public function index(Document $document): void
    {
        if ($document->isRevoked()) {
            $this->chunks->deleteForDocument($document);

            return;
        }
        $document->markIndexing();
        $this->em->flush();

        try {
            try {
                $text = $this->loadText($document);
            } catch (\RuntimeException $e) {
                // Unreadable or textless PDF: OCR is the last chance before failing.
                $text = $this->recognize($document) ?? throw $e;
            }
            if ('' === $text) {
                // Scanned PDF without a text layer: fall back to OCR instead of failing.
                $text = $this->recognize($document) ?? '';
            }
            if ('' === $text) {
                throw new \RuntimeException('Das Dokument enthält keinen lesbaren Text: Es gibt keine Textebene und die Texterkennung (OCR) war nicht verfügbar oder lieferte kein Ergebnis.');
            }
            $document->setPiiFindings($this->pii->detect($text));
            foreach ($document->getPiiFindings() ?? [] as $finding) {
                $this->metrics->increment('pii_findings_total', ['category' => $finding['category']], $finding['count']);
            }
            $pieces = $this->chunker->chunk($text);
            $model = $document->getKnowledgeBase()->getEmbeddingModel();
            if (null !== $model && !$this->providerPolicy->isAvailableFor($model->getProvider(), $document->getKnowledgeBase()->getScopeUnit())) {
                throw new \RuntimeException(\sprintf('Der Provider des Embedding-Modells "%s" ist nicht freigegeben oder für die Einheit dieser Wissensdatenbank nicht zugelassen.', $model->getLabel()));
            }
            if (null !== $model && !$this->providerPolicy->allowsCategory($model->getProvider(), $document->getKnowledgeBase()->getDataCategory())) {
                throw new \RuntimeException(\sprintf('Die Wissensdatenbank ist als "%s" eingestuft; der Provider des Embedding-Modells "%s" ist dafür nicht freigegeben.', $document->getKnowledgeBase()->getDataCategory()->label(), $model->getLabel()));
            }
            $model = null !== $model && $model->isUsable() ? $model : null;
            $rows = [];
            $embeddingTokens = 0;
            foreach ($pieces as $piece) {
                $embedding = null;
                if (null !== $model) {
                    $result = $this->gateway->embed($model, $document->getTitle()."\n".$piece);
                    $embedding = $result['vector'];
                    $embeddingTokens += $result['tokens'];
                }
                $rows[] = ['content' => $piece, 'embedding' => $embedding];
            }
            $this->chunks->replaceChunks($document, $rows);
            if (null !== $model && $embeddingTokens > 0) {
                $this->usage->record($document->getTenant(), $document->getCreatedBy(), null, $model, 'embedding', $embeddingTokens, 0);
            }
            if (null !== $document->getStoragePath()) {
                // Keep the extracted text for display and data export (the original file stays authoritative).
                $document->setContent($text);
            }
            $document->markIndexed(\count($rows));
            $this->metrics->increment('documents_indexed_total', ['status' => 'indexed']);
        } catch (\Throwable $e) {
            $this->chunks->deleteForDocument($document);
            $document->markFailed($e->getMessage());
            $this->metrics->increment('documents_indexed_total', ['status' => 'failed']);
        }
        $this->em->flush();
    }

    public function loadText(Document $document): string
    {
        if (null !== $document->getStoragePath()) {
            return $this->extractor->extract($this->storage->read($document->getStoragePath()), (string) $document->getMimeType());
        }

        return $this->extractor->normalize((string) $document->getContent());
    }

    /**
     * Runs OCR on the stored PDF and remembers the outcome on the document.
     * Returns null when OCR is unavailable or yields nothing.
     */
    private function recognize(Document $document): ?string
    {
        if (null === $document->getStoragePath() || 'application/pdf' !== $document->getMimeType()) {
            return null;
        }
        $result = $this->ocr->recognizePdf($this->storage->read($document->getStoragePath()));
        if (null === $result || '' === $result['text']) {
            return null;
        }
        $document->markOcrUsed();
        $this->metrics->increment('ocr_pages_total', [], $result['pages']);

        return $this->extractor->normalize($result['text']);
    }
}
