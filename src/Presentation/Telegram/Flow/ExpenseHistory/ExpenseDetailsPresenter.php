<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Result\ExpenseDetails;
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
        ?string $noticeKey = null,
    ): ?int {
        $details = $this->getDetails($context, $expenseId);

        return $details === null ? null : $this->screen->render($context, $details, $messageId, $noticeKey);
    }

    public function getDetails(TelegramFamilyMemberContext $context, ExpenseId $expenseId): ?ExpenseDetails
    {
        return $this->find($context, $expenseId);
    }

    public function isAuthor(TelegramFamilyMemberContext $context, ExpenseId $expenseId): ?bool
    {
        return $this->getDetails($context, $expenseId)?->isAuthor;
    }

    private function find(TelegramFamilyMemberContext $context, ExpenseId $expenseId): ?ExpenseDetails
    {
        try {
            $details = $this->messageBusDispatcher->dispatchQuery(new GetExpenseDetailsQuery(
                expenseId: $expenseId,
                familyId: $context->activeFamily->familyId,
                requestedByUserId: $context->user->getId(),
                reportingCurrency: CurrencyCode::fromString($context->activeFamily->reportingCurrency),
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
