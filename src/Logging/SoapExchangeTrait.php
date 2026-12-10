<?php
declare(strict_types=1);

namespace Uiskz\Travel\Logging;

/**
 * Logs the calls of a {@see \SoapClient} as supplier exchanges.
 *
 * Make the client with `'trace' => true`: without it PHP keeps neither the request nor the
 * response, and only the operation, its duration and its fault are logged.
 *
 * Either call through {@see self::soapCall()}, which logs the call and passes a fault on, or,
 * where the client is called directly (`$client->OrderCreate($request)`), time the call
 * and log it with {@see self::logSoapExchange()}, also when it throws:
 *
 *     $started = hrtime(true);
 *     try {
 *         $result = $this->client->OrderCreate($request);
 *     } catch (\SoapFault $fault) {
 *         $this->logSoapExchange($this->client, 'OrderCreate', $started, $fault);
 *         throw $fault;
 *     }
 *     $this->logSoapExchange($this->client, 'OrderCreate', $started);
 *
 * Used next to {@see ExchangeLoggingTrait} (every {@see \Uiskz\Travel\Provider} has it).
 *
 * @package Uiskz\Travel
 */
trait SoapExchangeTrait
{
    abstract protected function logExchange(Exchange $exchange): void;

    /**
     * Calls a SOAP operation and logs it.
     *
     * @param array<int|string, mixed> $arguments
     * @param array<string, scalar|array|null> $attributes What the caller knows of the call: pnr…
     * @param array<string, mixed>|null $options
     * @param \SoapHeader|\SoapHeader[]|null $inputHeaders
     * @throws \SoapFault
     */
    protected function soapCall(
        \SoapClient $client,
        string $operation,
        array $arguments = [],
        array $attributes = [],
        ?array $options = null,
        \SoapHeader|array|null $inputHeaders = null,
        ?array &$outputHeaders = null,
    ): mixed {
        $started = hrtime(true);
        try {
            $result = $client->__soapCall($operation, $arguments, $options, $inputHeaders, $outputHeaders);
        } catch (\Throwable $error) {
            $this->logSoapExchange($client, $operation, $started, $error, $attributes);
            throw $error;
        }
        $this->logSoapExchange($client, $operation, $started, null, $attributes);

        return $result;
    }

    /**
     * Logs the last call of the client.
     *
     * @param int|float $startedAt {@see hrtime()}(true) taken just before the call
     * @param \Throwable|null $error What the call threw, a {@see \SoapFault} mostly
     * @param array<string, scalar|array|null> $attributes
     */
    protected function logSoapExchange(
        \SoapClient $client,
        string $operation,
        int|float $startedAt,
        ?\Throwable $error = null,
        array $attributes = [],
    ): void {
        try {
            $this->logSoapTrace(
                $operation,
                $startedAt,
                (string)$client->__getLastRequestHeaders(),
                (string)$client->__getLastRequest(),
                (string)$client->__getLastResponseHeaders(),
                (string)$client->__getLastResponse(),
                $error === null ? '' : self::soapError($error),
                $attributes,
                self::soapLocation($client),
            );
        } catch (\Throwable) {
            // Logging is best effort.
        }
    }

    /**
     * Logs a SOAP call from its trace: the raw HTTP headers and bodies, as a SOAP library wrapping
     * {@see \SoapClient} gives them without the client itself.
     *
     * @param int|float $startedAt {@see hrtime()}(true) taken just before the call
     * @param string $error The fault or the transport error; empty when the call went through
     * @param array<string, scalar|array|null> $attributes
     * @param string $url The endpoint; taken from the request headers (Host and path) when empty
     */
    protected function logSoapTrace(
        string $operation,
        int|float $startedAt,
        string $requestHeaders,
        string $requestBody,
        string $responseHeaders,
        string $responseBody,
        string $error = '',
        array $attributes = [],
        string $url = '',
    ): void {
        try {
            $this->logExchange(new Exchange(
                operation: $operation,
                url: $url !== '' ? $url : self::soapUrl($requestHeaders),
                method: self::soapRequestMethod($requestHeaders),
                requestHeaders: self::soapHeaderLines($requestHeaders),
                requestBody: $requestBody,
                status: self::soapStatus($responseHeaders, $responseBody),
                responseHeaders: self::soapHeaderLines($responseHeaders),
                responseBody: $responseBody,
                durationMs: Exchange::millisecondsSince($startedAt),
                error: $error,
                attributes: $attributes,
                transport: Exchange::TRANSPORT_SOAP,
            ));
        } catch (\Throwable) {
            // Logging is best effort.
        }
    }

    /** https://host/path from "POST /path HTTP/1.1" and "Host: host"; empty without them. */
    private static function soapUrl(string $headers): string
    {
        if (preg_match('~^[A-Z]+\s+(\S+)~', $headers, $path) !== 1
            || preg_match('~^Host:\s*(\S+)~mi', $headers, $host) !== 1) {
            return '';
        }

        return 'https://' . $host[1] . $path[1];
    }

    private static function soapLocation(\SoapClient $client): string
    {
        try {
            return (string)(new \ReflectionProperty(\SoapClient::class, 'location'))->getValue($client);
        } catch (\Throwable) {
            return '';
        }
    }

    private static function soapRequestMethod(string $headers): string
    {
        return preg_match('~^([A-Z]+)\s~', $headers, $match) === 1 ? $match[1] : ($headers === '' ? '' : 'POST');
    }

    /**
     * The HTTP status from "HTTP/1.1 500 Internal Server Error"; 0 when nothing came back,
     * null when a response came without HTTP headers (a client answering from __doRequest()).
     */
    private static function soapStatus(string $headers, string $body): ?int
    {
        if (preg_match('~^HTTP/[\d.]+\s+(\d{3})~', $headers, $match) === 1) {
            return (int)$match[1];
        }

        return $body === '' ? 0 : null;
    }

    /** @return string[] the header lines without the request or status line */
    private static function soapHeaderLines(string $headers): array
    {
        $lines = preg_split('~\r?\n~', trim($headers)) ?: [];
        array_shift($lines);

        return array_values(array_filter(array_map('trim', $lines), static fn (string $line) => $line !== ''));
    }

    private static function soapError(\Throwable $error): string
    {
        if ($error instanceof \SoapFault) {
            return trim(($error->faultcode ?? '') . ': ' . $error->getMessage(), ': ');
        }

        return get_class($error) . ': ' . $error->getMessage();
    }
}
