<?php
declare(strict_types=1);

namespace Uiskz\Travel\Tests\Logging;

use PHPUnit\Framework\TestCase;
use Uiskz\HttpClient\Client;
use Uiskz\HttpClient\Response;
use Uiskz\Travel\Logging\Exchange;
use Uiskz\Travel\Logging\HttpExchangeTrait;
use Uiskz\Travel\Provider;

final class HttpExchangeTraitTest extends TestCase
{
    public function testLogsEveryRequestOfTheClient(): void
    {
        $logger = new MemoryLogger();
        $client = new AnsweringClient(self::response(200, '{"pnr":"ABC123"}'));
        $provider = new HttpTestProvider(['logger' => $logger, 'password' => 'agent-pass'], $client);

        $provider->book();

        $this->assertCount(1, $logger->records);
        $this->assertSame(HttpTestProvider::class, $logger->records[0]['context']['provider_class']);
        $exchange = $logger->records[0]['context'][Exchange::CONTEXT_KEY];
        $this->assertSame('OrderCreate', $exchange['operation']);
        $this->assertSame('http', $exchange['transport']);
        $this->assertSame('POST', $exchange['method']);
        $this->assertSame('https://api.test/order', $exchange['url']);
        $this->assertSame(['Authorization' => '***', 'Content-Type' => 'application/json'], $exchange['request_headers']);
        $this->assertSame('{"login":"agent","secret":"***"}', $exchange['request_body']);
        $this->assertSame(200, $exchange['status']);
        $this->assertSame('{"pnr":"ABC123"}', $exchange['response_body']);
        $this->assertSame(['Set-Cookie' => '***'], $exchange['response_headers']);
        $this->assertSame(250, $exchange['duration_ms']);
        $this->assertSame(['pnr' => 'ABC123'], $exchange['attributes']);
        $this->assertFalse($exchange['failed']);
    }

    public function testOperationDefaultsToThePath(): void
    {
        $logger = new MemoryLogger();
        $provider = new HttpTestProvider(['logger' => $logger], new AnsweringClient(self::response(200, '')));

        $provider->send([]);

        $this->assertSame('/order', $logger->records[0]['context'][Exchange::CONTEXT_KEY]['operation']);
    }

    public function testTransportErrorIsAFailedExchange(): void
    {
        $logger = new MemoryLogger();
        $response = self::response(0, '');
        $response->error = 'Connection timed out';
        $provider = new HttpTestProvider(['logger' => $logger], new AnsweringClient($response));

        $provider->send(['operation' => 'Search']);

        $exchange = $logger->records[0]['context'][Exchange::CONTEXT_KEY];
        $this->assertSame(0, $exchange['status']);
        $this->assertSame('Connection timed out', $exchange['error']);
        $this->assertTrue($exchange['failed']);
    }

    public function testRequestCanBeLeftToTheProvider(): void
    {
        $logger = new MemoryLogger();
        $provider = new HttpTestProvider(['logger' => $logger], new AnsweringClient(self::response(200, 'PNR XYZ987')));

        $provider->bookAndLogItself();

        $this->assertCount(1, $logger->records);
        $exchange = $logger->records[0]['context'][Exchange::CONTEXT_KEY];
        $this->assertSame('Book', $exchange['operation']);
        $this->assertSame(['pnr' => 'XYZ987'], $exchange['attributes']);
    }

    public function testLogsThroughTheRealClient(): void
    {
        $logger = new MemoryLogger();
        $provider = new HttpTestProvider(['logger' => $logger], new Client());

        // nothing listens on port 9 of localhost: the request fails at once
        $provider->sendTo('http://127.0.0.1:9/ping', ['operation' => 'Ping']);

        $exchange = $logger->records[0]['context'][Exchange::CONTEXT_KEY];
        $this->assertSame('Ping', $exchange['operation']);
        $this->assertSame('GET', $exchange['method']);
        $this->assertNotSame('', $exchange['error']);
        $this->assertTrue($exchange['failed']);
    }

    private static function response(int $code, string $body): Response
    {
        $response = new Response();
        $response->code = $code;
        $response->body = $body;
        $response->headers = $body === '' ? [] : ['Set-Cookie' => 'session=1'];

        return $response;
    }
}

final class HttpTestProvider extends Provider
{
    use HttpExchangeTrait;

    protected string $password = '';

    private Client $http;

    public function __construct(array $config, Client $http)
    {
        parent::__construct($config);
        $this->http = $this->logHttpExchanges($http);
    }

    public function book(): void
    {
        $this->http->sendRequest('https://api.test/order', [
            'method' => 'post',
            'body' => '{"login":"agent","secret":"' . $this->password . '"}',
            'headers' => ['Authorization' => 'Bearer t', 'Content-Type' => 'application/json'],
        ], ['operation' => 'OrderCreate', 'attributes' => ['pnr' => 'ABC123']]);
    }

    public function send(array $context): void
    {
        $this->sendTo('https://api.test/order', $context);
    }

    public function sendTo(string $url, array $context): void
    {
        $this->http->sendRequest($url, ['timeout' => 1], $context);
    }

    public function bookAndLogItself(): void
    {
        $response = $this->http->sendRequest('https://api.test/book', ['method' => 'post'], ['log' => false]);
        $this->logHttpExchange($response, ['operation' => 'Book', 'attributes' => ['pnr' => substr($response->body, 4)]]);
    }

    protected function logSecrets(): array
    {
        return [$this->password];
    }
}

/** Answers every request with the given response, filled in as the real client fills it. */
final class AnsweringClient extends Client
{
    public function __construct(private readonly Response $response)
    {
    }

    public function sendRequest(string $url, array $params, array $context = []): Response
    {
        $response = clone $this->response;
        $response->url = $url;
        $response->method = strtoupper($params['method'] ?? 'GET');
        $response->requestHeaders = $params['headers'] ?? [];
        $response->requestBody = (string)($params['body'] ?? '');
        $response->durationMs = 250.0;
        $this->notifyExchange($response, $context);

        return $response;
    }
}
