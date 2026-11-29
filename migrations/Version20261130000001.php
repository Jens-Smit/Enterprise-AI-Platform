<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Transactional outbox for approved external actions (P0.4): the approval decision and
 * its execution job are committed atomically; the worker claims jobs through a
 * conditional status transition. The unique constraint is the idempotency key.
 */
final class Version20261130000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Outbox jobs for approved actions (approval execution)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE approval_execution_job (id UUID NOT NULL, approval_request_id UUID NOT NULL, status VARCHAR(20) NOT NULL, attempts INT NOT NULL, last_error TEXT DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, started_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, finished_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_approval_execution_job_approval ON approval_execution_job (approval_request_id)');
        $this->addSql('ALTER TABLE approval_execution_job ADD CONSTRAINT fk_approval_execution_job_approval FOREIGN KEY (approval_request_id) REFERENCES approval_request (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE approval_execution_job DROP CONSTRAINT fk_approval_execution_job_approval');
        $this->addSql('DROP TABLE approval_execution_job');
    }
}
