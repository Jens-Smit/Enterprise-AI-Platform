<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Document;
use App\Message\IndexDocument;
use App\MessageHandler\IndexDocumentHandler;

/**
 * OCR fallback and personal-data pre-screening in the indexing pipeline.
 */
final class KnowledgeScreeningTest extends FunctionalTestCase
{
    public function testIndexingStoresPiiFindingsAndSurfacesThemInTheDocumentView(): void
    {
        $models = $this->fx->provider();
        $kb = $this->fx->knowledgeBase('Handbuch', $models['embedding']);
        $document = $this->fx->document($kb, 'Kontaktliste', 'Bitte schreiben Sie an max.mustermann@example.org.');

        $this->fx->service(IndexDocumentHandler::class)(new IndexDocument($document->getId()->toRfc4122(), $this->fx->tenant->getId()->toRfc4122()));

        $this->em()->refresh($document);
        $findings = $document->getPiiFindings();
        self::assertNotNull($findings, 'screening result persisted');
        self::assertContains('email', array_column($findings, 'category'), 'email detected');
        self::assertSame(1, (int) ($findings[0]['count'] ?? 0));
        self::assertNull($document->getOcrUsed(), 'no OCR for plain text entries');

        $this->fx->enableMfa($this->fx->admin);
        $this->loginAs($this->fx->admin);
        $this->client->request('GET', '/knowledge/document/'.$document->getId());
        self::assertStatus(200);
        self::assertStringContainsString('personenbezogene Daten', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('E-Mail-Adresse', (string) $this->client->getResponse()->getContent());
    }

    public function testScannedPdfWithoutTextLayerFailsGracefullyWhenOcrIsUnavailable(): void
    {
        $models = $this->fx->provider();
        $kb = $this->fx->knowledgeBase('Handbuch', $models['embedding']);
        // Minimal PDF without a text layer: the embedded scan is empty.
        $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
        $tmp = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents((string) $tmp, $pdf);

        $this->fx->enableMfa($this->fx->admin);
        $this->loginAs($this->fx->admin);
        $crawler = $this->client->request('GET', '/knowledge/'.$kb->getId().'/upload');
        $form = $crawler->filter('form[name=document_upload]')->form();
        $files = ['document_upload' => ['file' => new \Symfony\Component\HttpFoundation\File\UploadedFile((string) $tmp, 'scan.pdf', 'application/pdf', null, true)]];
        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), $files);
        self::assertResponseRedirects();
        @unlink((string) $tmp);

        /** @var Document $document */
        $document = $this->em()->getRepository(Document::class)->findOneBy(['knowledgeBase' => $kb]);
        self::assertNotNull($document);
        $this->fx->service(IndexDocumentHandler::class)(new IndexDocument($document->getId()->toRfc4122(), $this->fx->tenant->getId()->toRfc4122()));
        $this->em()->refresh($document);

        self::assertSame('failed', $document->getStatus()->value, 'scanned PDF without OCR cannot be indexed');
        self::assertNull($document->getOcrUsed());
        self::assertStringContainsString('PDF', (string) $document->getErrorMessage(), 'a specific, user-readable reason is stored');
    }
}
