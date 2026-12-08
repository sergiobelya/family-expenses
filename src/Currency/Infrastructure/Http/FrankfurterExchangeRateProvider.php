<?php

namespace App\Currency\Infrastructure\Http;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Application\Exception\ExchangeRateProviderException;
use App\Currency\Application\Exception\ExchangeRateProviderFailureReason;
use App\Currency\Application\Provider\ExchangeRateProviderInterface;
use App\Currency\Application\Provider\ExchangeRateQuote;
use DateTimeImmutable;
use JsonException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class FrankfurterExchangeRateProvider implements ExchangeRateProviderInterface
{
    private const string BLENDED_FEED_PROVIDER = 'frankfurter';
    private const int PROVIDER_METADATA_CACHE_TTL_SECONDS = 86400;

    private string $baseUri;

    public function __construct(
        private HttpClientInterface $httpClient,
        private FrankfurterRateResponseParser $responseParser,
        private CacheInterface $cache,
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
            if ($effectiveProvider !== null) {
                $this->assertProviderExists($effectiveProvider);
            }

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

    private function assertProviderExists(string $providerId): void
    {
        $providerExists = $this->cache->get(
            'currency.frankfurter.provider.' . hash('sha256', $this->baseUri . '/' . strtolower($providerId)),
            function (ItemInterface $item) use ($providerId): bool {
                $item->expiresAfter(self::PROVIDER_METADATA_CACHE_TTL_SECONDS);

                return $this->fetchProviderExists($providerId);
            },
        );

        if ($providerExists !== true) {
            throw new ExchangeRateProviderException(
                ExchangeRateProviderFailureReason::INVALID_PROVIDER,
                statusCode: 404,
            );
        }
    }

    private function fetchProviderExists(string $providerId): bool
    {
        $response = $this->sendRequest($this->baseUri . '/providers/' . $this->pathSegment($providerId));
        if ($response->statusCode === 404) {
            return false;
        }
        if ($response->statusCode < 200 || $response->statusCode >= 300) {
            throw new ExchangeRateProviderException(
                ExchangeRateProviderFailureReason::HTTP_ERROR,
                statusCode: $response->statusCode,
                retryAfter: $response->retryAfter,
            );
        }

        try {
            $payload = json_decode($response->body, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ExchangeRateProviderException(
                ExchangeRateProviderFailureReason::INVALID_RESPONSE,
                previous: $exception,
            );
        }
        if (
            !is_array($payload)
            || array_is_list($payload)
            || !is_string($payload['key'] ?? null)
            || strtoupper($payload['key']) !== $providerId
        ) {
            throw new ExchangeRateProviderException(ExchangeRateProviderFailureReason::INVALID_RESPONSE);
        }

        return true;
    }

    private function normalizeProviderId(?string $requestedProvider): ?string
    {
        if ($requestedProvider === null) {
            return null;
        }

        $providerId = strtoupper(trim($requestedProvider));
        if (preg_match('/\A[A-Z0-9][A-Z0-9_-]*\z/D', $providerId) !== 1) {
            throw new ExchangeRateProviderException(ExchangeRateProviderFailureReason::INVALID_PROVIDER);
        }

        return $providerId;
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
