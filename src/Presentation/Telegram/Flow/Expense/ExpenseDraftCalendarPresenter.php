<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use DateTimeImmutable;
use IntlDateFormatter;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseDraftCalendarPresenter
{
    public function __construct(
        private ExpenseDraftCallbackData $callbackData,
        private TranslatorInterface $translator,
    ) {}

    public function present(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): ExpenseDraftStepPresentation {
        $month = $this->selectedMonth($context, $session);
        return new ExpenseDraftStepPresentation(
            $this->trans('expense.add.date.entry_prompt', $context),
            $this->calendarButtons($context, $session, $month),
        );
    }

    private function selectedMonth(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): DateTimeImmutable
    {
        $timezone = $context->activeFamily->getTimezone()->toDateTimeZone();
        $defaultMonth = ($session->draft->purchaseDate ?? new DateTimeImmutable('today', $timezone))
            ->setTimezone($timezone)
            ->modify('first day of this month');
        $monthValue = str_starts_with($session->interaction->returnStep ?? '', 'date:')
            ? substr((string) $session->interaction->returnStep, 5)
            : $defaultMonth->format('Ym');

        return DateTimeImmutable::createFromFormat('!Ym', $monthValue, $timezone) ?: $defaultMonth;
    }

    /**
     * @return list<array{text: string, callback: string, row: int}>
     * @throws \DateMalformedStringException
     */
    private function calendarButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        DateTimeImmutable $month,
    ): array {
        $previousMonth = $month->modify('-1 month');
        $nextMonth = $month->modify('+1 month');
        return [
            ...$this->navigationButtons($context, $session, $previousMonth, $month, $nextMonth),
            ...$this->dayButtons($session, $month),
            ...$this->footerButtons($context, $session, $month),
        ];
    }

    /** @return list<array{text: string, callback: string, row: int}> */
    private function navigationButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        DateTimeImmutable $previousMonth,
        DateTimeImmutable $month,
        DateTimeImmutable $nextMonth,
    ): array {
        return [
            ['text' => '‹ ' . $this->formatMonth($previousMonth, $context), 'callback' => $this->callbackData->forDraftSession($session, 'm:' . $previousMonth->format('Ym')), 'row' => 0],
            ['text' => $this->formatMonth($month, $context), 'callback' => $this->callbackData->forDraftSession($session, 'm:' . $month->format('Ym')), 'row' => 0],
            ['text' => $this->formatMonth($nextMonth, $context) . ' ›', 'callback' => $this->callbackData->forDraftSession($session, 'm:' . $nextMonth->format('Ym')), 'row' => 0],
        ];
    }

    /** @return list<array{text: string, callback: string, row: int}> */
    private function dayButtons(ExpenseDraftSession $session, DateTimeImmutable $month): array
    {
        $timezone = $month->getTimezone();
        $buttons = [];
        $weekdayOffset = (int) $month->format('N') - 1;
        for ($blank = 0; $blank < $weekdayOffset; $blank++) {
            $buttons[] = ['text' => '·', 'callback' => $this->callbackData->forDraftSession($session, 'm:' . $month->format('Ym')), 'row' => 1];
        }
        for ($day = 1, $days = (int) $month->format('t'); $day <= $days; $day++) {
            $date = $month->setDate((int) $month->format('Y'), (int) $month->format('m'), $day);
            if ($date > new DateTimeImmutable('today', $timezone) || $date < new DateTimeImmutable('2020-01-01', $timezone)) {
                continue;
            }
            $row = 1 + intdiv($weekdayOffset + $day - 1, 7);
            $buttons[] = ['text' => (string) $day, 'callback' => $this->callbackData->forDraftSession($session, 'd:' . $date->format('Ymd')), 'row' => $row];
        }

        return $buttons;
    }

    /** @return list<array{text: string, callback: string, row: int}> */
    private function footerButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        DateTimeImmutable $month,
    ): array {
        return [
            ['text' => $this->trans('expense.add.date_picker.today', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_DATE_TODAY), 'row' => 7],
            ['text' => $this->trans('expense.add.date_picker.yesterday', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_DATE_YESTERDAY), 'row' => 7],
            ['text' => $this->trans('expense.add.date_picker.type_date', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_DATE_TYPE), 'row' => 8],
            ['text' => $this->trans('expense.add.date_picker.back_to_review', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_BACK), 'row' => 8],
        ];
    }

    private function formatMonth(DateTimeImmutable $date, TelegramFamilyMemberContext $context): string
    {
        $formatter = new IntlDateFormatter(
            $context->language,
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            $date->getTimezone()->getName(),
            IntlDateFormatter::GREGORIAN,
            'MMM yyyy',
        );
        $formatted = $formatter->format($date);

        return $formatted === false ? $date->format('Y-m') : $formatted;
    }

    /** @param array<string, string|int|float> $parameters */
    private function trans(string $key, TelegramFamilyMemberContext $context, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, null, $context->language);
    }
}
