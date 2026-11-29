<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Infrastructure outside the ORM: pgvector chunk store with full-text index,
 * session and messenger tables, and the append-only protection of audit_log.
 */
final class Version20261126000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'pgvector knowledge chunks, sessions, messenger queue, append-only audit trigger';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE EXTENSION IF NOT EXISTS vector');

        $this->addSql("CREATE TABLE knowledge_chunk (
            id UUID NOT NULL PRIMARY KEY,
            tenant_id UUID NOT NULL REFERENCES tenant (id) ON DELETE CASCADE,
            knowledge_base_id UUID NOT NULL REFERENCES knowledge_base (id) ON DELETE CASCADE,
            document_id UUID NOT NULL REFERENCES knowledge_document (id) ON DELETE CASCADE,
            position INT NOT NULL,
            content TEXT NOT NULL,
            tsv TSVECTOR GENERATED ALWAYS AS (to_tsvector('simple', content)) STORED,
            embedding VECTOR DEFAULT NULL,
            embedding_dims INT DEFAULT NULL,
            created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW()
        )");
        $this->addSql('CREATE INDEX idx_chunk_tenant_kb ON knowledge_chunk (tenant_id, knowledge_base_id)');
        $this->addSql('CREATE INDEX idx_chunk_document ON knowledge_chunk (document_id)');
        $this->addSql('CREATE INDEX idx_chunk_tsv ON knowledge_chunk USING GIN (tsv)');

        $this->addSql('CREATE TABLE sessions (
            sess_id VARCHAR(128) NOT NULL PRIMARY KEY,
            sess_data BYTEA NOT NULL,
            sess_lifetime INTEGER NOT NULL,
            sess_time INTEGER NOT NULL
        )');
        $this->addSql('CREATE INDEX idx_sessions_lifetime ON sessions (sess_lifetime)');

        $this->addSql('CREATE TABLE messenger_messages (
            id BIGSERIAL NOT NULL PRIMARY KEY,
            body TEXT NOT NULL,
            headers TEXT NOT NULL,
            queue_name VARCHAR(190) NOT NULL,
            created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            available_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            delivered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
        )');
        $this->addSql('CREATE INDEX idx_messenger_queue ON messenger_messages (queue_name, available_at, delivered_at, id)');

        $this->addSql("CREATE OR REPLACE FUNCTION audit_log_append_only() RETURNS trigger AS \$\$
            BEGIN
                RAISE EXCEPTION 'audit_log is append-only (% denied)', TG_OP;
            END;
            \$\$ LANGUAGE plpgsql");
        $this->addSql('CREATE TRIGGER audit_log_no_modify BEFORE UPDATE OR DELETE ON audit_log FOR EACH ROW EXECUTE FUNCTION audit_log_append_only()');
        $this->addSql('CREATE TRIGGER audit_log_no_truncate BEFORE TRUNCATE ON audit_log FOR EACH STATEMENT EXECUTE FUNCTION audit_log_append_only()');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER IF EXISTS audit_log_no_truncate ON audit_log');
        $this->addSql('DROP TRIGGER IF EXISTS audit_log_no_modify ON audit_log');
        $this->addSql('DROP FUNCTION IF EXISTS audit_log_append_only()');
        $this->addSql('DROP TABLE IF EXISTS messenger_messages');
        $this->addSql('DROP TABLE IF EXISTS sessions');
        $this->addSql('DROP TABLE IF EXISTS knowledge_chunk');
    }
}
