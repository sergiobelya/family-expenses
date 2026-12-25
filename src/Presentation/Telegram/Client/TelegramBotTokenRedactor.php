<?php

namespace App\Presentation\Telegram\Client;

final readonly class TelegramBotTokenRedactor
{
    public function __construct(private string $botToken) {}

    public function redact(string $value): string
    {
        if ($this->botToken === '') {
            return $value;
        }

        return str_replace(
            array_unique([
                $this->botToken,
                rawurlencode($this->botToken),
                urlencode($this->botToken),
            ]),
            '[REDACTED]',
            $value,
        );
    }

    /**
     * @param array<mixed> $values
     * @return array<mixed>
     */
    public function redactArray(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($value)) {
                $values[$key] = $this->redact($value);
            } elseif (is_array($value)) {
                $values[$key] = $this->redactArray($value);
            }
        }

        return $values;
    }
}
