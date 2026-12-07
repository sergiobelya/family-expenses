<?php

namespace App\Tests\Unit\Currency\Infrastructure\Http;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Application\Exception\ExchangeRateProviderException;
use App\Currency\Application\Exception\ExchangeRateProviderFailureReason;
use App\Currency\Infrastructure\Http\FrankfurterRateResponseParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(FrankfurterRateResponseParser::class)]
final class FrankfurterRateResponseParserTest extends TestCase
{
    public function testPreservesRateDecimalsAndAcceptsAnEarlierEffectiveDate(): void
    {
        $quote = (new FrankfurterRateResponseParser())->parse(
            '{"date":"2026-12-04","base":"eur","quote":"usd","rate":1.123456789012345678901234567890,"metadata":{"rate":2}}',
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            'NBP',
        );

        self::assertSame('1.123456789012345678901234567890', (string) $quote->rate);
        self::assertSame('2026-12-04', $quote->rateDate->format('Y-m-d'));
        self::assertSame('NBP', $quote->provider);
    }

    public function testNormalizesScientificNotationWithoutUsingBinaryFloatingPoint(): void
    {
        $quote = (new FrankfurterRateResponseParser())->parse(
            '{"date":"2026-12-05","base":"EUR","quote":"USD","rate":1.234567890123456789e-5}',
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            'frankfurter',
        );

        self::assertSame('0.00001234567890123456789', (string) $quote->rate);
    }

    public function testNormalizesScientificNotationWithZeroIntegerPart(): void
    {
        $quote = (new FrankfurterRateResponseParser())->parse(
            '{"date":"2026-12-05","base":"EUR","quote":"USD","rate":0.02e2}',
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            'ECB',
        );

        self::assertSame('2', (string) $quote->rate);
    }

    #[DataProvider('invalidResponses')]
    public function testRejectsMalformedOrInvalidProviderResponses(string $response): void
    {
        try {
            (new FrankfurterRateResponseParser())->parse(
                $response,
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('USD'),
                'ECB',
            );
            self::fail('Expected a malformed provider response failure.');
        } catch (ExchangeRateProviderException $exception) {
            self::assertSame(ExchangeRateProviderFailureReason::INVALID_RESPONSE, $exception->reason);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidResponses(): iterable
    {
        yield 'malformed JSON' => ['not-json'];
        yield 'mismatched currency pair' => ['{"date":"2026-12-05","base":"GBP","quote":"USD","rate":1.2}'];
        yield 'invalid date' => ['{"date":"2026-02-31","base":"EUR","quote":"USD","rate":1.2}'];
        yield 'string rate' => ['{"date":"2026-12-05","base":"EUR","quote":"USD","rate":"1.2"}'];
        yield 'zero rate' => ['{"date":"2026-12-05","base":"EUR","quote":"USD","rate":0}'];
        yield 'negative rate' => ['{"date":"2026-12-05","base":"EUR","quote":"USD","rate":-1.2}'];
        yield 'duplicate rate field' => ['{"date":"2026-12-05","base":"EUR","quote":"USD","rate":1.2,"rate":1.3}'];
        yield 'nested rate cannot replace an invalid top-level rate' => [
            '{"date":"2026-12-05","base":"EUR","quote":"USD","rate":"invalid","metadata":{"rate":1.2}}',
        ];
    }
}
