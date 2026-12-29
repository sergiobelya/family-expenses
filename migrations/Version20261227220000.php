<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add monotonic Telegram private-chat fencing tokens.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE telegram_chat_fence (
    chat_id BIGINT NOT NULL,
    token BIGINT NOT NULL,
    PRIMARY KEY (chat_id),
    CONSTRAINT chk_telegram_chat_fence_chat CHECK (chat_id > 0),
    CONSTRAINT chk_telegram_chat_fence_token CHECK (token > 0)
)
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE telegram_chat_fence');
    }
}
