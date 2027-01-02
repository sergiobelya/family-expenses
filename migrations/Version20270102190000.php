<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow a replay claim while retaining Telegram quarantine state.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE telegram_update_inbox
    DROP CONSTRAINT chk_telegram_update_inbox_quarantined_claim,
    ADD CONSTRAINT chk_telegram_update_inbox_claim_pair
        CHECK ((claim_token IS NULL) = (lease_expires_at IS NULL))
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
UPDATE telegram_update_inbox
SET claim_token = NULL,
    lease_expires_at = NULL
WHERE quarantined_at IS NOT NULL
SQL);
        $this->addSql(<<<'SQL'
ALTER TABLE telegram_update_inbox
    DROP CONSTRAINT chk_telegram_update_inbox_claim_pair,
    ADD CONSTRAINT chk_telegram_update_inbox_quarantined_claim
        CHECK (quarantined_at IS NULL OR (claim_token IS NULL AND lease_expires_at IS NULL))
SQL);
    }
}