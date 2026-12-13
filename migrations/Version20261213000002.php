<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Closing two documented limitations of the knowledge module:
 *  - ocr_used: the indexed text came from OCR (scanned PDF without a text layer)
 *  - pii_findings: personal data pre-screening, counts per category (never values)
 */
final class Version20261213000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'OCR flag and PII screening findings on documents';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE knowledge_document ADD ocr_used BOOLEAN DEFAULT NULL');
        $this->addSql('ALTER TABLE knowledge_document ADD pii_findings JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE knowledge_document DROP ocr_used');
        $this->addSql('ALTER TABLE knowledge_document DROP pii_findings');
    }
}
