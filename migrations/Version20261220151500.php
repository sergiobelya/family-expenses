<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

final class Version20261220151500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add durable expense reports, rate choices, and generated results.';
    }

    public function up(Schema $schema): void
    {
        // expense_reports
        $expenseReportsSql = <<<SQL
CREATE TABLE expense_reports (
    id UUID NOT NULL,
    family_id UUID NOT NULL,
    created_by_user_id UUID NOT NULL,
    status VARCHAR(16) NOT NULL,
    revision INT NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    reporting_currency VARCHAR(3) NOT NULL,
    timezone VARCHAR(64) NOT NULL,
    rate_provider_id VARCHAR(100) DEFAULT NULL,
    time_grouping VARCHAR(16) NOT NULL,
    group_by_store BOOLEAN NOT NULL,
    group_by_category BOOLEAN NOT NULL,
    created_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
    updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
    generation_started_at TIMESTAMP(6) WITHOUT TIME ZONE DEFAULT NULL,
    completed_at TIMESTAMP(6) WITHOUT TIME ZONE DEFAULT NULL,
    failure_reason VARCHAR(40) DEFAULT NULL,
    converted_subtotal_minor_units NUMERIC DEFAULT NULL,
    expense_count INT DEFAULT NULL,
    unconverted_expense_count INT DEFAULT NULL,
    PRIMARY KEY (id),
    CONSTRAINT chk_expense_reports_period CHECK (period_start <= period_end),
    CONSTRAINT chk_expense_reports_revision CHECK (revision > 0),
    CONSTRAINT chk_expense_reports_status CHECK (status IN ('draft', 'generating', 'generated', 'failed')),
    CONSTRAINT chk_expense_reports_time_grouping CHECK (time_grouping IN ('entire_period', 'month', 'week', 'day')),
    CONSTRAINT chk_expense_reports_failure_reason CHECK (failure_reason IS NULL OR failure_reason IN ('processing_failed', 'access_revoked', 'family_settings_changed')),
    CONSTRAINT chk_expense_reports_provider CHECK (rate_provider_id IS NULL OR rate_provider_id <> ''),
    CONSTRAINT chk_expense_reports_summary CHECK (
        converted_subtotal_minor_units IS NULL OR
        (converted_subtotal_minor_units >= 0 AND converted_subtotal_minor_units = TRUNC(converted_subtotal_minor_units))
    ),
    CONSTRAINT chk_expense_reports_lifecycle CHECK (
        (status = 'draft' AND generation_started_at IS NULL AND completed_at IS NULL AND failure_reason IS NULL
            AND converted_subtotal_minor_units IS NULL AND expense_count IS NULL AND unconverted_expense_count IS NULL) OR
        (status = 'generating' AND generation_started_at IS NOT NULL AND completed_at IS NULL AND failure_reason IS NULL
            AND converted_subtotal_minor_units IS NULL AND expense_count IS NULL AND unconverted_expense_count IS NULL) OR
        (status = 'generated' AND generation_started_at IS NOT NULL AND completed_at IS NOT NULL AND failure_reason IS NULL
            AND converted_subtotal_minor_units IS NOT NULL AND expense_count IS NOT NULL AND expense_count >= 0
            AND unconverted_expense_count IS NOT NULL AND unconverted_expense_count BETWEEN 0 AND expense_count) OR
        (status = 'failed' AND generation_started_at IS NOT NULL AND completed_at IS NOT NULL AND failure_reason IS NOT NULL
            AND converted_subtotal_minor_units IS NULL AND expense_count IS NULL AND unconverted_expense_count IS NULL)
    ),
    CONSTRAINT chk_expense_reports_completion_time CHECK (completed_at IS NULL OR completed_at >= generation_started_at),
    UNIQUE (family_id, id)
)
SQL;
        $this->addSql($expenseReportsSql);

        $this->addSql(<<<SQL
CREATE INDEX idx_expense_reports_owner_created_at ON expense_reports
    (family_id, created_by_user_id, created_at DESC, id DESC)
SQL);

        $this->addSql(<<<SQL
ALTER TABLE expense_reports ADD CONSTRAINT fk_expense_reports_family
    FOREIGN KEY (family_id) REFERENCES families (id) ON DELETE CASCADE
SQL
        );

        $this->addSql(<<<SQL
ALTER TABLE expense_reports ADD CONSTRAINT fk_expense_reports_creator
    FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE RESTRICT
SQL
        );

        // expense_report_rate_choices
        $expenseReportRateChoicesSql = <<<SQL
CREATE TABLE expense_report_rate_choices (
    family_id UUID NOT NULL,
    report_id UUID NOT NULL,
    source_currency VARCHAR(3) NOT NULL,
    target_currency VARCHAR(3) NOT NULL,
    choice_type VARCHAR(16) NOT NULL,
    manual_rate NUMERIC DEFAULT NULL,
    CONSTRAINT chk_expense_report_rate_choices_distinct_currencies CHECK (source_currency <> target_currency),
    CONSTRAINT chk_expense_report_rate_choices_type CHECK (choice_type IN ('automatic', 'manual', 'unconverted')),
    CONSTRAINT chk_expense_report_rate_choices_manual_rate CHECK (
        (choice_type = 'manual' AND manual_rate IS NOT NULL AND manual_rate > 0)
        OR (choice_type <> 'manual' AND manual_rate IS NULL)
    ),
    PRIMARY KEY (report_id, source_currency, target_currency),
    FOREIGN KEY (family_id, report_id) REFERENCES expense_reports (family_id, id) ON DELETE CASCADE
)
SQL;
        $this->addSql($expenseReportRateChoicesSql);

        // expense_report_rows
        $expenseReportRowsSql = <<<SQL
CREATE TABLE expense_report_rows (
    family_id UUID NOT NULL,
    report_id UUID NOT NULL,
    row_number INT NOT NULL,
    bucket_start DATE DEFAULT NULL,
    bucket_end DATE DEFAULT NULL,
    store_id UUID DEFAULT NULL,
    store_name TEXT DEFAULT NULL,
    category_id UUID DEFAULT NULL,
    category_name TEXT DEFAULT NULL,
    amount_minor_units NUMERIC NOT NULL,
    unconverted_expense_count INT NOT NULL,
    CONSTRAINT chk_expense_report_rows_number CHECK (row_number >= 0),
    CONSTRAINT chk_expense_report_rows_bucket CHECK (
        (bucket_start IS NULL AND bucket_end IS NULL) OR
        (bucket_start IS NOT NULL AND bucket_end IS NOT NULL AND bucket_start <= bucket_end)
    ),
    CONSTRAINT chk_expense_report_rows_store_snapshot CHECK ((store_id IS NULL) = (store_name IS NULL)),
    CONSTRAINT chk_expense_report_rows_category_snapshot CHECK ((category_id IS NULL) = (category_name IS NULL)),
    CONSTRAINT chk_expense_report_rows_amount CHECK (amount_minor_units >= 0 AND amount_minor_units = TRUNC(amount_minor_units)),
    CONSTRAINT chk_expense_report_rows_unconverted_count CHECK (unconverted_expense_count >= 0),
    PRIMARY KEY (report_id, row_number),
    FOREIGN KEY (family_id, report_id) REFERENCES expense_reports (family_id, id) ON DELETE CASCADE
)
SQL;
        $this->addSql($expenseReportRowsSql);

        // expense_report_rate_details
        $expenseReportRateDetailsSql = <<<SQL
CREATE TABLE expense_report_rate_details (
    family_id UUID NOT NULL,
    report_id UUID NOT NULL,
    detail_number INT NOT NULL,
    source_currency VARCHAR(3) NOT NULL,
    target_currency VARCHAR(3) NOT NULL,
    rate_used NUMERIC NOT NULL,
    rate_date DATE DEFAULT NULL,
    provider VARCHAR(100) DEFAULT NULL,
    requested_provider VARCHAR(100) DEFAULT NULL,
    provider_fallback_used BOOLEAN NOT NULL,
    rate_basis VARCHAR(32) NOT NULL,
    rate_type VARCHAR(16) NOT NULL,
    CONSTRAINT chk_expense_report_rate_details_number CHECK (detail_number >= 0),
    CONSTRAINT chk_expense_report_rate_details_distinct_currencies CHECK (source_currency <> target_currency),
    CONSTRAINT chk_expense_report_rate_details_positive_rate CHECK (rate_used > 0),
    CONSTRAINT chk_expense_report_rate_details_basis CHECK (rate_basis IN ('saved', 'automatic_historical', 'current_rate_fallback', 'manual_override')),
    CONSTRAINT chk_expense_report_rate_details_type CHECK (rate_type IN ('automatic', 'manual')),
    CONSTRAINT chk_expense_report_rate_details_provenance CHECK (
        (rate_type = 'automatic' AND provider IS NOT NULL AND provider <> ''
            AND (requested_provider IS NULL OR requested_provider <> '')
            AND (NOT provider_fallback_used OR requested_provider IS NOT NULL)) OR
        (rate_type = 'manual' AND provider IS NULL AND requested_provider IS NULL AND provider_fallback_used = FALSE)
    ),
    PRIMARY KEY (report_id, detail_number),
    FOREIGN KEY (family_id, report_id) REFERENCES expense_reports (family_id, id) ON DELETE CASCADE
)
SQL;
        $this->addSql($expenseReportRateDetailsSql);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE expense_report_rate_details');
        $this->addSql('DROP TABLE expense_report_rows');
        $this->addSql('DROP TABLE expense_report_rate_choices');
        $this->addSql('DROP TABLE expense_reports');
    }
}
