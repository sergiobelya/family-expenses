<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208155500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add versioned expense conversion records.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE TABLE expense_conversions ('
            . 'id UUID NOT NULL, '
            . 'family_id UUID NOT NULL, '
            . 'expense_id UUID NOT NULL, '
            . 'source_currency VARCHAR(3) NOT NULL, '
            . 'target_currency VARCHAR(3) NOT NULL, '
            . 'exchange_rate_id UUID DEFAULT NULL, '
            . 'rate_used NUMERIC NOT NULL, '
            . 'rate_date DATE NOT NULL, '
            . 'provider VARCHAR(100) DEFAULT NULL, '
            . 'requested_provider VARCHAR(100) DEFAULT NULL, '
            . 'provider_fallback_used BOOLEAN NOT NULL DEFAULT FALSE, '
            . 'rate_type VARCHAR(16) NOT NULL, '
            . 'converted_amount VARCHAR(255) NOT NULL, '
            . 'calculated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, '
            . 'version INT NOT NULL, '
            . 'supersedes_conversion_id UUID DEFAULT NULL, '
            . 'superseded_at TIMESTAMP(6) WITHOUT TIME ZONE DEFAULT NULL, '
            . 'PRIMARY KEY (id), '
            . 'CONSTRAINT chk_expense_conversions_distinct_currencies CHECK (source_currency <> target_currency), '
            . 'CONSTRAINT chk_expense_conversions_positive_rate CHECK (rate_used > 0), '
            . "CONSTRAINT chk_expense_conversions_rate_type CHECK (rate_type IN ('automatic', 'manual')), "
            . "CONSTRAINT chk_expense_conversions_positive_amount CHECK (converted_amount ~ '^[0-9]+$' AND converted_amount ~ '[1-9]'), "
            . 'CONSTRAINT chk_expense_conversions_positive_version CHECK (version > 0), '
            . 'CONSTRAINT chk_expense_conversions_supersession_time CHECK (superseded_at IS NULL OR superseded_at >= calculated_at), '
            . 'CONSTRAINT chk_expense_conversions_not_self_superseding CHECK (supersedes_conversion_id IS NULL OR supersedes_conversion_id <> id), '
            . "CONSTRAINT chk_expense_conversions_provenance CHECK ((rate_type = 'automatic' AND provider IS NOT NULL AND provider <> '' AND (requested_provider IS NULL OR requested_provider <> '') AND (NOT provider_fallback_used OR requested_provider IS NOT NULL)) OR (rate_type = 'manual' AND exchange_rate_id IS NULL AND provider IS NULL AND requested_provider IS NULL AND provider_fallback_used = FALSE))"
            . ')',
        );
        $this->addSql(
            'CREATE UNIQUE INDEX uniq_expense_conversions_version ON expense_conversions '
            . '(family_id, expense_id, target_currency, version)',
        );
        $this->addSql(
            'CREATE UNIQUE INDEX uniq_expense_conversions_scope_id ON expense_conversions '
            . '(family_id, expense_id, target_currency, id)',
        );
        $this->addSql(
            'CREATE UNIQUE INDEX uniq_expense_conversions_current ON expense_conversions '
            . '(family_id, expense_id, target_currency) WHERE superseded_at IS NULL',
        );
        $this->addSql(
            'ALTER TABLE expense_conversions ADD CONSTRAINT fk_expense_conversions_family '
            . 'FOREIGN KEY (family_id) REFERENCES families (id) ON DELETE CASCADE',
        );
        $this->addSql(
            'ALTER TABLE expense_conversions ADD CONSTRAINT fk_expense_conversions_expense '
            . 'FOREIGN KEY (family_id, expense_id) REFERENCES expenses (family_id, id) ON DELETE CASCADE',
        );
        $this->addSql(
            'ALTER TABLE expense_conversions ADD CONSTRAINT fk_expense_conversions_exchange_rate '
            . 'FOREIGN KEY (exchange_rate_id) REFERENCES exchange_rates (id) ON DELETE SET NULL',
        );
        $this->addSql(
            'ALTER TABLE expense_conversions ADD CONSTRAINT fk_expense_conversions_supersedes '
            . 'FOREIGN KEY (family_id, expense_id, target_currency, supersedes_conversion_id) '
            . 'REFERENCES expense_conversions (family_id, expense_id, target_currency, id)',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE expense_conversions');
    }
}