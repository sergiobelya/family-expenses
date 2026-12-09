<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209193000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Make the family exchange-rate provider optional.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE families ALTER default_exchange_rate_provider DROP NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE families SET default_exchange_rate_provider = 'NBP' WHERE default_exchange_rate_provider IS NULL");
        $this->addSql('ALTER TABLE families ALTER default_exchange_rate_provider SET NOT NULL');
    }
}