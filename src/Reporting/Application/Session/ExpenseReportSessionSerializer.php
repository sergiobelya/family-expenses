<?php

namespace App\Reporting\Application\Session;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

final readonly class ExpenseReportSessionSerializer
{
    public function __construct(private ExpenseReportAggregateSerializer $aggregateSerializer) {}

    /** @throws JsonException */
    public function encode(ExpenseReportSession $session): string
    {
        return json_encode($this->toArray($session), JSON_THROW_ON_ERROR);
    }

    /** @throws JsonException */
    public function decode(string $json): ExpenseReportSession
    {
        $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new InvalidArgumentException('Invalid expense report session payload.');
        }

        return $this->fromArray($payload);
    }

    /** @return array<string, mixed> */
    public function toArray(ExpenseReportSession $session): array
    {
        return [
            'id' => $session->id,
            'family_id' => (string) $session->familyId,
            'requested_by_user_id' => (string) $session->requestedByUserId,
            'private_chat_id' => $session->privateChatId,
            'reporting_currency' => (string) $session->reportingCurrency,
            'period_start' => $session->periodStart->format('Y-m-d'),
            'period_end' => $session->periodEnd->format('Y-m-d'),
            'time_grouping' => $session->timeGrouping->value,
            'group_by_store' => $session->groupByStore,
            'group_by_category' => $session->groupByCategory,
            'time_grouping_explicit' => $session->timeGroupingExplicit,
            'family_name' => $session->familyName,
            'language' => $session->language,
            'generation_stage' => $session->generationStage?->value,
            'progress_message_id' => $session->progressMessageId,
            'unavailable_currencies' => $session->unavailableCurrencies,
            'revision' => $session->revision,
            'rate_choices' => array_map(static fn(ExpenseReportRateChoice $choice): array => $choice->toArray(), $session->rateChoices),
            'generation_key' => $session->generationKey,
            'generation_attempt' => $session->generationAttempt,
            'result' => $session->result === null ? null : $this->aggregateSerializer->serialize($session->result),
            'expires_at' => $session->expiresAt->format(DateTimeImmutable::ATOM),
        ];
    }

    /** @param array<string, mixed> $payload */
    public function fromArray(array $payload): ExpenseReportSession
    {
        $grouping = ReportTimeGrouping::tryFrom(self::requiredString($payload, 'time_grouping'));
        $choices = $payload['rate_choices'] ?? null;
        $result = $payload['result'] ?? null;
        $generationKey = $payload['generation_key'] ?? null;
        $generationStageValue = $payload['generation_stage'] ?? null;
        $progressMessageId = $payload['progress_message_id'] ?? null;
        $unavailableCurrencies = $payload['unavailable_currencies'] ?? [];
        $generationStage = is_string($generationStageValue)
            ? ExpenseReportGenerationStage::tryFrom($generationStageValue)
            : null;
        if (
            $grouping === null
            || !array_key_exists('generation_key', $payload)
            || !array_key_exists('result', $payload)
            || !is_int($payload['private_chat_id'] ?? null)
            || !is_bool($payload['group_by_store'] ?? null)
            || !is_bool($payload['group_by_category'] ?? null)
            || (array_key_exists('time_grouping_explicit', $payload) && !is_bool($payload['time_grouping_explicit']))
            || (array_key_exists('family_name', $payload) && !is_string($payload['family_name']))
            || (array_key_exists('language', $payload) && (!is_string($payload['language']) || trim($payload['language']) === ''))
            || ($generationStageValue !== null && $generationStage === null)
            || ($progressMessageId !== null && !is_int($progressMessageId))
            || !is_array($unavailableCurrencies)
            || !array_is_list($unavailableCurrencies)
            || array_any($unavailableCurrencies, static fn(mixed $currency): bool => !is_string($currency))
            || !is_int($payload['revision'] ?? null)
            || !is_int($payload['generation_attempt'] ?? null)
            || ($generationKey !== null && !is_string($generationKey))
            || !is_array($choices)
            || !array_is_list($choices)
            || ($result !== null && !is_array($result))
        ) {
            throw new InvalidArgumentException('Invalid expense report session payload.');
        }

        $rateChoices = array_map(static function (mixed $choice): ExpenseReportRateChoice {
            if (!is_array($choice)) {
                throw new InvalidArgumentException('Invalid expense report session rate choice.');
            }

            return ExpenseReportRateChoice::fromArray($choice);
        }, $choices);

        return new ExpenseReportSession(
            self::requiredString($payload, 'id'),
            FamilyId::fromString(self::requiredString($payload, 'family_id')),
            UserId::fromString(self::requiredString($payload, 'requested_by_user_id')),
            $payload['private_chat_id'],
            CurrencyCode::fromString(self::requiredString($payload, 'reporting_currency')),
            self::date(self::requiredString($payload, 'period_start')),
            self::date(self::requiredString($payload, 'period_end')),
            $grouping,
            $payload['group_by_store'],
            $payload['group_by_category'],
            $payload['revision'],
            $rateChoices,
            $generationKey,
            $payload['generation_attempt'],
            $result === null ? null : $this->aggregateSerializer->deserialize($result),
            self::timestamp(self::requiredString($payload, 'expires_at')),
            $payload['time_grouping_explicit'] ?? false,
            $payload['family_name'] ?? '',
            $payload['language'] ?? 'en',
            $generationStage,
            $progressMessageId,
            $unavailableCurrencies,
        );
    }

    /** @param array<string, mixed> $payload */
    private static function requiredString(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid expense report session payload.');
        }

        return $value;
    }

    private static function date(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Invalid expense report session date.');
        }

        return $date;
    }

    private static function timestamp(string $value): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (\Exception $exception) {
            throw new InvalidArgumentException('Invalid expense report session expiry.', previous: $exception);
        }
    }
}
