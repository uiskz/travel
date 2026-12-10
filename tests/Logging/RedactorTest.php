<?php
declare(strict_types=1);

namespace Uiskz\Travel\Tests\Logging;

use PHPUnit\Framework\TestCase;
use Uiskz\Travel\Logging\Redactor;

final class RedactorTest extends TestCase
{
    public function testMasksSecretValuesWhereverTheyAppear(): void
    {
        $redactor = new Redactor(['s3cr&t-pass', 'TOKEN123']);

        $this->assertSame(
            'login=agent pass=*** <Auth>***</Auth> {"t":"***"} <P>***</P>',
            $redactor->mask('login=agent pass=s3cr&t-pass <Auth>TOKEN123</Auth> {"t":"TOKEN123"} <P>s3cr&amp;t-pass</P>')
        );
    }

    public function testIgnoresTooShortAndEmptyValues(): void
    {
        $redactor = new Redactor(['', null, 'ab']);

        $this->assertSame('abc ab 1', $redactor->mask('abc ab 1'));
    }

    public function testMasksXmlElementsWithAndWithoutPrefix(): void
    {
        $xml = '<wsse:UsernameToken><wsse:Username>agent</wsse:Username>'
            . '<wsse:Password Type="PasswordText">secret</wsse:Password></wsse:UsernameToken>'
            . '<BinarySecurityToken valueType="x">Shared/IDL:abc</BinarySecurityToken><OfferToken>keep</OfferToken>';

        $this->assertSame(
            '<wsse:UsernameToken><wsse:Username>agent</wsse:Username>'
            . '<wsse:Password Type="PasswordText">***</wsse:Password></wsse:UsernameToken>'
            . '<BinarySecurityToken valueType="x">***</BinarySecurityToken><OfferToken>keep</OfferToken>',
            (new Redactor())->mask($xml)
        );
    }

    public function testDoesNotMaskElementsWithChildren(): void
    {
        $xml = '<Token><Value>1</Value></Token>';

        $this->assertSame($xml, (new Redactor())->mask($xml));
    }

    public function testMasksXmlAttributes(): void
    {
        $this->assertSame(
            '<Source PseudoCityCode="ABC" password="***" Pwd="***"/>',
            (new Redactor())->mask('<Source PseudoCityCode="ABC" password="p1" Pwd=\'p2\'/>')
        );
    }

    public function testMasksJsonFields(): void
    {
        $json = '{"login":"agent","Password":"p\"w","cvv":123,"card":{"apiKey":"k"},"token":true}';

        $this->assertSame(
            '{"login":"agent","Password":"***","cvv":"***","card":{"apiKey":"***"},"token":"***"}',
            (new Redactor())->mask($json)
        );
    }

    public function testMasksFormAndQueryFields(): void
    {
        $this->assertSame(
            'https://host/api?user=a&password=***&x=1',
            (new Redactor())->mask('https://host/api?user=a&password=p&x=1')
        );
        $this->assertSame('grant_type=password&client_secret=***', (new Redactor())->mask('grant_type=password&client_secret=abc'));
    }

    public function testMasksCardNumbersButNotTicketNumbers(): void
    {
        $text = 'card 4111111111111111, ticket 5552100000000, order 4111111111111112';

        $this->assertSame('card 411111******1111, ticket 5552100000000, order 4111111111111112', (new Redactor())->mask($text));
        $this->assertSame($text, (new Redactor(maskCards: false))->mask($text));
    }

    public function testAddsFieldsAndValues(): void
    {
        $redactor = (new Redactor())->withFields(['Pin'])->withValues(['agency-key']);

        $this->assertSame('<Pin>***</Pin> ***', $redactor->mask('<Pin>1234</Pin> agency-key'));
    }

    public function testMasksHeadersInBothForms(): void
    {
        $redactor = new Redactor(['abc-token']);

        $this->assertSame(
            ['Authorization' => '***', 'Content-Type' => 'text/xml', 'X-Session' => '***', 'Set-Cookie' => '***'],
            $redactor->maskHeaders(['Authorization' => 'Bearer x', 'Content-Type' => 'text/xml', 'X-Session' => 'abc-token', 'Set-Cookie' => ['a=1']])
        );
        $this->assertSame(
            ['authorization: ***', 'Host: example.com'],
            $redactor->maskHeaders(['authorization: Basic YTpi', 'Host: example.com'])
        );
    }

    public function testMasksUrlCredentials(): void
    {
        $this->assertSame('https://user:***@host/path?token=***', (new Redactor())->maskUrl('https://user:pw@host/path?token=t'));
    }
}
