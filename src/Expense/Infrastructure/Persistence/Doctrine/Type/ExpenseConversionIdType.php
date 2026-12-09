<?php

namespace App\Expense\Infrastructure\Persistence\Doctrine\Type;

use App\Core\Infrastructure\Persistence\Doctrine\Type\UuidValueObjectType;
use App\Expense\Domain\ValueObject\ExpenseConversionId;

final class ExpenseConversionIdType extends UuidValueObjectType
{
    #[\Override]
    protected function getValueObjectClass(): string
    {
        return ExpenseConversionId::class;
    }

    public function getName(): string
    {
        return 'expense_conversion_id';
    }
}
