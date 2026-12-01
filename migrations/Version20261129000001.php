<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Data classification of knowledge bases: content classified as personal or confidential
 * may only be processed by providers cleared for personal data.
 */
final class Version20261129000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Data category (classification) of knowledge bases';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE knowledge_base ADD data_category VARCHAR(20) DEFAULT 'general' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE knowledge_base DROP data_category');
    }
}
