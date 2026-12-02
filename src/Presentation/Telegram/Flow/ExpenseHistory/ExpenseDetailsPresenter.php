<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Query\ExpenseDetails;
use App\Expense\Application\Query\GetExpenseDetailsQuery;
use App\Expense\Domain\Exception\ExpenseNotFoundException;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use UnexpectedValueException;

final readonly class ExpenseDetailsPresenter
{
    public function __construct(
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private ExpenseDetailsScreen $screen,
    ) {}

    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseId $expenseId,
        ?int $messageId,
    ): ?int {
        $details = $this->find($context, $expenseId);

        return $details === null ? null : $this->screen->render($context, $details, $messageId);
    }

    public function isAuthor(TelegramFamilyMemberContext $context, ExpenseId $expenseId): ?bool
    {
        return $this->find($context, $expenseId)?->isAuthor;
    }

    private function find(TelegramFamilyMemberContext $context, ExpenseId $expenseId): ?ExpenseDetails
    {
        try {
            $details = $this->messageBusDispatcher->dispatchQuery(new GetExpenseDetailsQuery(
                expenseId: $expenseId,
                familyId: $context->activeFamily->getId(),
                requestedByUserId: $context->user->getId(),
            ));
        } catch (ExpenseNotFoundException) {
            return null;
        }

        if (!$details instanceof ExpenseDetails) {
            throw new UnexpectedValueException('The expense details query must return expense details.');
        }

        return $details;
    }
}
