<?php

namespace App\Tests\Unit\Expense\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Expense\Domain\Entity\ExpenseConversion;
use App\Expense\Domain\Exception\ExpenseConversionValidationError;
use App\Expense\Domain\Exception\InvalidExpenseConversionException;
use App\Expense\Domain\Repository\ExpenseConversionRepositoryInterface;
use App\Expense\Domain\ValueObject\ExpenseConversionId;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use App\Expense\Infrastructure\Persistence\Doctrine\Repository\DbalExpenseConversionRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class DbalExpenseConversionRepositoryTest extends TestCase
{
    public function testPersistsFirstVersionWithExactAmountsAndRateSnapshot(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn(callable $callback): mixed => $callback());
        $connection->expects(self::once())
            ->method('fetchOne')
            ->with(
                self::stringContains('FOR NO KEY UPDATE'),
                [
                    'family_id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1',
                    'expense_id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d2',
                ],
            )
            ->willReturn('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d2');
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->with(self::stringContains('ORDER BY version DESC LIMIT 1 FOR UPDATE'), self::anything())
            ->willReturn(false);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(
                self::stringContains('INSERT INTO expense_conversions'),
                self::callback(
                    static fn(array $parameters): bool
                    => $parameters['rate_used'] === '1.234567890123456789'
                    && $parameters['converted_amount'] === '12345678901234567890'
                    && $parameters['calculated_at'] === '2026-12-07 10:00:00.123456'
                    && $parameters['version'] === 1
                    && $parameters['supersedes_conversion_id'] === null
                    && $parameters['exchange_rate_id'] === null
                    && $parameters['provider_fallback_used'] === false
                    && $parameters['rate_type'] === 'automatic',
                ),
                ['provider_fallback_used' => ParameterType::BOOLEAN],
            )
            ->willReturn(1);

        $conversion = $this->createConversion(
            rateUsed: ExchangeRateValue::fromString('1.234567890123456789'),
            convertedAmount: MoneyAmount::fromMinorUnits('12345678901234567890', CurrencyCode::fromString('USD')),
            calculatedAt: new DateTimeImmutable('2026-12-07T10:00:00.123456+00:00'),
        );
        $saved = $this->repository($connection)->saveNewVersion($conversion);

        self::assertSame(1, $saved->getVersion());
        self::assertNull($saved->getSupersedesConversionId());
        self::assertSame('12345678901234567890', $saved->getConvertedAmount()->getMinorUnits());
    }

    public function testAtomicallyReplacesTheCurrentTargetVersionWithoutUpdatingExpenseData(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn(callable $callback): mixed => $callback());
        $connection->method('fetchOne')->willReturn('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d2');
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->willReturn([
                'id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d3',
                'version' => '1',
                'calculated_at' => '2026-12-07 10:00:00',
                'superseded_at' => null,
            ]);
        $statements = [];
        $connection->expects(self::exactly(2))
            ->method('executeStatement')
            ->willReturnCallback(static function (string $sql, array $parameters) use (&$statements): int {
                $statements[] = [$sql, $parameters];

                return 1;
            });

        $replacement = $this->createConversion(
            id: ExpenseConversionId::fromString('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d4'),
            calculatedAt: new DateTimeImmutable('2026-12-08T12:00:00.123456+00:00'),
        );
        $saved = $this->repository($connection)->saveNewVersion($replacement);

        self::assertSame(2, $saved->getVersion());
        self::assertSame('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d3', (string) $saved->getSupersedesConversionId());
        self::assertStringContainsString('UPDATE expense_conversions SET superseded_at', $statements[0][0]);
        self::assertStringContainsString('INSERT INTO expense_conversions', $statements[1][0]);
        self::assertSame('2026-12-08 12:00:00.123456', $statements[0][1]['superseded_at']);
        self::assertSame('2026-12-08 12:00:00.123456', $statements[1][1]['calculated_at']);
        self::assertSame(2, $statements[1][1]['version']);
        self::assertSame('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d3', $statements[1][1]['supersedes_conversion_id']);
        self::assertStringNotContainsString('UPDATE expenses', $statements[0][0] . $statements[1][0]);
    }

    public function testBulkSupersessionRejectsTimestampOlderThanAnyCurrentConversion(): void
    {
        $familyId = FamilyId::fromString('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1');
        $expenseId = ExpenseId::fromString('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d2');
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn(callable $callback): mixed => $callback());
        $connection->expects(self::once())
            ->method('fetchOne')
            ->with(self::stringContains('FOR NO KEY UPDATE'), self::anything())
            ->willReturn((string) $expenseId);
        $connection->expects(self::once())
            ->method('fetchFirstColumn')
            ->with(self::stringContains('superseded_at IS NULL FOR UPDATE'), self::anything())
            ->willReturn(['2026-12-07 10:00:00.123456']);
        $connection->expects(self::never())->method('executeStatement');

        $this->expectException(InvalidExpenseConversionException::class);
        $this->expectExceptionMessage(ExpenseConversionValidationError::INVALID_SUPERSESSION_TIME->value);
        $this->repository($connection)->supersedeAllActiveForExpense(
            $familyId,
            $expenseId,
            new DateTimeImmutable('2026-12-07T10:00:00.123455+00:00'),
        );
    }

    public function testFindsOnlyTheActiveConversionForTheExactFamilyCurrencyPair(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->with(
                self::logicalAnd(
                    self::stringContains('c.family_id = :family_id'),
                    self::stringContains('c.source_currency = :source_currency AND c.target_currency = :target_currency'),
                    self::stringContains('c.superseded_at IS NULL AND e.deleted_at IS NULL'),
                    self::stringContains('ORDER BY c.version DESC LIMIT 1'),
                ),
                [
                    'family_id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1',
                    'expense_id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d2',
                    'source_currency' => 'EUR',
                    'target_currency' => 'USD',
                ],
            )
            ->willReturn($this->row());

        $conversion = $this->repository($connection)->findLatestApplicable(
            FamilyId::fromString('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1'),
            ExpenseId::fromString('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d2'),
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
        );

        self::assertNotNull($conversion);
        self::assertSame(2, $conversion->getVersion());
        self::assertSame('2.5', (string) $conversion->getRateUsed());
        self::assertSame('1500', $conversion->getConvertedAmount()->getMinorUnits());
        self::assertSame('ECB', $conversion->getProvider());
        self::assertSame('ecb', $conversion->getRequestedProvider());
        self::assertFalse($conversion->isSuperseded());
    }

    public function testSupersedesActiveConversionWithoutCreatingAReplacement(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn(callable $callback): mixed => $callback());
        $connection->method('fetchOne')->willReturn('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d2');
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->willReturn([
                'id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d3',
                'calculated_at' => '2026-12-07 10:00:00',
            ]);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(
                self::stringContains('UPDATE expense_conversions SET superseded_at'),
                self::callback(
                    static fn(array $parameters): bool
                    => $parameters['id'] === '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d3'
                    && $parameters['family_id'] === '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1'
                    && $parameters['target_currency'] === 'USD',
                ),
            )
            ->willReturn(1);

        $this->repository($connection)->supersedeActiveForTargetCurrency(
            FamilyId::fromString('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1'),
            ExpenseId::fromString('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d2'),
            CurrencyCode::fromString('USD'),
            new DateTimeImmutable('2026-12-08T12:00:00+00:00'),
        );
    }

    public function testRejectsOlderCalculationWithinTheSameSecond(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn(callable $callback): mixed => $callback());
        $connection->method('fetchOne')->willReturn('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d2');
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->willReturn([
                'id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d3',
                'version' => '1',
                'calculated_at' => '2026-12-07 10:00:00.900000',
                'superseded_at' => null,
            ]);
        $connection->expects(self::never())->method('executeStatement');

        $this->expectException(InvalidExpenseConversionException::class);
        $this->expectExceptionMessage(ExpenseConversionValidationError::INVALID_SUPERSESSION_TIME->value);

        $this->repository($connection)->saveNewVersion($this->createConversion(
            calculatedAt: new DateTimeImmutable('2026-12-07T10:00:00.100000+00:00'),
        ));
    }

    public function testRejectsCalculationOlderThanSupersessionTime(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn(callable $callback): mixed => $callback());
        $connection->method('fetchOne')->willReturn('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d2');
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->willReturn([
                'id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d3',
                'version' => '1',
                'calculated_at' => '2026-12-07 10:00:00.100000',
                'superseded_at' => '2026-12-07 10:00:02.000000',
            ]);
        $connection->expects(self::never())->method('executeStatement');

        $this->expectException(InvalidExpenseConversionException::class);
        $this->expectExceptionMessage(ExpenseConversionValidationError::INVALID_SUPERSESSION_TIME->value);

        $this->repository($connection)->saveNewVersion($this->createConversion(
            calculatedAt: new DateTimeImmutable('2026-12-07T10:00:01.500000+00:00'),
        ));
    }

    private function repository(Connection $connection): ExpenseConversionRepositoryInterface
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('flush');

        return new DbalExpenseConversionRepository($connection, $entityManager);
    }

    private function createConversion(
        ?ExpenseConversionId $id = null,
        ?DateTimeImmutable $calculatedAt = null,
        ?ExchangeRateValue $rateUsed = null,
        ?MoneyAmount $convertedAmount = null,
    ): ExpenseConversion {
        return ExpenseConversion::create(
            familyId: FamilyId::fromString('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1'),
            expenseId: ExpenseId::fromString('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d2'),
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('USD'),
            exchangeRateId: null,
            rateUsed: $rateUsed ?? ExchangeRateValue::fromString('1.25'),
            rateDate: new DateTimeImmutable('2026-12-06'),
            provider: 'ECB',
            requestedProvider: 'ecb',
            providerFallbackUsed: false,
            rateType: ExpenseConversionRateType::AUTOMATIC,
            convertedAmount: $convertedAmount ?? MoneyAmount::fromDecimal('15', CurrencyCode::fromString('USD')),
            calculatedAt: $calculatedAt ?? new DateTimeImmutable('2026-12-07T10:00:00+00:00'),
            id: $id,
        );
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        return [
            'id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d4',
            'family_id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1',
            'expense_id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d2',
            'source_currency' => 'EUR',
            'target_currency' => 'USD',
            'exchange_rate_id' => null,
            'rate_used' => '2.5',
            'rate_date' => '2026-12-06',
            'provider' => 'ECB',
            'requested_provider' => 'ecb',
            'provider_fallback_used' => false,
            'rate_type' => 'automatic',
            'converted_amount' => '1500',
            'calculated_at' => '2026-12-07 10:00:00',
            'version' => '2',
            'supersedes_conversion_id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d3',
            'superseded_at' => null,
        ];
    }
}
