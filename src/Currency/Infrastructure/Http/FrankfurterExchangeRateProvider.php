<?php

namespace App\Currency\Infrastructure\Http;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Application\Exception\ExchangeRateProviderException;
use App\Currency\Application\Exception\ExchangeRateProviderFailureReason;
use App\Currency\Application\Provider\ExchangeRateProviderInterface;
use App\Currency\Application\Provider\ExchangeRateQuote;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use DateTimeImmutable;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class FrankfurterExchangeRateProvider implements ExchangeRateProviderInterface
{
    private const string BLENDED_FEED_PROVIDER = 'frankfurter';

    private string $baseUri;

    public function __construct(
        private HttpClientInterface $httpClient,
        private FrankfurterRateResponseParser $responseParser,
        string $baseUri,
        private float $timeoutSeconds,
    ) {
        $this->baseUri = rtrim($baseUri, '/');
    }

    #[\Override]
    public function fetchRate(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        ?DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): ?ExchangeRateQuote {
        $effectiveProvider = $this->normalizeProviderId($requestedProvider);
        $url = $this->buildUrl($sourceCurrency, $targetCurrency, $requestedRateDate, $effectiveProvider);
        $response = $this->sendRequest($url);

        return $this->mapResponse($response, $sourceCurrency, $targetCurrency, $effectiveProvider);
    }

    private function sendRequest(string $url): FrankfurterHttpResponse
    {
        try {
            $response = $this->httpClient->request('GET', $url, [
                'headers' => ['Accept' => 'application/json'],
                'timeout' => $this->timeoutSeconds,
                'max_duration' => $this->timeoutSeconds,
            ]);
            $headers = $response->getHeaders(false);

            return new FrankfurterHttpResponse(
                statusCode: $response->getStatusCode(),
                body: $response->getContent(false),
                retryAfter: $headers['retry-after'][0] ?? null,
            );
        } catch (TransportExceptionInterface $exception) {
            throw new ExchangeRateProviderException(
                ExchangeRateProviderFailureReason::TRANSPORT_ERROR,
                previous: $exception,
            );
        }
    }

    private function mapResponse(
        FrankfurterHttpResponse $response,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        ?string $effectiveProvider,
    ): ?ExchangeRateQuote {
        if ($response->statusCode === 404 && $this->responseParser->confirmsNoRate($response->body)) {
            return null;
        }
        if ($response->statusCode < 200 || $response->statusCode >= 300) {
            throw new ExchangeRateProviderException(
                ExchangeRateProviderFailureReason::HTTP_ERROR,
                statusCode: $response->statusCode,
                retryAfter: $response->retryAfter,
            );
        }

        return $this->responseParser->parse(
            $response->body,
            $sourceCurrency,
            $targetCurrency,
            $effectiveProvider ?? self::BLENDED_FEED_PROVIDER,
        );
    }

    private function normalizeProviderId(?string $requestedProvider): ?string
    {
        if ($requestedProvider === null) {
            return null;
        }

        $provider = ExchangeRateProvider::tryFromString($requestedProvider);
        if ($provider === null) {
            throw new ExchangeRateProviderException(ExchangeRateProviderFailureReason::INVALID_PROVIDER);
        }

        return strtoupper($provider->id);
    }

    private function buildUrl(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        ?DateTimeImmutable $requestedRateDate,
        ?string $providerId,
    ): string {
        $providerPath = $providerId === null
            ? ''
            : '/providers/' . $this->pathSegment($providerId);
        $url = $this->baseUri . $providerPath . '/rate/'
            . $this->pathSegment((string) $sourceCurrency) . '/'
            . $this->pathSegment((string) $targetCurrency);
        if ($requestedRateDate === null) {
            return $url;
        }

        return $url . '?' . http_build_query(
            ['date' => $requestedRateDate->format('Y-m-d')],
            '',
            '&',
            PHP_QUERY_RFC3986,
        );
    }

    /** @psalm-taint-escape ssrf */
    private function pathSegment(string $segment): string
    {
        return rawurlencode(strtolower($segment));
    }
}
