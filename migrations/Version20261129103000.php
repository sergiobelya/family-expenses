<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129103000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist immutable expense save attempt snapshots for recovery.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE expense_save_attempts ADD snapshot JSON NOT NULL DEFAULT '{}'::json");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE expense_save_attempts DROP snapshot');
    }
}
