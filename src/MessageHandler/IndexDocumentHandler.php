<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Document;
use App\Knowledge\DocumentIndexer;
use App\Message\IndexDocument;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final class IndexDocumentHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DocumentIndexer $indexer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(IndexDocument $message): void
    {
        if (!Uuid::isValid($message->documentId) || !Uuid::isValid($message->tenantId)) {
            throw new UnrecoverableMessageHandlingException('Invalid identifiers in indexing job.');
        }
        $document = $this->em->find(Document::class, Uuid::fromString($message->documentId));
        if (null === $document) {
            $this->logger->info('Indexing skipped: document no longer exists.', ['document' => $message->documentId]);

            return;
        }
        // Tenant context must match: a job can never touch another tenant's document.
        if (!$document->getTenant()->getId()->equals(Uuid::fromString($message->tenantId))) {
            throw new UnrecoverableMessageHandlingException('Tenant mismatch in indexing job.');
        }
        $this->indexer->index($document);
    }
}
