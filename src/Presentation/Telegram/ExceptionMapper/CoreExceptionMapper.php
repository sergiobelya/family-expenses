<?php

namespace App\Presentation\Telegram\ExceptionMapper;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use Symfony\Component\Translation\TranslatableMessage;
use Throwable;

/**
 * Maps Core domain exceptions (InvalidValueException) to TranslatableMessage.
 *
 * Owns all ErrorType cases — no other mapper should handle InvalidValueException.
 */
final readonly class CoreExceptionMapper implements ExceptionMapperInterface
{
    #[\Override]
    public function supports(Throwable $exception): bool
    {
        return $exception instanceof InvalidValueException;
    }

    #[\Override]
    public function map(Throwable $exception): TranslatableMessage
    {
        if (!$exception instanceof InvalidValueException) {
            throw new \LogicException('CoreExceptionMapper received an unsupported exception.');
        }

        return match ($exception->errorType) {
            ErrorType::FAMILY_NAME_TOO_SHORT => new TranslatableMessage('settings.name_too_short'),
            ErrorType::FAMILY_NAME_TOO_LONG => new TranslatableMessage('settings.name_too_long'),
            ErrorType::CATALOG_NAME_INVALID => new TranslatableMessage('catalog.invalid_name'),
            ErrorType::CURRENCY_CODE_UNSUPPORTED => new TranslatableMessage('settings.invalid_currency'),
            ErrorType::EXCHANGE_RATE_VALUE_INVALID => new TranslatableMessage('expense.add.conversion.rate_invalid'),
            ErrorType::COUNTRY_CODE_INVALID => new TranslatableMessage('settings.invalid_country'),
            ErrorType::TIMEZONE_INVALID => new TranslatableMessage('settings.invalid_timezone'),
            ErrorType::MONEY_AMOUNT_INVALID_FORMAT => new TranslatableMessage('expense.amount.invalid_format'),
            ErrorType::MONEY_AMOUNT_NOT_POSITIVE => new TranslatableMessage('expense.amount.not_positive'),
            ErrorType::MONEY_AMOUNT_TOO_LARGE => new TranslatableMessage(
                'expense.amount.too_large',
                ['%{maxAmount}' => number_format($exception->properties['maxAmount'] ?? 100_000_000, 0, '.', ',')],
            ),
            ErrorType::MONEY_AMOUNT_TOO_PRECISE => new TranslatableMessage(
                'expense.amount.too_precise',
                [
                    '%{precision}' => $exception->properties['maxPrecision'] ?? 2,
                    '%count%' => $exception->properties['maxPrecision'] ?? 2,
                ],
            ),
            ErrorType::MONEY_AMOUNT_TOO_PRECISE_ZERO => new TranslatableMessage('expense.amount.too_precise_zero'),
            ErrorType::EXPENSE_ALLOCATION_EMPTY => new TranslatableMessage('expense.add.split.error.empty'),
            ErrorType::EXPENSE_ALLOCATION_LIMIT_EXCEEDED => new TranslatableMessage('expense.add.split.error.limit'),
            ErrorType::EXPENSE_ALLOCATION_INVALID_AMOUNT => new TranslatableMessage('expense.add.split.error.incomplete'),
            ErrorType::EXPENSE_ALLOCATION_DUPLICATE_CATEGORY => new TranslatableMessage('expense.add.split.error.duplicate'),
            ErrorType::EXPENSE_ALLOCATION_TOTAL_EXCEEDED => new TranslatableMessage('expense.add.split.error.over'),
            ErrorType::EXPENSE_ALLOCATION_TOTAL_MISMATCH => new TranslatableMessage('expense.add.split.error.mismatch'),
            ErrorType::PURCHASE_DATE_IN_FUTURE => new TranslatableMessage('expense.future_date'),
            ErrorType::EXPENSE_SEARCH_DATE_RANGE_INVALID => new TranslatableMessage('expense.history.date_range_invalid'),
            ErrorType::EXPENSE_SEARCH_AMOUNT_RANGE_INCOMPLETE => new TranslatableMessage('expense.history.amount_range_incomplete'),
            ErrorType::EXPENSE_SEARCH_AMOUNT_RANGE_INVALID => new TranslatableMessage('expense.history.amount_range_invalid'),
            ErrorType::EXPENSE_SEARCH_AMOUNT_CURRENCY_REQUIRED => new TranslatableMessage('expense.history.amount_currency_required'),
        };
    }
}
