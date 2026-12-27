<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227144300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add ownership tokens and leases to Telegram update inbox claims.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE telegram_update_inbox
    ADD claim_token UUID DEFAULT NULL,
    ADD lease_expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
    ADD CONSTRAINT chk_telegram_update_inbox_claim_lease
        CHECK ((claim_token IS NULL) = (lease_expires_at IS NULL)),
    ADD CONSTRAINT chk_telegram_update_inbox_processed_claim
        CHECK (processed_at IS NULL OR (claim_token IS NULL AND lease_expires_at IS NULL))
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE telegram_update_inbox
    DROP CONSTRAINT chk_telegram_update_inbox_processed_claim,
    DROP CONSTRAINT chk_telegram_update_inbox_claim_lease,
    DROP COLUMN lease_expires_at,
    DROP COLUMN claim_token
SQL);
    }
}
