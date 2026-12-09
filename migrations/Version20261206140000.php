<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Generalize the transactional outbox for routed application commands.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE outbox_messages RENAME COLUMN event_type TO message_type');
        $this->addSql('ALTER TABLE outbox_messages ALTER COLUMN message_type TYPE VARCHAR(150)');
        $this->addSql("ALTER TABLE outbox_messages ALTER COLUMN envelope_version SET DEFAULT '2.0'");
        $this->addSql("ALTER TABLE outbox_messages ADD message_kind VARCHAR(32) NOT NULL DEFAULT 'domain_event'");
        $this->addSql("ALTER TABLE outbox_messages ADD transport_name VARCHAR(32) NOT NULL DEFAULT 'domain-events'");
        $this->addSql('ALTER TABLE outbox_messages ADD idempotency_key VARCHAR(128) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_outbox_messages_idempotency_key ON outbox_messages (idempotency_key)');
        $this->addSql("ALTER TABLE outbox_messages ADD CONSTRAINT chk_outbox_messages_routing CHECK ((message_kind = 'domain_event' AND transport_name = 'domain-events' AND idempotency_key IS NULL) OR (message_kind = 'application_command' AND transport_name IN ('interactive', 'reporting') AND idempotency_key IS NOT NULL))");
        $this->addSql('ALTER TABLE outbox_inbox_messages RENAME COLUMN event_type TO message_type');
        $this->addSql('ALTER TABLE outbox_inbox_messages ALTER COLUMN message_type TYPE VARCHAR(150)');
        $this->addSql("ALTER TABLE outbox_inbox_messages ADD message_kind VARCHAR(32) NOT NULL DEFAULT 'domain_event'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE outbox_inbox_messages DROP message_kind');
        $this->addSql('ALTER TABLE outbox_inbox_messages ALTER COLUMN message_type TYPE VARCHAR(100)');
        $this->addSql('ALTER TABLE outbox_inbox_messages RENAME COLUMN message_type TO event_type');
        $this->addSql('ALTER TABLE outbox_messages DROP CONSTRAINT chk_outbox_messages_routing');
        $this->addSql('DROP INDEX uniq_outbox_messages_idempotency_key');
        $this->addSql('ALTER TABLE outbox_messages DROP idempotency_key');
        $this->addSql('ALTER TABLE outbox_messages DROP transport_name');
        $this->addSql('ALTER TABLE outbox_messages DROP message_kind');
        $this->addSql("ALTER TABLE outbox_messages ALTER COLUMN envelope_version SET DEFAULT '1.0'");
        $this->addSql('ALTER TABLE outbox_messages ALTER COLUMN message_type TYPE VARCHAR(100)');
        $this->addSql('ALTER TABLE outbox_messages RENAME COLUMN message_type TO event_type');
    }
}