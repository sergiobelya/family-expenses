<?php

namespace App\Tests\Unit\Reporting\Application\Session;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Result\ExpenseReportRateDetail;
use App\Reporting\Application\Result\ExpenseReportRow;
use App\Reporting\Application\Session\ExpenseReportAggregateSerializer;
use App\Reporting\Application\Session\ExpenseReportRateChoice;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Application\Session\ExpenseReportSessionSerializer;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class ExpenseReportSessionSerializerTest extends TestCase
{
    public function testSessionAndStableAggregateRoundTripPreservesRatesAndMinorUnits(): void
    {
        $eur = CurrencyCode::fromString('EUR');
        $pln = CurrencyCode::fromString('PLN');
        $aggregate = new ExpenseReportAggregate(
            '2026-12-01',
            '2026-12-31',
            $pln,
            ReportTimeGrouping::MONTH,
            true,
            false,
            MoneyAmount::fromMinorUnitsAllowZero('4936', $pln),
            1,
            0,
            [new ExpenseReportRow('2026-12', '2026-12-01', null, null, null, null, MoneyAmount::fromMinorUnitsAllowZero('4936', $pln), 0)],
            [new ExpenseReportRateDetail(
                $eur,
                $pln,
                '4.0000',
                null,
                null,
                null,
                false,
                ReportRateBasis::MANUAL_OVERRIDE,
                'manual',
            )],
        );
        $session = new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            FamilyId::fromString(Uuid::v7()->toRfc4122()),
            UserId::fromString(Uuid::v7()->toRfc4122()),
            123456,
            $pln,
            new DateTimeImmutable('2026-12-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-31', new DateTimeZone('UTC')),
            ReportTimeGrouping::MONTH,
            true,
            false,
            4,
            [ExpenseReportRateChoice::manual($eur, $pln, ExchangeRateValue::fromString('4.0000'))],
            'report:execution-key',
            1,
            $aggregate,
            new DateTimeImmutable('2026-12-13T12:00:00+00:00'),
        );
        $serializer = new ExpenseReportSessionSerializer(new ExpenseReportAggregateSerializer());

        $decoded = $serializer->decode($serializer->encode($session));

        self::assertSame($session->id, $decoded->id);
        self::assertSame(4, $decoded->revision);
        self::assertSame('4.0000', (string) $decoded->rateChoices[0]->manualRate);
        self::assertNotNull($decoded->result);
        self::assertSame('4936', $decoded->result->convertedSubtotal->getMinorUnits());
        self::assertNull($decoded->result->rateDetails[0]->rateDate);
        self::assertSame(ReportRateBasis::MANUAL_OVERRIDE, $decoded->result->rateDetails[0]->basis);
    }

    public function testRejectsRateChoicePayloadWithoutManualRateField(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ExpenseReportRateChoice::fromArray([
            'source_currency' => 'EUR',
            'target_currency' => 'PLN',
            'type' => 'automatic',
        ]);
    }
}
