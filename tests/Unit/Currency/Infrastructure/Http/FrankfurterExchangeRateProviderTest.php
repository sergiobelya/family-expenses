<?php

namespace App\Tests\Unit\Currency\Infrastructure\Http;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Application\Exception\ExchangeRateProviderException;
use App\Currency\Application\Exception\ExchangeRateProviderFailureReason;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Currency\Infrastructure\Http\FrankfurterExchangeRateProvider;
use App\Currency\Infrastructure\Http\FrankfurterRateResponseParser;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(FrankfurterExchangeRateProvider::class)]
final class FrankfurterExchangeRateProviderTest extends TestCase
{
    public function testFetchesProviderScopedRateWithConfiguredTimeoutAndPreservesMetadata(): void
    {
        $requests = [];
        $provider = $this->createProvider(
            new MockResponse(
                '{"date":"2026-12-04","base":"EUR","quote":"USD","rate":1.123456789012345678901}',
            ),
            $requests,
        );

        $quote = $provider->fetchRate(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            new DateTimeImmutable('2026-12-05T23:59:00+00:00'),
            'nbp',
        );

        self::assertNotNull($quote);
        self::assertSame('1.123456789012345678901', (string) $quote->rate);
        self::assertSame('2026-12-04', $quote->rateDate->format('Y-m-d'));
        self::assertSame('NBP', $quote->provider);
        self::assertNull($quote->publishedAt);
        self::assertNull($quote->method);
        self::assertSame('GET', $requests[0]['method']);
        self::assertSame(
            'https://api.frankfurter.test/v2/providers/nbp/rate/eur/usd?date=2026-12-05',
            $requests[0]['url'],
        );
        self::assertSame(4.5, $requests[0]['options']['timeout']);
        self::assertSame(4.5, $requests[0]['options']['max_duration']);
    }

    public function testFetchesLatestBlendedRateWithoutProviderOrDateParameters(): void
    {
        $requests = [];
        $provider = $this->createProvider(
            new MockResponse('{"date":"2026-12-04","base":"EUR","quote":"USD","rate":1.1}'),
            $requests,
        );

        $quote = $provider->fetchRate(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            null,
            null,
        );

        self::assertNotNull($quote);
        self::assertSame('frankfurter', $quote->provider);
        self::assertSame('https://api.frankfurter.test/v2/rate/eur/usd', $requests[0]['url']);
    }

    public function testMapsAllProviderKeysAcceptedByFamilySettings(): void
    {
        foreach (ExchangeRateProvider::all() as $supportedProvider) {
            $requests = [];
            $provider = $this->createProvider(
                new MockResponse('{"date":"2026-12-05","base":"EUR","quote":"USD","rate":1.1}'),
                $requests,
            );

            $quote = $provider->fetchRate(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('USD'),
                null,
                $supportedProvider->id,
            );

            self::assertNotNull($quote);
            self::assertSame(strtoupper($supportedProvider->id), $quote->provider);
            self::assertSame(
                'https://api.frankfurter.test/v2/providers/' . $supportedProvider->id . '/rate/eur/usd',
                $requests[0]['url'],
            );
        }
    }

    public function testReturnsNullOnlyForConfirmedRateAbsence(): void
    {
        $requests = [];
        $provider = $this->createProvider(
            new MockResponse('{"status":404,"message":"not found"}', ['http_code' => 404]),
            $requests,
        );

        self::assertNull($provider->fetchRate(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            new DateTimeImmutable('2026-12-05'),
            'amcm',
        ));

        self::assertCount(1, $requests);
        self::assertSame('https://api.frankfurter.test/v2/providers/amcm/rate/eur/usd?date=2026-12-05', $requests[0]['url']);
    }

    public function testTreatsOtherHttpStatusesAsTechnicalFailures(): void
    {
        $requests = [];
        $provider = $this->createProvider(
            new MockResponse('{"status":503,"message":"temporarily unavailable"}', ['http_code' => 503]),
            $requests,
        );

        try {
            $provider->fetchRate(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('USD'),
                new DateTimeImmutable('2026-12-05'),
                'ecb',
            );
            self::fail('Expected a provider HTTP failure.');
        } catch (ExchangeRateProviderException $exception) {
            self::assertSame(ExchangeRateProviderFailureReason::HTTP_ERROR, $exception->reason);
            self::assertSame(503, $exception->statusCode);
        }
    }

    public function testPreservesProviderRetryAfterGuidanceForRateLimitErrors(): void
    {
        $requests = [];
        $provider = $this->createProvider(
            new MockResponse('', [
                'http_code' => 429,
                'response_headers' => ['Retry-After' => '45'],
            ]),
            $requests,
        );

        try {
            $provider->fetchRate(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('USD'),
                null,
                'ecb',
            );
            self::fail('Expected a rate-limit failure.');
        } catch (ExchangeRateProviderException $exception) {
            self::assertSame(ExchangeRateProviderFailureReason::HTTP_ERROR, $exception->reason);
            self::assertSame(429, $exception->statusCode);
            self::assertSame('45', $exception->retryAfter);
        }
    }

    public function testTreatsUnrecognizedNotFoundBodyAsHttpFailure(): void
    {
        $requests = [];
        $provider = $this->createProvider(
            new MockResponse('{"status":404,"message":"invalid currency"}', ['http_code' => 404]),
            $requests,
        );

        $this->expectException(ExchangeRateProviderException::class);
        $this->expectExceptionMessage('Exchange-rate provider failure: http_error');

        $provider->fetchRate(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            new DateTimeImmutable('2026-12-05'),
            'ecb',
        );
    }

    public function testTreatsMalformedNotFoundBodyAsInvalidResponse(): void
    {
        $requests = [];
        $provider = $this->createProvider(new MockResponse('not-json', ['http_code' => 404]), $requests);

        $this->expectException(ExchangeRateProviderException::class);
        $this->expectExceptionMessage('Exchange-rate provider failure: invalid_response');

        $provider->fetchRate(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            new DateTimeImmutable('2026-12-05'),
            'ecb',
        );
    }

    public function testWrapsTransportFailuresWithoutConvertingThemToMisses(): void
    {
        $requests = [];
        $provider = $this->createProvider(new MockResponse('', ['error' => 'Connection timed out']), $requests);

        try {
            $provider->fetchRate(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('USD'),
                new DateTimeImmutable('2026-12-05'),
                'ecb',
            );
            self::fail('Expected a transport failure.');
        } catch (ExchangeRateProviderException $exception) {
            self::assertSame(ExchangeRateProviderFailureReason::TRANSPORT_ERROR, $exception->reason);
            self::assertInstanceOf(\Symfony\Component\HttpClient\Exception\TransportException::class, $exception->getPrevious());
        }
    }

    public function testRejectsMalformedProviderIdBeforeMakingRequest(): void
    {
        $requests = [];
        $provider = $this->createProvider(new MockResponse(), $requests);

        try {
            $provider->fetchRate(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('USD'),
                new DateTimeImmutable('2026-12-05'),
                'bad/provider',
            );
            self::fail('Expected an invalid provider failure.');
        } catch (ExchangeRateProviderException $exception) {
            self::assertSame(ExchangeRateProviderFailureReason::INVALID_PROVIDER, $exception->reason);
            self::assertSame([], $requests);
        }
    }

    public function testRejectsUnsupportedProviderBeforeMakingRequest(): void
    {
        $requests = [];
        $provider = $this->createProvider(new MockResponse(), $requests);

        try {
            $provider->fetchRate(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('USD'),
                null,
                'not-a-provider',
            );
            self::fail('Expected an invalid provider failure.');
        } catch (ExchangeRateProviderException $exception) {
            self::assertSame(ExchangeRateProviderFailureReason::INVALID_PROVIDER, $exception->reason);
            self::assertSame([], $requests);
        }
    }

    /**
     * @param list<array{method: string, url: string, options: array<string, mixed>}> $requests
     * @param MockResponse|list<MockResponse> $responses
     */
    private function createProvider(MockResponse|array $responses, array &$requests): FrankfurterExchangeRateProvider
    {
        if ($responses instanceof MockResponse) {
            $responses = [$responses];
        }
        $httpClient = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$requests, &$responses): MockResponse {
                $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

                return array_shift($responses) ?? new MockResponse('', ['http_code' => 500]);
            },
        );

        return new FrankfurterExchangeRateProvider(
            httpClient: $httpClient,
            responseParser: new FrankfurterRateResponseParser(),
            baseUri: 'https://api.frankfurter.test/v2/',
            timeoutSeconds: 4.5,
        );
    }
}
