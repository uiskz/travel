<?php
declare(strict_types=1);

namespace Uiskz\Travel\Logging;

use Uiskz\HttpClient\Client;
use Uiskz\HttpClient\Response;

/**
 * Logs the calls of a {@see Client} (uiskz/http-client) as supplier exchanges.
 *
 * The client logs nothing itself: the provider hooks it once, and every request it sends is
 * logged, masked, through {@see ExchangeLoggingTrait::logExchange()}:
 *
 *     $this->http = $this->logHttpExchanges($this->http ?? new Client());
 *     ...
 *     $this->http->sendRequest($url, $params, ['operation' => 'OrderCreate']);
 *
 * The request context names the call (`operation`; the URL path when not given) and adds
 * what the provider knows of it (`attributes`: pnr…). A provider adding the record locator
 * only after reading the response logs that call itself: send it with `'log' => false` in
 * the context and call {@see self::logHttpExchange()} with the attributes.
 *
 * Used next to {@see ExchangeLoggingTrait} (every {@see \Uiskz\Travel\Provider} has it) in a
 * package that requires uiskz/http-client.
 *
 * @package Uiskz\Travel
 */
trait HttpExchangeTrait
{
    abstract protected function logExchange(Exchange $exchange): void;

    /** Makes the client log every request it sends; returns it. */
    protected function logHttpExchanges(Client $client): Client
    {
        return $client->onExchange(function (Response $response, array $context): void {
            if (($context['log'] ?? true) !== false) {
                $this->logHttpExchange($response, $context);
            }
        });
    }

    /**
     * Logs a request of the client and its response.
     *
     * @param array{operation?: string, attributes?: array<string, scalar|array|null>} $context
     */
    protected function logHttpExchange(Response $response, array $context = []): void
    {
        $operation = (string)($context['operation'] ?? '');
        if ($operation === '') {
            $operation = (string)parse_url($response->url, PHP_URL_PATH);
        }

        $this->logExchange(new Exchange(
            operation: $operation,
            url: $response->url,
            method: $response->method,
            requestHeaders: $response->requestHeaders,
            requestBody: $response->requestBody,
            status: $response->code,
            responseHeaders: $response->headers,
            responseBody: $response->body,
            durationMs: $response->durationMs,
            error: $response->error,
            attributes: is_array($context['attributes'] ?? null) ? $context['attributes'] : [],
        ));
    }
}
