<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Durable, process-independent metric counters for the Prometheus scrape endpoint
 * and the OTLP export. Values are cumulative and never reset on process restart.
 */
final class Version20261213000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Counter table for Prometheus/OTLP metrics';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE metrics_counter (name TEXT NOT NULL, labels JSONB NOT NULL DEFAULT \'{}\', value BIGINT NOT NULL DEFAULT 0, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW(), PRIMARY KEY (name, labels))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE metrics_counter');
    }
}
