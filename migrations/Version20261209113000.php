<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209113000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add optimistic versioning to expenses.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE expenses ADD version INT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE expenses DROP version');
    }
}
