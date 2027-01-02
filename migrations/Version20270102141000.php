<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102141000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist Telegram user display names for family join notifications.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD display_name TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users DROP display_name');
    }
}