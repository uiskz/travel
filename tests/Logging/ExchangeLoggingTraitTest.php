<?php
declare(strict_types=1);

namespace Uiskz\Travel\Tests\Logging;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Uiskz\Travel\Logging\Exchange;
use Uiskz\Travel\Logging\ExchangeLoggingTrait;
use Uiskz\Travel\Logging\Redactor;
use Uiskz\Travel\Provider;

final class ExchangeLoggingTraitTest extends TestCase
{
    public function testLogsOneDebugRecordWithTheExchange(): void
    {
        $logger = new MemoryLogger();
        $provider = new TestProvider(['logger' => $logger, 'providerID' => 7, 'mode' => 'live', 'name' => 'Test air']);

        $provider->call(new Exchange(
            operation: 'OrderCreate',
            url: 'https://api.test/order',
            method: 'post',
            requestHeaders: ['Authorization' => 'Bearer x', 'Content-Type' => 'application/json'],
            requestBody: '{"password":"agent-secret","pax":"IVANOV"}',
            status: 200,
            responseBody: '{"pnr":"ABC123"}',
            durationMs: 1234.4,
            attributes: ['pnr' => 'ABC123'],
        ));

        $this->assertCount(1, $logger->records);
        $record = $logger->records[0];
        $this->assertSame(LogLevel::DEBUG, $record['level']);
        $this->assertSame('HTTP OrderCreate, HTTP 200, 1234 ms', $record['message']);
        $this->assertSame(TestProvider::class, $record['context']['provider_class']);
        $this->assertSame(7, $record['context']['provider_id']);
        $this->assertSame('Test air', $record['context']['provider_name']);
        $this->assertSame('live', $record['context']['mode']);

        $exchange = $record['context'][Exchange::CONTEXT_KEY];
        $this->assertSame([
            'operation' => 'OrderCreate',
            'transport' => 'http',
            'method' => 'POST',
            'url' => 'https://api.test/order',
            'request_headers' => ['Authorization' => '***', 'Content-Type' => 'application/json'],
            'request_body' => '{"password":"***","pax":"IVANOV"}',
            'request_bytes' => 42,
            'status' => 200,
            'response_headers' => [],
            'response_body' => '{"pnr":"ABC123"}',
            'response_bytes' => 16,
            'duration_ms' => 1234,
            'error' => '',
            'failed' => false,
            'truncated' => false,
            'attributes' => ['pnr' => 'ABC123'],
        ], $exchange);
    }

    public function testMasksTheProviderSecrets(): void
    {
        $logger = new MemoryLogger();
        $provider = new TestProvider(['logger' => $logger, 'apiKey' => 'agency-key-1']);

        $provider->call(new Exchange('Search', url: 'https://api.test/s?key=agency-key-1', requestBody: 'key agency-key-1'));

        $exchange = $logger->records[0]['context'][Exchange::CONTEXT_KEY];
        $this->assertSame('https://api.test/s?key=***', $exchange['url']);
        $this->assertSame('key ***', $exchange['request_body']);
    }

    public function testCutsBodiesAtTheLimitAndKeepsTheirSizes(): void
    {
        $logger = new MemoryLogger();
        $provider = new TestProvider(['logger' => $logger, 'logBodyLimit' => 5]);

        $provider->call(new Exchange('Search', requestBody: 'Привет мир', status: 200, responseBody: 'abc'));

        $exchange = $logger->records[0]['context'][Exchange::CONTEXT_KEY];
        $this->assertSame('Пр', $exchange['request_body'], 'cut on a character boundary');
        $this->assertSame(19, $exchange['request_bytes']);
        $this->assertSame('abc', $exchange['response_body']);
        $this->assertTrue($exchange['truncated']);
    }

    public function testFailedExchanges(): void
    {
        $this->assertTrue((new Exchange('a', status: 0))->isFailed(), 'no answer');
        $this->assertTrue((new Exchange('a', status: 500))->isFailed());
        $this->assertTrue((new Exchange('a', status: 200, error: 'fault'))->isFailed());
        $this->assertFalse((new Exchange('a', status: 200))->isFailed());
        $this->assertFalse((new Exchange('a'))->isFailed(), 'status unknown');
    }

    public function testDoesNothingWithoutLogger(): void
    {
        $provider = new TestProvider();

        $provider->call(new Exchange('Search'));

        $this->assertNull($provider->getLogger());
    }

    public function testNeverThrows(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                throw new \RuntimeException('disk full');
            }
        };
        $provider = new TestProvider(['logger' => $logger]);

        $provider->call(new Exchange('Search'));

        $this->addToAssertionCount(1);
    }

    public function testLoggerCanBeSetLater(): void
    {
        $logger = new MemoryLogger();
        $provider = new TestProvider();
        $provider->setLogger($logger);

        $provider->call(new Exchange('Search'));

        $this->assertCount(1, $logger->records);
    }

    public function testLogRequestResponseIsLoggedAsAnExchange(): void
    {
        $logger = new MemoryLogger();
        $provider = new TestProvider(['logger' => $logger]);

        $provider->logRequestResponse('SearchRQ', '<Rq><Password>p</Password></Rq>', '<Rs/>');

        $exchange = $logger->records[0]['context'][Exchange::CONTEXT_KEY];
        $this->assertSame('SearchRQ', $exchange['operation']);
        $this->assertSame('<Rq><Password>***</Password></Rq>', $exchange['request_body']);
        $this->assertSame('<Rs/>', $exchange['response_body']);
        $this->assertNull($exchange['status']);
        $this->assertFalse($exchange['failed']);
    }

    public function testWorksOutsideProvider(): void
    {
        $logger = new MemoryLogger();
        $client = new class {
            use ExchangeLoggingTrait;

            public function call(Exchange $exchange): void
            {
                $this->logExchange($exchange);
            }
        };
        $client->setLogger($logger);

        $client->call(new Exchange('Ping'));

        $this->assertSame(['provider_class', Exchange::CONTEXT_KEY], array_keys($logger->records[0]['context']));
    }
}

final class TestProvider extends Provider
{
    protected string $apiKey = '';

    public function call(Exchange $exchange): void
    {
        $this->logExchange($exchange);
    }

    protected function logSecrets(): array
    {
        return [$this->apiKey];
    }

    protected function logRedactor(): Redactor
    {
        return parent::logRedactor();
    }
}
