<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist outbox envelope versions and add async execution tracking.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE outbox_messages ADD envelope_version VARCHAR(20) NOT NULL DEFAULT '1.0'");
        $this->addSql('CREATE TABLE outbox_inbox_messages (message_id UUID NOT NULL, event_type VARCHAR(100) NOT NULL, version VARCHAR(20) NOT NULL, processed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (message_id))');
        $this->addSql('CREATE TABLE command_executions (id UUID NOT NULL, idempotency_key VARCHAR(128) NOT NULL, command_type VARCHAR(150) NOT NULL, request_payload JSONB NOT NULL, status VARCHAR(16) NOT NULL, outcome_payload JSONB DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, completed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, delivered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_command_executions_idempotency_key ON command_executions (idempotency_key)');
        $this->addSql('CREATE INDEX idx_command_executions_undelivered ON command_executions (completed_at) WHERE completed_at IS NOT NULL AND delivered_at IS NULL');
        $this->addSql("ALTER TABLE command_executions ADD CONSTRAINT chk_command_executions_state CHECK ((status = 'pending' AND outcome_payload IS NULL AND completed_at IS NULL AND delivered_at IS NULL) OR (status IN ('succeeded', 'failed') AND outcome_payload IS NOT NULL AND completed_at IS NOT NULL))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE command_executions');
        $this->addSql('DROP TABLE outbox_inbox_messages');
        $this->addSql('ALTER TABLE outbox_messages DROP envelope_version');
    }
}