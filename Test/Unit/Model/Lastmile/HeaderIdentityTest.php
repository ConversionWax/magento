<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Test\Unit\Model\Lastmile;

use ConversionWax\Connector\Model\Lastmile\HeaderIdentity;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\RequestInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HeaderIdentityTest extends TestCase
{
    private const VISITOR_ID = '11111111-2222-4333-8444-555555555555';
    private const SESSION_ID = '66666666-7777-4888-8999-AAAAAAAAAAAA';

    /** @param array<string, string> $headers */
    private function identity(array $headers): HeaderIdentity
    {
        $request = $this->createStub(Http::class);
        $request->method('getHeader')->willReturnCallback(
            static fn (string $name): string|false => $headers[$name] ?? false
        );

        return new HeaderIdentity($request);
    }

    public function testReadsBothHeaders(): void
    {
        $identity = $this->identity([
            'X-Cwax-Visitor-Id' => self::VISITOR_ID,
            'X-Cwax-Session-Id' => ' ' . self::SESSION_ID . ' ',
        ]);

        $this->assertSame(self::VISITOR_ID, $identity->visitorId());
        $this->assertSame(self::SESSION_ID, $identity->sessionId());
    }

    public function testMissingHeadersAreNull(): void
    {
        $identity = $this->identity([]);

        $this->assertNull($identity->visitorId());
        $this->assertNull($identity->sessionId());
    }

    /** @return array<string, array{0: string}> */
    public static function badValues(): array
    {
        return [
            'text' => ['anonymous'],
            'short' => ['11111111-2222-4333-8444-55555555555'],
            'braces' => ['{11111111-2222-4333-8444-555555555555}'],
            'list' => [self::VISITOR_ID . ',' . self::VISITOR_ID],
            'script' => ['<script>alert(1)</script>'],
        ];
    }

    #[DataProvider('badValues')]
    public function testValuesThatAreNotUuidsAreIgnored(string $value): void
    {
        $identity = $this->identity(['X-Cwax-Visitor-Id' => $value, 'X-Cwax-Session-Id' => $value]);

        $this->assertNull($identity->visitorId());
        $this->assertNull($identity->sessionId());
    }

    public function testANonHttpRequestHasNoHeaders(): void
    {
        $identity = new HeaderIdentity($this->createStub(RequestInterface::class));

        $this->assertNull($identity->visitorId());
    }
}
