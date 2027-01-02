<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102185600 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retain short-lived Telegram quarantine payloads for console replay.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE telegram_update_inbox
    ADD replay_payload JSONB DEFAULT NULL,
    ADD replay_payload_expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
    ADD CONSTRAINT chk_telegram_update_inbox_replay_payload_expiry
        CHECK ((replay_payload IS NULL) = (replay_payload_expires_at IS NULL)),
    ADD CONSTRAINT chk_telegram_update_inbox_replay_payload_quarantined
        CHECK (replay_payload IS NULL OR quarantined_at IS NOT NULL)
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE telegram_update_inbox
    DROP CONSTRAINT chk_telegram_update_inbox_replay_payload_quarantined,
    DROP CONSTRAINT chk_telegram_update_inbox_replay_payload_expiry,
    DROP COLUMN replay_payload_expires_at,
    DROP COLUMN replay_payload
SQL);
    }
}