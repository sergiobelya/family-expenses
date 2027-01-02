<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102151500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist bounded Telegram update failure metadata for quarantine.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE telegram_update_inbox
    ADD failure_attempt_count INTEGER NOT NULL DEFAULT 0,
    ADD failure_class VARCHAR(64) DEFAULT NULL,
    ADD sanitized_error VARCHAR(500) DEFAULT NULL,
    ADD first_failure_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
    ADD last_failure_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
    ADD CONSTRAINT chk_telegram_update_inbox_failure_attempts
        CHECK (failure_attempt_count >= 0),
    ADD CONSTRAINT chk_telegram_update_inbox_failure_details
        CHECK (
            (failure_attempt_count = 0 AND failure_class IS NULL AND sanitized_error IS NULL
                AND first_failure_at IS NULL AND last_failure_at IS NULL)
            OR
            (failure_attempt_count > 0 AND failure_class IS NOT NULL AND sanitized_error IS NOT NULL
                AND first_failure_at IS NOT NULL AND last_failure_at IS NOT NULL)
        ),
    ADD CONSTRAINT chk_telegram_update_inbox_failure_class
        CHECK (failure_class IS NULL OR failure_class IN ('malformed_update', 'processing_error'))
SQL);

        $this->addSql(<<<'SQL'
CREATE INDEX idx_telegram_update_inbox_quarantined_at
    ON telegram_update_inbox (quarantined_at DESC, update_id DESC)
    WHERE quarantined_at IS NOT NULL
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE telegram_update_inbox
    DROP CONSTRAINT chk_telegram_update_inbox_failure_class,
    DROP CONSTRAINT chk_telegram_update_inbox_failure_details,
    DROP CONSTRAINT chk_telegram_update_inbox_failure_attempts,
    DROP COLUMN last_failure_at,
    DROP COLUMN first_failure_at,
    DROP COLUMN sanitized_error,
    DROP COLUMN failure_class,
    DROP COLUMN failure_attempt_count
SQL);

        $this->addSql('DROP INDEX idx_telegram_update_inbox_quarantined_at');
    }
}