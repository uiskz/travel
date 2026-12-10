<?php
declare(strict_types=1);

namespace Uiskz\Travel\Tests\Logging;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Uiskz\Travel\Logging\Exchange;
use Uiskz\Travel\Logging\SoapExchangeTrait;
use Uiskz\Travel\Provider;

#[RequiresPhpExtension('soap')]
final class SoapExchangeTraitTest extends TestCase
{
    private const string RESPONSE = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ns1="urn:test">'
        . '<SOAP-ENV:Body><ns1:PingResponse><return>pong</return></ns1:PingResponse></SOAP-ENV:Body></SOAP-ENV:Envelope>';

    private const string FAULT = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/">'
        . '<SOAP-ENV:Body><SOAP-ENV:Fault><faultcode>SOAP-ENV:Server</faultcode>'
        . '<faultstring>Invalid session</faultstring></SOAP-ENV:Fault></SOAP-ENV:Body></SOAP-ENV:Envelope>';

    public function testLogsACall(): void
    {
        $logger = new MemoryLogger();
        $provider = new SoapTestProvider(['logger' => $logger]);
        $client = new FakeSoapClient(self::RESPONSE);

        $result = $provider->ping($client, 'my-secret-pass');

        $this->assertSame('pong', $result);
        $this->assertCount(1, $logger->records);
        $exchange = $logger->records[0]['context'][Exchange::CONTEXT_KEY];
        $this->assertSame('Ping', $exchange['operation']);
        $this->assertSame('soap', $exchange['transport']);
        $this->assertSame('https://soap.test/ws', $exchange['url']);
        $this->assertStringContainsString('<ns1:Ping>', $exchange['request_body']);
        $this->assertStringNotContainsString('my-secret-pass', $exchange['request_body']);
        $this->assertSame(self::RESPONSE, $exchange['response_body']);
        $this->assertNull($exchange['status'], 'no HTTP headers from __doRequest()');
        $this->assertSame('', $exchange['error']);
        $this->assertFalse($exchange['failed']);
        $this->assertSame(['pnr' => 'ABC123'], $exchange['attributes']);
    }

    public function testLogsAFaultAndPassesItOn(): void
    {
        $logger = new MemoryLogger();
        $provider = new SoapTestProvider(['logger' => $logger]);
        $client = new FakeSoapClient(self::FAULT);

        try {
            $provider->ping($client, 'x');
            $this->fail('The fault must reach the caller');
        } catch (\SoapFault $fault) {
            $this->assertSame('Invalid session', $fault->getMessage());
        }

        $exchange = $logger->records[0]['context'][Exchange::CONTEXT_KEY];
        $this->assertSame('SOAP-ENV:Server: Invalid session', $exchange['error']);
        $this->assertTrue($exchange['failed']);
        $this->assertSame(self::FAULT, $exchange['response_body']);
    }

    public function testLogsACallMadeDirectly(): void
    {
        $logger = new MemoryLogger();
        $provider = new SoapTestProvider(['logger' => $logger]);
        $client = new FakeSoapClient(self::RESPONSE);

        $provider->pingDirectly($client);

        $exchange = $logger->records[0]['context'][Exchange::CONTEXT_KEY];
        $this->assertSame('Ping', $exchange['operation']);
        $this->assertStringContainsString('<ns1:Ping', $exchange['request_body']);
    }

    public function testWithoutTraceLogsTheOperationOnly(): void
    {
        $logger = new MemoryLogger();
        $provider = new SoapTestProvider(['logger' => $logger]);
        $client = new FakeSoapClient(self::RESPONSE, trace: false);

        $provider->pingDirectly($client);

        $exchange = $logger->records[0]['context'][Exchange::CONTEXT_KEY];
        $this->assertSame('Ping', $exchange['operation']);
        $this->assertSame('', $exchange['request_body']);
        $this->assertSame(0, $exchange['status']);
    }

    public function testParsesHttpHeaders(): void
    {
        $logger = new MemoryLogger();
        $provider = new SoapTestProvider(['logger' => $logger]);
        $client = new FakeSoapClient(self::RESPONSE);
        $client->requestHeaders = "POST /ws HTTP/1.1\r\nHost: soap.test\r\nAuthorization: Basic YTpi\r\n";
        $client->responseHeaders = "HTTP/1.1 500 Internal Server Error\r\nContent-Type: text/xml\r\n";

        $provider->pingDirectly($client);

        $exchange = $logger->records[0]['context'][Exchange::CONTEXT_KEY];
        $this->assertSame('POST', $exchange['method']);
        $this->assertSame(['Host: soap.test', 'Authorization: ***'], $exchange['request_headers']);
        $this->assertSame(500, $exchange['status']);
        $this->assertSame(['Content-Type: text/xml'], $exchange['response_headers']);
        $this->assertTrue($exchange['failed']);
    }

    public function testLogsATraceWithoutTheClient(): void
    {
        $logger = new MemoryLogger();
        $provider = new SoapTestProvider(['logger' => $logger]);

        $provider->logTrace(
            "POST /1ASIWTEST HTTP/1.1\r\nHost: nodeD1.test.webservices.amadeus.com\r\nSOAPAction: \"http://webservices.amadeus.com/PNRRET\"\r\n",
            '<Envelope><Body><PNR_Retrieve/></Body></Envelope>',
            "HTTP/1.1 500 Internal Server Error\r\nContent-Type: text/xml\r\n",
            self::FAULT,
            'SOAP-ENV:Server: Invalid session',
        );

        $exchange = $logger->records[0]['context'][Exchange::CONTEXT_KEY];
        $this->assertSame('PNR_Retrieve', $exchange['operation']);
        $this->assertSame('soap', $exchange['transport']);
        $this->assertSame('https://nodeD1.test.webservices.amadeus.com/1ASIWTEST', $exchange['url']);
        $this->assertSame('POST', $exchange['method']);
        $this->assertSame('<Envelope><Body><PNR_Retrieve/></Body></Envelope>', $exchange['request_body']);
        $this->assertSame(500, $exchange['status']);
        $this->assertSame(self::FAULT, $exchange['response_body']);
        $this->assertSame('SOAP-ENV:Server: Invalid session', $exchange['error']);
        $this->assertTrue($exchange['failed']);
        $this->assertSame(['pnr' => 'ABC123'], $exchange['attributes']);
    }
}

final class SoapTestProvider extends Provider
{
    use SoapExchangeTrait;

    private string $password = '';

    public function ping(\SoapClient $client, string $password): mixed
    {
        $this->password = $password;

        return $this->soapCall($client, 'Ping', [$password], ['pnr' => 'ABC123']);
    }

    public function pingDirectly(\SoapClient $client): mixed
    {
        $started = hrtime(true);
        $result = $client->Ping('x');
        $this->logSoapExchange($client, 'Ping', $started);

        return $result;
    }

    public function logTrace(string $requestHeaders, string $request, string $responseHeaders, string $response, string $error): void
    {
        $this->logSoapTrace('PNR_Retrieve', hrtime(true), $requestHeaders, $request, $responseHeaders, $response, $error,
            ['pnr' => 'ABC123']);
    }

    protected function logSecrets(): array
    {
        return [$this->password];
    }
}

/** Answers from memory instead of the network. */
final class FakeSoapClient extends \SoapClient
{
    public ?string $requestHeaders = null;

    public ?string $responseHeaders = null;

    public function __construct(private readonly string $response, bool $trace = true)
    {
        parent::__construct(null, ['location' => 'https://soap.test/ws', 'uri' => 'urn:test', 'trace' => $trace]);
    }

    public function __doRequest(string $request, string $location, string $action, int $version, bool $oneWay = false, ?string $uriParserClass = null): ?string
    {
        return $this->response;
    }

    public function __getLastRequestHeaders(): ?string
    {
        return $this->requestHeaders ?? parent::__getLastRequestHeaders();
    }

    public function __getLastResponseHeaders(): ?string
    {
        return $this->responseHeaders ?? parent::__getLastResponseHeaders();
    }
}
