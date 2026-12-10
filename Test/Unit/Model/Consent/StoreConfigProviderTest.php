<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Test\Unit\Model\Consent;

use ConversionWax\Connector\Api\StoreConfigProviderInterface;
use ConversionWax\Connector\Model\Config;
use ConversionWax\Connector\Model\Consent\ConsentConfigCacheType;
use ConversionWax\Connector\Model\Consent\StoreConfigProvider;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class StoreConfigProviderTest extends TestCase
{
    private const WEBSITE_ID = '0f8fad5b-d9cb-469f-a165-70867728950e';

    /** @var list<string> */
    private array $requested = [];

    /** @var array<string, string> */
    private array $headers = [];

    /** @var list<array{string, string, int}> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->requested = [];
        $this->headers = [];
        $this->saved = [];
    }

    public function testConsentModeIsReadFromTheIntegrationsConfigRouteWithTheToken(): void
    {
        $provider = $this->provider(200, '{"consentMode":"wait_for_consent","enabled":true}');

        $this->assertSame(
            StoreConfigProviderInterface::CONSENT_MODE_WAIT_FOR_CONSENT,
            $provider->getConsentMode(1)
        );
        $this->assertSame(['https://dev.collect.conversionwax.com/v1/integrations/config'], $this->requested);
        $this->assertSame('Bearer secret-token', $this->headers['Authorization'] ?? null);
        $this->assertSame(
            [[
                '{"consentMode":"wait_for_consent","customerIdentity":false}',
                'cwax_banner_store_config_v2_' . self::WEBSITE_ID,
                300,
            ]],
            $this->saved
        );
    }

    public function testNoUrlCarriesTheWebsiteId(): void
    {
        $this->provider(200, '{"consentMode":"capture_immediately"}')->getConsentMode(1);

        $this->assertStringNotContainsString(self::WEBSITE_ID, $this->requested[0]);
    }

    /** @return array<string, array{int, string}> */
    public static function unresolvedProvider(): array
    {
        return [
            'unknown or inactive token' => [401, ''],
            'server error' => [503, ''],
            'not json' => [200, 'nope'],
            'unknown mode' => [200, '{"consentMode":"something_else"}'],
        ];
    }

    #[DataProvider('unresolvedProvider')]
    public function testFailuresResolveToNullAndAreNegativelyCached(int $status, string $body): void
    {
        $this->assertNull($this->provider($status, $body)->getConsentMode(1));
        $this->assertSame([['__unresolved__', 'cwax_banner_store_config_v2_' . self::WEBSITE_ID, 30]], $this->saved);
    }

    public function testNoTokenMeansNoRequest(): void
    {
        $this->assertNull($this->provider(200, '{"consentMode":"capture_immediately"}', '')->getConsentMode(1));
        $this->assertSame([], $this->requested);
    }

    public function testACachedModeIsUsedWithoutARequest(): void
    {
        $provider = $this->provider(
            200,
            '',
            'secret-token',
            '{"consentMode":"capture_immediately","customerIdentity":true}'
        );

        $this->assertSame(StoreConfigProviderInterface::CONSENT_MODE_CAPTURE_IMMEDIATELY, $provider->getConsentMode(1));
        $this->assertTrue($provider->isCustomerIdentityEnabled(1));
        $this->assertSame([], $this->requested);
    }

    public function testAnUnreadableCacheEntryIsRefetched(): void
    {
        // A bare mode string (the 1.1.x format) is not the JSON form.
        $provider = $this->provider(200, '{"consentMode":"wait_for_consent","customerIdentity":true}', 'secret-token', 'capture_immediately');

        $this->assertSame(StoreConfigProviderInterface::CONSENT_MODE_WAIT_FOR_CONSENT, $provider->getConsentMode(1));
        $this->assertTrue($provider->isCustomerIdentityEnabled(1));
        $this->assertCount(1, $this->requested);
    }

    public function testCustomerIdentityIsTrueOnlyWhenTheConfigSaysBooleanTrue(): void
    {
        $this->assertTrue(
            $this->provider(200, '{"consentMode":"capture_immediately","customerIdentity":true}')
                ->isCustomerIdentityEnabled(1)
        );
        $this->assertFalse(
            $this->provider(200, '{"consentMode":"capture_immediately","customerIdentity":false}')
                ->isCustomerIdentityEnabled(1)
        );
        // An older collector sends no field: off.
        $this->assertFalse(
            $this->provider(200, '{"consentMode":"capture_immediately"}')->isCustomerIdentityEnabled(1)
        );
        $this->assertFalse(
            $this->provider(200, '{"consentMode":"capture_immediately","customerIdentity":"true"}')
                ->isCustomerIdentityEnabled(1)
        );
    }

    public function testUnresolvedConfigMeansCustomerIdentityIsOff(): void
    {
        $this->assertFalse($this->provider(401, '')->isCustomerIdentityEnabled(1));
        $this->assertFalse($this->provider(200, '', 'secret-token', '__unresolved__')->isCustomerIdentityEnabled(1));
        $this->assertFalse($this->provider(200, '{"consentMode":"capture_immediately","customerIdentity":true}', '')
            ->isCustomerIdentityEnabled(1));
    }

    public function testOneRequestServesBothAnswers(): void
    {
        $provider = $this->provider(200, '{"consentMode":"capture_immediately","customerIdentity":true}');
        $provider->getConsentMode(1);
        $provider->isCustomerIdentityEnabled(1);

        $this->assertCount(1, $this->requested);
    }

    private function provider(
        int $status,
        string $body,
        string $token = 'secret-token',
        string|false $cached = false
    ): StoreConfigProvider {
        $config = $this->createStub(Config::class);
        $config->method('getWebPropertyId')->willReturn(self::WEBSITE_ID);
        $config->method('getApiToken')->willReturn($token);
        $config->method('getCollectorHost')->willReturn('https://dev.collect.conversionwax.com');

        $cache = $this->createStub(ConsentConfigCacheType::class);
        $cache->method('load')->willReturn($cached);
        $cache->method('save')->willReturnCallback(
            function (string $data, string $key, array $tags, int $lifetime): bool {
                $this->saved[] = [$data, $key, $lifetime];
                return true;
            }
        );

        $curl = $this->createStub(Curl::class);
        $curl->method('addHeader')->willReturnCallback(
            function (string $name, string $value): void {
                $this->headers[$name] = $value;
            }
        );
        $curl->method('get')->willReturnCallback(
            function (string $url): void {
                $this->requested[] = $url;
            }
        );
        $curl->method('getStatus')->willReturn($status);
        $curl->method('getBody')->willReturn($body);
        $curls = $this->createStub(CurlFactory::class);
        $curls->method('create')->willReturn($curl);

        return new StoreConfigProvider(
            $config,
            $cache,
            $curls,
            new Json(),
            $this->createStub(LoggerInterface::class)
        );
    }
}
