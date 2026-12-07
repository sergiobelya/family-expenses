<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207164000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add historical exchange-rate and confirmed-miss caches.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE TABLE exchange_rates ('
            . 'id UUID NOT NULL, '
            . 'source_currency VARCHAR(3) NOT NULL, '
            . 'target_currency VARCHAR(3) NOT NULL, '
            . 'rate NUMERIC NOT NULL, '
            . 'requested_rate_date DATE NOT NULL, '
            . 'rate_date DATE NOT NULL, '
            . 'published_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, '
            . 'requested_provider VARCHAR(100) DEFAULT NULL, '
            . 'provider VARCHAR(100) NOT NULL, '
            . 'retrieved_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, '
            . 'method VARCHAR(16) DEFAULT NULL, PRIMARY KEY (id), '
            . 'CONSTRAINT chk_exchange_rates_positive_rate CHECK (rate > 0), '
            . "CONSTRAINT chk_exchange_rates_method CHECK (method IS NULL OR method IN ('direct', 'cross_rate')), "
            . "CONSTRAINT chk_exchange_rates_provider CHECK (provider <> '' AND (requested_provider IS NULL OR requested_provider <> ''))"
            . ')',
        );
        $this->addSql(
            'CREATE UNIQUE INDEX uniq_exchange_rates_provider_lookup ON exchange_rates '
            . '(requested_provider, source_currency, target_currency, requested_rate_date) '
            . 'WHERE requested_provider IS NOT NULL',
        );
        $this->addSql(
            'CREATE UNIQUE INDEX uniq_exchange_rates_blended_lookup ON exchange_rates '
            . '(source_currency, target_currency, requested_rate_date) WHERE requested_provider IS NULL',
        );

        $this->addSql(
            'CREATE TABLE exchange_rate_lookup_misses ('
            . 'id UUID NOT NULL, '
            . 'requested_provider VARCHAR(100) DEFAULT NULL, '
            . 'source_currency VARCHAR(3) NOT NULL, '
            . 'target_currency VARCHAR(3) NOT NULL, '
            . 'requested_rate_date DATE NOT NULL, '
            . 'checked_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, '
            . 'expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, '
            . 'PRIMARY KEY (id), CONSTRAINT chk_exchange_rate_misses_expiry CHECK (expires_at > checked_at), '
            . "CONSTRAINT chk_exchange_rate_misses_provider CHECK (requested_provider IS NULL OR requested_provider <> '')"
            . ')',
        );
        $this->addSql(
            'CREATE UNIQUE INDEX uniq_exchange_rate_misses_provider_lookup ON exchange_rate_lookup_misses '
            . '(requested_provider, source_currency, target_currency, requested_rate_date) '
            . 'WHERE requested_provider IS NOT NULL',
        );
        $this->addSql(
            'CREATE UNIQUE INDEX uniq_exchange_rate_misses_blended_lookup ON exchange_rate_lookup_misses '
            . '(source_currency, target_currency, requested_rate_date) WHERE requested_provider IS NULL',
        );
        $this->addSql('CREATE INDEX idx_exchange_rate_misses_expires_at ON exchange_rate_lookup_misses (expires_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE exchange_rate_lookup_misses');
        $this->addSql('DROP TABLE exchange_rates');
    }
}
