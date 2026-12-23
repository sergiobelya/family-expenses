<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223015100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Replace the global undelivered outcome index with a scoped lookup index.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<SQL
CREATE INDEX idx_command_executions_undelivered_by_command_user_family
ON command_executions (command_type, (request_payload ->> 'requested_by_user_id'), (request_payload ->> 'family_id'), completed_at)
WHERE completed_at IS NOT NULL AND delivered_at IS NULL
SQL,
        );
        $this->addSql('DROP INDEX idx_command_executions_undelivered');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_command_executions_undelivered_by_command_user_family');
        $this->addSql(
            'CREATE INDEX idx_command_executions_undelivered ON command_executions (completed_at) '
            . 'WHERE completed_at IS NOT NULL AND delivered_at IS NULL',
        );
    }
}
