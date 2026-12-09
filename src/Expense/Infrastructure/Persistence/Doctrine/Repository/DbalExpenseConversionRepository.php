<?php

namespace App\Expense\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Currency\Domain\ValueObject\ExchangeRateId;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Expense\Domain\Entity\ExpenseConversion;
use App\Expense\Domain\Exception\ExpenseConversionValidationError;
use App\Expense\Domain\Exception\InvalidExpenseConversionException;
use App\Expense\Domain\Repository\ExpenseConversionRepositoryInterface;
use App\Expense\Domain\ValueObject\ExpenseConversionId;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final readonly class DbalExpenseConversionRepository implements ExpenseConversionRepositoryInterface
{
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
    ) {}

    #[\Override]
    public function findLatestApplicable(
        FamilyId $familyId,
        ExpenseId $expenseId,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
    ): ?ExpenseConversion {
        $row = $this->connection->fetchAssociative(
            'SELECT c.id, c.family_id, c.expense_id, c.source_currency, c.target_currency, c.exchange_rate_id, '
            . 'c.rate_used, c.rate_date, c.provider, c.requested_provider, c.provider_fallback_used, c.rate_type, '
            . 'c.converted_amount, c.calculated_at, c.version, c.supersedes_conversion_id, c.superseded_at '
            . 'FROM expense_conversions c '
            . 'INNER JOIN expenses e ON e.family_id = c.family_id AND e.id = c.expense_id '
            . 'WHERE c.family_id = :family_id AND c.expense_id = :expense_id '
            . 'AND c.source_currency = :source_currency AND c.target_currency = :target_currency '
            . 'AND c.superseded_at IS NULL AND e.deleted_at IS NULL '
            . 'ORDER BY c.version DESC LIMIT 1',
            [
                'family_id' => (string) $familyId,
                'expense_id' => (string) $expenseId,
                'source_currency' => (string) $sourceCurrency,
                'target_currency' => (string) $targetCurrency,
            ],
        );

        return $row === false ? null : $this->mapRow($row);
    }

    #[\Override]
    public function saveNewVersion(ExpenseConversion $conversion): ExpenseConversion
    {
        $this->entityManager->flush();

        return $this->connection->transactional(function () use ($conversion): ExpenseConversion {
            $this->lockExpense($conversion->getFamilyId(), $conversion->getExpenseId());

            $latest = $this->connection->fetchAssociative(
                'SELECT id, version, calculated_at, superseded_at FROM expense_conversions '
                . 'WHERE family_id = :family_id AND expense_id = :expense_id AND target_currency = :target_currency '
                . 'ORDER BY version DESC LIMIT 1 FOR UPDATE',
                $this->targetParameters(
                    $conversion->getFamilyId(),
                    $conversion->getExpenseId(),
                    $conversion->getTargetCurrency(),
                ),
            );

            $version = $latest === false ? 1 : (int) $latest['version'] + 1;
            $supersedesId = $latest === false ? null : ExpenseConversionId::fromString((string) $latest['id']);
            if ($latest !== false) {
                $calculatedAt = $conversion->getCalculatedAt();
                $latestCalculatedAt = $this->parseDateTime((string) $latest['calculated_at']);
                $latestSupersededAt = $latest['superseded_at'] === null
                    ? null
                    : $this->parseDateTime((string) $latest['superseded_at']);

                if (
                    $calculatedAt < $latestCalculatedAt
                    || ($latestSupersededAt !== null && $calculatedAt < $latestSupersededAt)
                ) {
                    throw new InvalidExpenseConversionException(
                        ExpenseConversionValidationError::INVALID_SUPERSESSION_TIME,
                    );
                }
            }
            $conversion->assignVersion($version, $supersedesId);

            if ($latest !== false && $latest['superseded_at'] === null) {
                $this->connection->executeStatement(
                    'UPDATE expense_conversions SET superseded_at = :superseded_at '
                    . 'WHERE id = :id AND family_id = :family_id AND expense_id = :expense_id '
                    . 'AND target_currency = :target_currency AND superseded_at IS NULL',
                    [
                        'superseded_at' => $this->formatDateTime($conversion->getCalculatedAt()),
                        'id' => (string) $supersedesId,
                        ...$this->targetParameters(
                            $conversion->getFamilyId(),
                            $conversion->getExpenseId(),
                            $conversion->getTargetCurrency(),
                        ),
                    ],
                );
            }

            $this->insert($conversion);

            return $conversion;
        });
    }

    #[\Override]
    public function supersedeActiveForTargetCurrency(
        FamilyId $familyId,
        ExpenseId $expenseId,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $supersededAt,
    ): void {
        $this->connection->transactional(function () use ($familyId, $expenseId, $targetCurrency, $supersededAt): void {
            $this->lockExpense($familyId, $expenseId);

            $current = $this->connection->fetchAssociative(
                'SELECT id, calculated_at FROM expense_conversions '
                . 'WHERE family_id = :family_id AND expense_id = :expense_id AND target_currency = :target_currency '
                . 'AND superseded_at IS NULL ORDER BY version DESC LIMIT 1 FOR UPDATE',
                $this->targetParameters($familyId, $expenseId, $targetCurrency),
            );
            if ($current === false) {
                return;
            }
            if ($supersededAt < $this->parseDateTime((string) $current['calculated_at'])) {
                throw new InvalidExpenseConversionException(ExpenseConversionValidationError::INVALID_SUPERSESSION_TIME);
            }

            $this->connection->executeStatement(
                'UPDATE expense_conversions SET superseded_at = :superseded_at '
                . 'WHERE id = :id AND family_id = :family_id AND expense_id = :expense_id '
                . 'AND target_currency = :target_currency AND superseded_at IS NULL',
                [
                    'superseded_at' => $this->formatDateTime($supersededAt),
                    'id' => (string) $current['id'],
                    ...$this->targetParameters($familyId, $expenseId, $targetCurrency),
                ],
            );
        });
    }

    #[\Override]
    public function supersedeAllActiveForExpense(
        FamilyId $familyId,
        ExpenseId $expenseId,
        DateTimeImmutable $supersededAt,
    ): void {
        $this->connection->transactional(function () use ($familyId, $expenseId, $supersededAt): void {
            $this->lockExpense($familyId, $expenseId);
            $currentTimestamps = $this->connection->fetchFirstColumn(
                'SELECT calculated_at FROM expense_conversions '
                . 'WHERE family_id = :family_id AND expense_id = :expense_id AND superseded_at IS NULL FOR UPDATE',
                [
                    'family_id' => (string) $familyId,
                    'expense_id' => (string) $expenseId,
                ],
            );
            foreach ($currentTimestamps as $calculatedAt) {
                if ($supersededAt < $this->parseDateTime((string) $calculatedAt)) {
                    throw new InvalidExpenseConversionException(ExpenseConversionValidationError::INVALID_SUPERSESSION_TIME);
                }
            }
            $this->connection->executeStatement(
                'UPDATE expense_conversions SET superseded_at = :superseded_at '
                . 'WHERE family_id = :family_id AND expense_id = :expense_id AND superseded_at IS NULL',
                [
                    'superseded_at' => $this->formatDateTime($supersededAt),
                    'family_id' => (string) $familyId,
                    'expense_id' => (string) $expenseId,
                ],
            );
        });
    }

    private function lockExpense(FamilyId $familyId, ExpenseId $expenseId): void
    {
        $expense = $this->connection->fetchOne(
            'SELECT id FROM expenses WHERE family_id = :family_id AND id = :expense_id AND deleted_at IS NULL '
            . 'FOR NO KEY UPDATE',
            [
                'family_id' => (string) $familyId,
                'expense_id' => (string) $expenseId,
            ],
        );
        if ($expense === false) {
            throw new RuntimeException('Cannot change a conversion for a missing family-scoped expense.');
        }
    }

    private function insert(ExpenseConversion $conversion): void
    {
        $this->connection->executeStatement(
            'INSERT INTO expense_conversions '
            . '(id, family_id, expense_id, source_currency, target_currency, exchange_rate_id, rate_used, rate_date, '
            . 'provider, requested_provider, provider_fallback_used, rate_type, converted_amount, calculated_at, '
            . 'version, supersedes_conversion_id, superseded_at) '
            . 'VALUES (:id, :family_id, :expense_id, :source_currency, :target_currency, :exchange_rate_id, :rate_used, '
            . ':rate_date, :provider, :requested_provider, :provider_fallback_used, :rate_type, :converted_amount, '
            . ':calculated_at, :version, :supersedes_conversion_id, NULL)',
            [
                'id' => (string) $conversion->getId(),
                'family_id' => (string) $conversion->getFamilyId(),
                'expense_id' => (string) $conversion->getExpenseId(),
                'source_currency' => (string) $conversion->getSourceCurrency(),
                'target_currency' => (string) $conversion->getTargetCurrency(),
                'exchange_rate_id' => $conversion->getExchangeRateId() === null
                    ? null
                    : (string) $conversion->getExchangeRateId(),
                'rate_used' => (string) $conversion->getRateUsed(),
                'rate_date' => $conversion->getRateDate()->format('Y-m-d'),
                'provider' => $conversion->getProvider(),
                'requested_provider' => $conversion->getRequestedProvider(),
                'provider_fallback_used' => $conversion->isProviderFallbackUsed(),
                'rate_type' => $conversion->getRateType()->value,
                'converted_amount' => $conversion->getConvertedAmount()->getMinorUnits(),
                'calculated_at' => $this->formatDateTime($conversion->getCalculatedAt()),
                'version' => $conversion->getVersion(),
                'supersedes_conversion_id' => $conversion->getSupersedesConversionId() === null
                    ? null
                    : (string) $conversion->getSupersedesConversionId(),
            ],
            ['provider_fallback_used' => ParameterType::BOOLEAN],
        );
    }

    /** @return array<string, string> */
    private function targetParameters(
        FamilyId $familyId,
        ExpenseId $expenseId,
        CurrencyCode $targetCurrency,
    ): array {
        return [
            'family_id' => (string) $familyId,
            'expense_id' => (string) $expenseId,
            'target_currency' => (string) $targetCurrency,
        ];
    }

    /** @param array<string, mixed> $row */
    private function mapRow(array $row): ExpenseConversion
    {
        return ExpenseConversion::create(
            familyId: FamilyId::fromString((string) $row['family_id']),
            expenseId: ExpenseId::fromString((string) $row['expense_id']),
            sourceCurrency: CurrencyCode::fromString((string) $row['source_currency']),
            targetCurrency: CurrencyCode::fromString((string) $row['target_currency']),
            exchangeRateId: is_string($row['exchange_rate_id'])
                ? ExchangeRateId::fromString($row['exchange_rate_id'])
                : null,
            rateUsed: ExchangeRateValue::fromString((string) $row['rate_used']),
            rateDate: new DateTimeImmutable((string) $row['rate_date'], new DateTimeZone('UTC')),
            provider: is_string($row['provider']) ? $row['provider'] : null,
            requestedProvider: is_string($row['requested_provider']) ? $row['requested_provider'] : null,
            providerFallbackUsed: in_array($row['provider_fallback_used'], [true, 1, '1', 't', 'true'], true),
            rateType: ExpenseConversionRateType::from((string) $row['rate_type']),
            convertedAmount: MoneyAmount::fromMinorUnits(
                (string) $row['converted_amount'],
                CurrencyCode::fromString((string) $row['target_currency']),
            ),
            calculatedAt: $this->parseDateTime((string) $row['calculated_at']),
            id: ExpenseConversionId::fromString((string) $row['id']),
        )->restoreVersion(
            version: (int) $row['version'],
            supersedesConversionId: is_string($row['supersedes_conversion_id'])
                ? ExpenseConversionId::fromString($row['supersedes_conversion_id'])
                : null,
            supersededAt: is_string($row['superseded_at'])
                ? $this->parseDateTime($row['superseded_at'])
                : null,
        );
    }

    private function formatDateTime(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    private function parseDateTime(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
