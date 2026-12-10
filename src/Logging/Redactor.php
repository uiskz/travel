<?php
declare(strict_types=1);

namespace Uiskz\Travel\Logging;

/**
 * Masks secrets in what is logged of a supplier exchange: bodies, headers and URLs.
 *
 * Three kinds of secrets are found:
 * - values: the provider's own credentials and session tokens, masked wherever they appear;
 * - fields: by name, in XML elements and attributes, in JSON, in form and query strings
 *   (`<Password>…</Password>`, `Password="…"`, `"password": "…"`, `password=…`);
 * - payment card numbers: 15–19 digits passing the Luhn check keep their first six and
 *   last four digits. Ticket numbers (13 digits) are never taken for a card.
 *
 * Field names are compared case-insensitively and whole: `token` masks `<Token>` and
 * `"token"`, not `OfferToken`. A supplier with secrets under other names adds them
 * ({@see self::withFields()}).
 *
 * @package Uiskz\Travel
 */
final class Redactor
{
    public const string MASK = '***';

    public const array DEFAULT_FIELDS = [
        'password', 'passwd', 'pwd', 'pass', 'secret', 'clientsecret', 'client_secret',
        'token', 'accesstoken', 'access_token', 'refreshtoken', 'refresh_token', 'apikey', 'api_key',
        'binarysecuritytoken', 'cvv', 'cvv2', 'cvc', 'cvc2', 'cardsecuritycode', 'securitycode', 'seriescode',
    ];

    public const array DEFAULT_HEADERS = [
        'authorization', 'proxy-authorization', 'cookie', 'set-cookie',
        'x-api-key', 'api-key', 'apikey', 'x-auth-token', 'x-access-token',
    ];

    /** Shorter values are not looked for: masking every "1" or "ab" would garble the log. */
    private const int MIN_VALUE_LENGTH = 3;

    /** @var string[] */
    private array $values;

    /** @var string[] lower case */
    private array $fields;

    /** @var string[] lower case */
    private array $headers;

    /**
     * @param array<string|int|null> $values Exact secret values (passwords, tokens)
     * @param string[] $fields Names of fields whose values are secret
     * @param string[] $headers Names of headers whose values are secret
     */
    public function __construct(
        array $values = [],
        array $fields = self::DEFAULT_FIELDS,
        array $headers = self::DEFAULT_HEADERS,
        private readonly bool $maskCards = true,
    ) {
        $this->values = self::cleanValues($values);
        $this->fields = array_values(array_unique(array_map('strtolower', $fields)));
        $this->headers = array_values(array_unique(array_map('strtolower', $headers)));
    }

    /** @param array<string|int|null> $values */
    public function withValues(array $values): self
    {
        $clone = clone $this;
        $clone->values = self::cleanValues(array_merge($this->values, $values));

        return $clone;
    }

    /** @param string[] $fields */
    public function withFields(array $fields): self
    {
        $clone = clone $this;
        $clone->fields = array_values(array_unique(array_merge($this->fields, array_map('strtolower', $fields))));

        return $clone;
    }

    /** @param string[] $headers */
    public function withHeaders(array $headers): self
    {
        $clone = clone $this;
        $clone->headers = array_values(array_unique(array_merge($this->headers, array_map('strtolower', $headers))));

        return $clone;
    }

    public function mask(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        if ($this->values !== []) {
            $text = str_replace($this->values, self::MASK, $text);
        }
        if ($this->fields !== []) {
            $text = $this->maskFields($text);
        }
        if ($this->maskCards) {
            $text = self::maskCardNumbers($text);
        }

        return $text;
    }

    /**
     * Headers as given: a name => value map (a value may be a list, as Set-Cookie) or a list
     * of "Name: value" lines.
     *
     * @param array<int|string, mixed> $headers
     * @return array<int|string, mixed>
     */
    public function maskHeaders(array $headers): array
    {
        $masked = [];
        foreach ($headers as $name => $value) {
            if (is_int($name) && is_string($value) && str_contains($value, ':')) {
                [$lineName, $lineValue] = explode(':', $value, 2);
                $masked[$name] = $this->isSecretHeader($lineName)
                    ? trim($lineName) . ': ' . self::MASK
                    : trim($lineName) . ': ' . $this->mask(trim($lineValue));
                continue;
            }
            if (is_string($name) && $this->isSecretHeader($name)) {
                $masked[$name] = self::MASK;
                continue;
            }
            $masked[$name] = is_array($value)
                ? array_map(fn ($item) => $this->mask((string)$item), $value)
                : $this->mask((string)$value);
        }

        return $masked;
    }

    /** Masks the password of the user info and secret query fields. */
    public function maskUrl(string $url): string
    {
        $url = (string)preg_replace('~^([a-z][a-z0-9+.-]*://[^:/@\s]+):[^@/\s]+@~i', '$1:' . self::MASK . '@', $url);

        return $this->mask($url);
    }

    public function isSecretHeader(string $name): bool
    {
        return in_array(strtolower(trim($name)), $this->headers, true);
    }

    private function maskFields(string $text): string
    {
        $names = implode('|', array_map(static fn (string $field) => preg_quote($field, '~'), $this->fields));

        // XML leaf elements, with or without a namespace prefix: <ns:Password a="1">secret</ns:Password>
        $text = (string)preg_replace(
            '~(<(?:[\w.-]+:)?(' . $names . ')(?:\s[^>]*)?>)[^<]*(</(?:[\w.-]+:)?\2\s*>)~i',
            '$1' . self::MASK . '$3',
            $text
        );
        // XML attributes: Password="secret" or Password='secret'
        $text = (string)preg_replace(
            '~(\s(?:[\w.-]+:)?(?:' . $names . ')\s*=\s*)("[^"]*"|\'[^\']*\')~i',
            '$1"' . self::MASK . '"',
            $text
        );
        // JSON strings, numbers and literals: "password": "secret", "cvv": 123
        $text = (string)preg_replace(
            '~("(?:' . $names . ')"\s*:\s*)("(?:[^"\\\\]|\\\\.)*"|-?\d[\d.eE+-]*|true|false)~i',
            '$1"' . self::MASK . '"',
            $text
        );
        // form and query strings: password=secret&...
        $text = (string)preg_replace(
            '~((?:^|[?&;\s])(?:' . $names . ')=)[^&;\s"\'<]+~i',
            '$1' . self::MASK,
            $text
        );

        return $text;
    }

    private static function maskCardNumbers(string $text): string
    {
        return (string)preg_replace_callback(
            '~(?<![\d])[2-6]\d{14,18}(?![\d])~',
            static fn (array $match): string => self::passesLuhn($match[0])
                ? substr($match[0], 0, 6) . str_repeat('*', strlen($match[0]) - 10) . substr($match[0], -4)
                : $match[0],
            $text
        );
    }

    private static function passesLuhn(string $digits): bool
    {
        $sum = 0;
        $double = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $digit = (int)$digits[$i];
            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
            $double = !$double;
        }

        return $sum % 10 === 0;
    }

    /**
     * @param array<string|int|null> $values
     * @return string[] longest first, so a secret containing another is masked whole
     */
    private static function cleanValues(array $values): array
    {
        $clean = [];
        foreach ($values as $value) {
            $value = (string)$value;
            if (strlen($value) >= self::MIN_VALUE_LENGTH) {
                $clean[$value] = true;
                // the same secret as it appears inside XML and JSON
                $clean[htmlspecialchars($value, ENT_QUOTES | ENT_XML1)] = true;
                $clean[substr((string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1)] = true;
            }
        }
        $clean = array_keys($clean);
        $clean = array_values(array_filter($clean, static fn ($value) => strlen((string)$value) >= self::MIN_VALUE_LENGTH));
        usort($clean, static fn ($a, $b) => strlen((string)$b) <=> strlen((string)$a));

        return array_map('strval', $clean);
    }
}
