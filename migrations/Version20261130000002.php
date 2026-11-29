<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Explicit model capability flag (P1.2): tool calling for models unknown to the bridge
 * catalogs must be administratively confirmed instead of being assumed. Existing rows
 * stay NULL ("not assessed") which means: no tool calling for unknown models until an
 * administrator confirms the capability.
 */
final class Version20261130000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Explicit tool-calling capability flag for LLM models';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE llm_model ADD supports_tool_calling BOOLEAN DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE llm_model DROP supports_tool_calling');
    }
}
