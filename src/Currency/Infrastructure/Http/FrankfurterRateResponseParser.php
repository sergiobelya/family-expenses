<?php

namespace App\Currency\Infrastructure\Http;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Application\Exception\ExchangeRateProviderException;
use App\Currency\Application\Exception\ExchangeRateProviderFailureReason;
use App\Currency\Application\Provider\ExchangeRateQuote;
use App\Currency\Domain\Exception\InvalidExchangeRateException;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;

final readonly class FrankfurterRateResponseParser
{
    private const int MAX_ABSOLUTE_EXPONENT = 1000;

    public function parse(
        string $responseBody,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        string $effectiveProvider,
    ): ExchangeRateQuote {
        $payload = $this->decodeObject($responseBody);
        $this->validateRateFields($payload, $sourceCurrency, $targetCurrency);
        $rateToken = $this->extractRateToken($responseBody);
        if ($rateToken === null) {
            throw $this->invalidResponse();
        }

        try {
            $rate = ExchangeRateValue::fromString($this->normalizeRate($rateToken));
        } catch (InvalidExchangeRateException $exception) {
            throw $this->invalidResponse($exception);
        }

        return new ExchangeRateQuote(
            sourceCurrency: $sourceCurrency,
            targetCurrency: $targetCurrency,
            rate: $rate,
            rateDate: $this->parseRateDate($payload['date']),
            provider: $effectiveProvider,
        );
    }

    public function confirmsNoRate(string $responseBody): bool
    {
        $payload = $this->decodeObject($responseBody);
        $status = $payload['status'] ?? 404;

        return $status === 404
            && is_string($payload['message'] ?? null)
            && strtolower(trim($payload['message'])) === 'not found';
    }

    /** @return array<string, mixed> */
    private function decodeObject(string $responseBody): array
    {
        try {
            $payload = json_decode($responseBody, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $exception) {
            throw $this->invalidResponse($exception);
        }
        if (!is_array($payload) || array_is_list($payload)) {
            throw $this->invalidResponse();
        }

        return $payload;
    }

    /** @param array<string, mixed> $payload */
    private function validateRateFields(
        array $payload,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
    ): void {
        if (
            !is_string($payload['date'] ?? null)
            || !is_string($payload['base'] ?? null)
            || !is_string($payload['quote'] ?? null)
            || !array_key_exists('rate', $payload)
            || strtoupper($payload['base']) !== (string) $sourceCurrency
            || strtoupper($payload['quote']) !== (string) $targetCurrency
        ) {
            throw $this->invalidResponse();
        }
    }

    private function parseRateDate(string $value): DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            throw $this->invalidResponse();
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw $this->invalidResponse();
        }

        return $date;
    }

    private function extractRateToken(string $json): ?string
    {
        $position = $this->skipWhitespace($json, 0);
        if (($json[$position] ?? null) !== '{') {
            return null;
        }

        ++$position;
        $foundRate = false;
        $rateToken = null;
        while (true) {
            $position = $this->skipWhitespace($json, $position);
            if (($json[$position] ?? null) === '}') {
                return $foundRate ? $rateToken : null;
            }
            if (($json[$position] ?? null) !== '"') {
                return null;
            }

            $keyEnd = $this->findStringEnd($json, $position);
            if ($keyEnd === null) {
                return null;
            }

            try {
                $key = json_decode(substr($json, $position, $keyEnd - $position + 1), false, 2, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return null;
            }
            if (!is_string($key)) {
                return null;
            }

            $position = $this->skipWhitespace($json, $keyEnd + 1);
            if (($json[$position] ?? null) !== ':') {
                return null;
            }
            $valueStart = $this->skipWhitespace($json, $position + 1);
            $valueEnd = $this->findValueEnd($json, $valueStart);

            if ($key === 'rate') {
                if ($foundRate) {
                    return null;
                }

                $foundRate = true;
                $candidate = trim(substr($json, $valueStart, $valueEnd - $valueStart));
                if (preg_match(
                    '/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?\z/D',
                    $candidate,
                ) !== 1) {
                    return null;
                }
                $rateToken = $candidate;
            }

            $position = $this->skipWhitespace($json, $valueEnd);
            if (($json[$position] ?? null) === ',') {
                ++$position;
                continue;
            }
            if (($json[$position] ?? null) === '}') {
                return $foundRate ? $rateToken : null;
            }

            return null;
        }
    }

    private function skipWhitespace(string $json, int $position): int
    {
        while (
            isset($json[$position])
            && (
                $json[$position] === ' '
                || $json[$position] === "\t"
                || $json[$position] === "\r"
                || $json[$position] === "\n"
            )
        ) {
            ++$position;
        }

        return $position;
    }

    private function findStringEnd(string $json, int $start): ?int
    {
        for ($position = $start + 1, $length = strlen($json); $position < $length; ++$position) {
            if ($json[$position] === '\\') {
                ++$position;
                continue;
            }
            if ($json[$position] === '"') {
                return $position;
            }
        }

        return null;
    }

    private function findValueEnd(string $json, int $start): int
    {
        $depth = 0;
        $inString = false;
        $escaped = false;
        $length = strlen($json);
        for ($position = $start; $position < $length; ++$position) {
            $character = $json[$position];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($character === '"') {
                $inString = true;
            } elseif ($character === '{' || $character === '[') {
                ++$depth;
            } elseif ($character === '}' || $character === ']') {
                if ($depth === 0) {
                    return $position;
                }
                --$depth;
            } elseif ($character === ',' && $depth === 0) {
                return $position;
            }
        }

        return $length;
    }

    private function normalizeRate(string $value): string
    {
        if (preg_match(
            '/^(?<sign>-?)(?<integer>0|[1-9][0-9]*)(?:\.(?<fraction>[0-9]+))?(?:[eE](?<exponent>[+-]?[0-9]+))?$/D',
            $value,
            $parts,
        ) !== 1) {
            throw $this->invalidResponse();
        }
        if ($parts['sign'] === '-') {
            throw $this->invalidResponse();
        }

        $fraction = $parts['fraction'] ?? '';
        $digits = $parts['integer'] . $fraction;
        if (preg_match('/[1-9]/', $digits) !== 1) {
            return '0';
        }

        $decimalPosition = strlen($parts['integer']) + $this->parseExponent($parts['exponent'] ?? '0');

        return $this->placeDecimalPoint($digits, $decimalPosition);
    }

    private function parseExponent(string $value): int
    {
        if (strlen(ltrim($value, '+-')) > 4) {
            throw $this->invalidResponse();
        }
        $exponent = (int) $value;
        if (abs($exponent) > self::MAX_ABSOLUTE_EXPONENT) {
            throw $this->invalidResponse();
        }

        return $exponent;
    }

    private function placeDecimalPoint(string $digits, int $decimalPosition): string
    {
        if ($decimalPosition <= 0) {
            return '0.' . str_repeat('0', -$decimalPosition) . $digits;
        }
        if ($decimalPosition >= strlen($digits)) {
            $integerPart = $digits . str_repeat('0', $decimalPosition - strlen($digits));

            return ltrim($integerPart, '0') ?: '0';
        }

        $integerPart = ltrim(substr($digits, 0, $decimalPosition), '0') ?: '0';

        return $integerPart . '.' . substr($digits, $decimalPosition);
    }

    private function invalidResponse(?\Throwable $previous = null): ExchangeRateProviderException
    {
        return new ExchangeRateProviderException(
            ExchangeRateProviderFailureReason::INVALID_RESPONSE,
            previous: $previous,
        );
    }
}
