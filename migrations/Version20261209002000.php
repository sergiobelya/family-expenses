<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209002000 extends AbstractMigration
{
    private const string LEGACY_RATE_COMMAND = 'App\\Currency\\Application\\RateResolution\\ResolveExchangeRateMessage';

    public function getDescription(): string
    {
        return 'Replace the PHP class name used as the exchange-rate command type with its stable protocol identifier.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "UPDATE outbox_messages SET message_type = 'rates.resolve' "
            . "WHERE message_kind = 'application_command' AND message_type = '" . self::LEGACY_RATE_COMMAND . "'",
        );
        $this->addSql(
            "UPDATE outbox_inbox_messages SET message_type = 'rates.resolve' "
            . "WHERE message_kind = 'application_command' AND message_type = '" . self::LEGACY_RATE_COMMAND . "'",
        );
        $this->addSql(
            "UPDATE command_executions SET command_type = 'rates.resolve' "
            . "WHERE command_type = '" . self::LEGACY_RATE_COMMAND . "'",
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            "UPDATE outbox_messages SET message_type = '" . self::LEGACY_RATE_COMMAND . "' "
            . "WHERE message_kind = 'application_command' AND message_type = 'rates.resolve'",
        );
        $this->addSql(
            "UPDATE outbox_inbox_messages SET message_type = '" . self::LEGACY_RATE_COMMAND . "' "
            . "WHERE message_kind = 'application_command' AND message_type = 'rates.resolve'",
        );
        $this->addSql(
            "UPDATE command_executions SET command_type = '" . self::LEGACY_RATE_COMMAND . "' "
            . "WHERE command_type = 'rates.resolve'",
        );
    }
}