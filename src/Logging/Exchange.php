<?php
declare(strict_types=1);

namespace Uiskz\Travel\Logging;

/**
 * One call to a supplier: its request and its response, logged as one record.
 *
 * The record ({@see self::toArray()}) goes into the log context under {@see self::CONTEXT_KEY};
 * the application's log shipping finds supplier exchanges by that key. The application adds
 * who made the call (trace, user, client, order) and which provider (id, class, mode): a
 * package logs only what it alone knows, such as the record locator a booking returned
 * ({@see self::$attributes}).
 *
 * @package Uiskz\Travel
 */
final class Exchange
{
    public const string CONTEXT_KEY = 'exchange';

    public const string TRANSPORT_HTTP = 'http';

    public const string TRANSPORT_SOAP = 'soap';

    /**
     * @param string $operation The supplier's name of the call: SearchRQ, OrderCreate, /api/nsk/v1/booking
     * @param array<int|string, mixed> $requestHeaders
     * @param int|null $status HTTP status; 0 when there was no answer, null when the caller does not know it
     * @param array<int|string, mixed> $responseHeaders
     * @param string $error A transport error or a fault; empty when the call went through
     * @param array<string, scalar|array|null> $attributes What only the supplier knows: pnr, ticket_numbers, session…
     */
    public function __construct(
        public readonly string $operation,
        public readonly string $url = '',
        public readonly string $method = '',
        public readonly array $requestHeaders = [],
        public readonly string $requestBody = '',
        public readonly ?int $status = null,
        public readonly array $responseHeaders = [],
        public readonly string $responseBody = '',
        public readonly float $durationMs = 0.0,
        public readonly string $error = '',
        public readonly array $attributes = [],
        public readonly string $transport = self::TRANSPORT_HTTP,
        private readonly ?int $requestBytes = null,
        private readonly ?int $responseBytes = null,
        private readonly bool $truncated = false,
    ) {
    }

    /** Milliseconds passed since a {@see hrtime()}(true) reading. */
    public static function millisecondsSince(int|float $startedAt): float
    {
        return round((hrtime(true) - $startedAt) / 1e6, 3);
    }

    /** @param array<string, scalar|array|null> $attributes */
    public function withAttributes(array $attributes): self
    {
        return $this->copy(['attributes' => array_merge($this->attributes, $attributes)]);
    }

    /**
     * Masks the secrets and cuts each body at the limit. The sizes logged stay those of the
     * whole bodies.
     *
     * @param int $bodyLimit Bytes kept of each body; 0 keeps everything
     */
    public function redacted(Redactor $redactor, int $bodyLimit = 0): self
    {
        $requestBody = $redactor->mask($this->requestBody);
        $responseBody = $redactor->mask($this->responseBody);
        $truncated = $this->truncated;
        if ($bodyLimit > 0) {
            foreach ([&$requestBody, &$responseBody] as &$body) {
                if (strlen($body) > $bodyLimit) {
                    $body = mb_strcut($body, 0, $bodyLimit, 'UTF-8');
                    $truncated = true;
                }
            }
            unset($body);
        }

        return $this->copy([
            'url' => $redactor->maskUrl($this->url),
            'requestHeaders' => $redactor->maskHeaders($this->requestHeaders),
            'requestBody' => $requestBody,
            'responseHeaders' => $redactor->maskHeaders($this->responseHeaders),
            'responseBody' => $responseBody,
            'error' => $redactor->mask($this->error),
            'requestBytes' => $this->requestBytes(),
            'responseBytes' => $this->responseBytes(),
            'truncated' => $truncated,
        ]);
    }

    public function isFailed(): bool
    {
        return $this->error !== '' || $this->status === 0 || $this->status >= 400;
    }

    public function requestBytes(): int
    {
        return $this->requestBytes ?? strlen($this->requestBody);
    }

    public function responseBytes(): int
    {
        return $this->responseBytes ?? strlen($this->responseBody);
    }

    /**
     * The record as it is logged. The keys are the columns of the supplier exchange log.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation,
            'transport' => $this->transport,
            'method' => strtoupper($this->method),
            'url' => $this->url,
            'request_headers' => $this->requestHeaders,
            'request_body' => $this->requestBody,
            'request_bytes' => $this->requestBytes(),
            'status' => $this->status,
            'response_headers' => $this->responseHeaders,
            'response_body' => $this->responseBody,
            'response_bytes' => $this->responseBytes(),
            'duration_ms' => (int)round($this->durationMs),
            'error' => $this->error,
            'failed' => $this->isFailed(),
            'truncated' => $this->truncated,
            'attributes' => $this->attributes,
        ];
    }

    /** One line for the log message; the details are in the context. */
    public function summary(): string
    {
        $outcome = match (true) {
            $this->error !== '' => 'error: ' . $this->error,
            $this->status === null => 'done',
            default => 'HTTP ' . $this->status,
        };

        return sprintf('%s %s, %s, %d ms', strtoupper($this->transport), $this->operation, $outcome, (int)round($this->durationMs));
    }

    /** @param array<string, mixed> $changes */
    private function copy(array $changes): self
    {
        $values = [
            'operation' => $this->operation,
            'url' => $this->url,
            'method' => $this->method,
            'requestHeaders' => $this->requestHeaders,
            'requestBody' => $this->requestBody,
            'status' => $this->status,
            'responseHeaders' => $this->responseHeaders,
            'responseBody' => $this->responseBody,
            'durationMs' => $this->durationMs,
            'error' => $this->error,
            'attributes' => $this->attributes,
            'transport' => $this->transport,
            'requestBytes' => $this->requestBytes,
            'responseBytes' => $this->responseBytes,
            'truncated' => $this->truncated,
        ];

        return new self(...array_merge($values, $changes));
    }
}
