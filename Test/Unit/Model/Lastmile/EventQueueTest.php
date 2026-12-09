<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Test\Unit\Model\Lastmile;

use ConversionWax\Connector\Api\ConsentResolverInterface;
use ConversionWax\Connector\Api\Data\ConsentDecisionInterface;
use ConversionWax\Connector\Api\StoreConfigProviderInterface;
use ConversionWax\Connector\Model\Config;
use ConversionWax\Connector\Model\Consent\ConsentDecision;
use ConversionWax\Connector\Model\Lastmile\EventQueue;
use ConversionWax\Connector\Model\Lastmile\StoreUrl;
use ConversionWax\Connector\Model\Lastmile\VisitorContext;
use ConversionWax\Connector\Model\Queue\MessagePublisher;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Webapi\Rest\Request as RestRequest;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EventQueueTest extends TestCase
{
    /** @var bool|null what enqueue() answered in published() */
    private ?bool $lastEnqueueResult = null;

    private function queue(bool $configured, ?bool $storage, VisitorContext $context): EventQueue
    {
        $config = $this->createStub(Config::class);
        $config->method('isConfigured')->willReturn($configured);
        $signals = $storage === null ? [] : [ConsentDecisionInterface::SIGNAL_STORAGE => $storage];
        $consent = $this->createStub(ConsentResolverInterface::class);
        $consent->method('resolve')->willReturn(new ConsentDecision($signals));
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);

        return new EventQueue(
            $config,
            $context,
            $this->createStub(MessagePublisher::class),
            $stores,
            $consent,
            $this->createStub(RequestInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->storeUrl(),
            $this->identity(false)
        );
    }

    public function testNoIdentityIsResolvedWithoutStorageConsent(): void
    {
        $context = $this->createMock(VisitorContext::class);
        // get() may mint cookies, so it must not even run.
        $context->expects($this->never())->method('get');

        $this->queue(true, false, $context)->enqueue('add_to_cart', ['productId' => 'SKU']);
    }

    public function testNoIdentityIsResolvedWhenConsentHasNoOpinion(): void
    {
        $context = $this->createMock(VisitorContext::class);
        $context->expects($this->never())->method('get');

        $this->queue(true, null, $context)->enqueue('add_to_cart', ['productId' => 'SKU']);
    }

    public function testNoIdentityIsResolvedWhenNotConfigured(): void
    {
        $context = $this->createMock(VisitorContext::class);
        $context->expects($this->never())->method('get');

        $this->queue(false, true, $context)->enqueue('add_to_cart', ['productId' => 'SKU']);
    }

    public function testIdentityIsResolvedWithStorageConsent(): void
    {
        $context = $this->createMock(VisitorContext::class);
        $context->expects($this->once())->method('get')->willReturn(null);

        $this->queue(true, true, $context)->enqueue('add_to_cart', ['productId' => 'SKU']);
    }

    public function testEnqueueAnswersFalseWhenNothingIsQueued(): void
    {
        $context = $this->createStub(VisitorContext::class);

        $this->assertFalse($this->queue(true, false, $context)->enqueue('identify', ['emailHash' => 'h']));
        $this->assertFalse($this->queue(false, true, $context)->enqueue('identify', ['emailHash' => 'h']));
        // Storage consent without measurement consent: identity only, no event.
        $this->assertFalse($this->queue(true, true, $context)->enqueue('identify', ['emailHash' => 'h']));
    }

    public function testEnqueueAnswersTrueWhenTheEventIsQueued(): void
    {
        $this->assertNotEmpty($this->published('/checkout', ['emailHash' => str_repeat('a', 64)]));
        $this->assertTrue($this->lastEnqueueResult);
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed> the event that was published
     */
    private function published(
        string $path,
        array $attributes = [],
        ?RequestInterface $request = null,
        string $basePath = '',
        bool $customerIdentity = false
    ): array {
        $config = $this->createStub(Config::class);
        $config->method('isConfigured')->willReturn(true);
        $consent = $this->createStub(ConsentResolverInterface::class);
        $consent->method('resolve')->willReturn(new ConsentDecision([
            ConsentDecisionInterface::SIGNAL_STORAGE => true,
            ConsentDecisionInterface::SIGNAL_MEASUREMENT => true,
        ]));
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $context = $this->createStub(VisitorContext::class);
        $context->method('get')->willReturn([
            'visitorId' => 'v',
            'sessionId' => 's',
            'startedAt' => 1,
            'lastActivityAt' => 1,
            'entryUrl' => '/',
            'entryReferrer' => null,
            'isNew' => false,
            'number' => 1,
            'hadPurchase' => false,
            'geo' => null,
        ]);
        $request ??= $this->storefrontRequest($path, $path);
        $message = null;
        $publisher = $this->createStub(MessagePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(
            static function (array $sent) use (&$message): void {
                $message = $sent;
            }
        );

        $this->lastEnqueueResult = (new EventQueue(
            $config,
            $context,
            $publisher,
            $stores,
            $consent,
            $request,
            $this->createStub(LoggerInterface::class),
            $this->storeUrl($basePath),
            $this->identity($customerIdentity)
        ))->enqueue('add_to_cart', $attributes);

        return $message['payload']['events'][0];
    }

    /**
     * @param array<string, string> $headers
     */
    private function storefrontRequest(string $pathInfo, string $originalPathInfo, array $headers = []): Http
    {
        $request = $this->createStub(Http::class);
        $request->method('getPathInfo')->willReturn($pathInfo);
        $request->method('getOriginalPathInfo')->willReturn($originalPathInfo);
        $request->method('getServer')->willReturn(null);
        $request->method('getHeader')->willReturnCallback(
            static fn (string $name): string|false => $headers[$name] ?? false
        );
        return $request;
    }

    public function testAProductPageReportsItsPublicUrlNotTheRewriteTarget(): void
    {
        // The URL rewrite router replaces the path info with the internal route.
        $event = $this->published('', [], $this->storefrontRequest('/catalog/product/view/id/27', '/blue-shirt.html'));

        $this->assertSame('/blue-shirt.html', $event['path']);
    }

    public function testAPageWithoutARewriteKeepsItsPath(): void
    {
        $event = $this->published('', [], $this->storefrontRequest('/checkout/cart/', '/checkout/cart/'));

        $this->assertSame('/checkout/cart/', $event['path']);
    }

    public function testPathIncludesBasePath(): void
    {
        $event = $this->published(
            '',
            [],
            $this->storefrontRequest('/checkout/', '/checkout/'),
            '/ocmlabs'
        );

        $this->assertSame('/ocmlabs/checkout/', $event['path']);
    }

    public function testRootStoreKeepsPath(): void
    {
        $event = $this->published('', [], $this->storefrontRequest('/checkout/', '/checkout/'), '');

        $this->assertSame('/checkout/', $event['path']);
    }

    public function testExplicitPathNotPrefixed(): void
    {
        $event = $this->published(
            '',
            ['path' => '/ocmlabs/fees.html'],
            $this->storefrontRequest('/checkout/', '/checkout/'),
            '/ocmlabs'
        );

        $this->assertSame('/ocmlabs/fees.html', $event['path']);
    }

    public function testGuestCartMaskStillAppliesAfterBasePrefix(): void
    {
        $request = $this->createStub(RestRequest::class);
        $request->method('getPathInfo')->willReturn('/rest/default/V1/guest-carts/rIX3Jabc123/items');
        $request->method('getServer')->willReturn(null);

        $event = $this->published('', [], $request, '/ocmlabs');

        $this->assertSame('/ocmlabs/rest/default/V1/guest-carts/-/items', $event['path']);
    }

    public function testARestRequestStillMasksTheGuestCartId(): void
    {
        $request = $this->createStub(RestRequest::class);
        $request->method('getPathInfo')->willReturn('/rest/default/V1/guest-carts/rIX3Jabc123/items');
        $request->method('getServer')->willReturn(null);

        $event = $this->published('', [], $request);

        $this->assertSame('/rest/default/V1/guest-carts/-/items', $event['path']);
    }

    public function testAGuestCartIdNeverLeavesTheStoreInAnEventPath(): void
    {
        $event = $this->published('/rest/default/V1/guest-carts/rIX3Jabc123/items');

        $this->assertSame('/rest/default/V1/guest-carts/-/items', $event['path']);
    }

    public function testPurchaseAmountsReachTheCollector(): void
    {
        $event = $this->published('/checkout/onepage/success/', [
            'orderId' => '000000042',
            'value' => 0.0,
            'currency' => 'USD',
            'grossAmount' => '0',
            'subtotalAmount' => '12.5',
            'discountAmount' => '12.5',
            'taxAmount' => '0',
            'shippingAmount' => '0',
            'netSalesAmount' => '0',
        ]);

        $this->assertSame('0', $event['grossAmount']);
        $this->assertSame('0', $event['netSalesAmount']);
        $this->assertSame('12.5', $event['subtotalAmount']);
        $this->assertSame('12.5', $event['discountAmount']);
        $this->assertSame('0', $event['taxAmount']);
        $this->assertSame('0', $event['shippingAmount']);
        $this->assertSame(0.0, $event['value']);
    }

    public function testPurchaseLinesAndCodesReachTheCollector(): void
    {
        $lines = [['lineId' => '7', 'productId' => '12', 'sku' => 'MH01', 'title' => 'Hoodie', 'quantity' => 2,
            'unitPrice' => '50', 'lineDiscount' => '10']];
        $codes = [['code' => 'SAVE10', 'amount' => '10']];
        $event = $this->published('/checkout/onepage/success/', [
            'orderId' => '000000044', 'lineItems' => $lines, 'discountCodes' => $codes,
        ]);

        $this->assertSame($lines, $event['lineItems']);
        $this->assertSame($codes, $event['discountCodes']);
    }

    public function testEmptyLineListIsLeftOut(): void
    {
        $event = $this->published('/checkout/onepage/success/', ['orderId' => '000000045', 'lineItems' => []]);

        $this->assertArrayNotHasKey('lineItems', $event);
        $this->assertArrayNotHasKey('discountCodes', $event);
    }

    public function testAbsentAmountsAreLeftOut(): void
    {
        $event = $this->published('/checkout/onepage/success/', ['orderId' => '000000043']);

        $this->assertArrayNotHasKey('grossAmount', $event);
        $this->assertArrayNotHasKey('netSalesAmount', $event);
    }

    public function testAnExplicitPathReplacesTheRequestPath(): void
    {
        $event = $this->published('/checkout/cart/add/', ['path' => '/sale']);

        $this->assertSame('/sale', $event['path']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function speculativeRequests(): array
    {
        return [
            'speculation rules prefetch' => ['Sec-Purpose', 'prefetch'],
            'speculation rules prerender' => ['Sec-Purpose', 'prefetch;prerender'],
            'legacy link prefetch' => ['Purpose', 'prefetch'],
            'Safari preview' => ['X-Purpose', 'preview'],
            'Firefox prefetch' => ['X-Moz', 'prefetch'],
        ];
    }

    /**
     * @dataProvider speculativeRequests
     */
    public function testASpeculativeLoadIsNotAVisit(string $header, string $value): void
    {
        $request = $this->storefrontRequest('/catalog/product/view/id/27', '/blue-shirt.html', [$header => $value]);
        $context = $this->createMock(VisitorContext::class);
        // No visitor cookie may be minted or extended by a page the shopper has not opened.
        $context->expects($this->never())->method('get');
        $publisher = $this->createMock(MessagePublisher::class);
        $publisher->expects($this->never())->method('publishEvent');

        $this->queueFor($request, $context, $publisher)->enqueue('checkout_start');
    }

    public function testAnUnrelatedPurposeHeaderStillCounts(): void
    {
        $event = $this->published('', [], $this->storefrontRequest('/sale', '/sale', ['Sec-Purpose' => 'other']));

        $this->assertSame('/sale', $event['path']);
    }

    private function queueFor(
        RequestInterface $request,
        VisitorContext $context,
        MessagePublisher $publisher
    ): EventQueue {
        $config = $this->createStub(Config::class);
        $config->method('isConfigured')->willReturn(true);
        $consent = $this->createStub(ConsentResolverInterface::class);
        $consent->method('resolve')->willReturn(new ConsentDecision([
            ConsentDecisionInterface::SIGNAL_STORAGE => true,
            ConsentDecisionInterface::SIGNAL_MEASUREMENT => true,
        ]));
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);

        return new EventQueue(
            $config,
            $context,
            $publisher,
            $stores,
            $consent,
            $request,
            $this->createStub(LoggerInterface::class),
            $this->storeUrl(),
            $this->identity(false)
        );
    }

    private function identity(bool $enabled): StoreConfigProviderInterface
    {
        $provider = $this->createStub(StoreConfigProviderInterface::class);
        $provider->method('isCustomerIdentityEnabled')->willReturn($enabled);
        return $provider;
    }

    public function testProfileIsSentWhenCustomerIdentityIsOn(): void
    {
        $event = $this->published(
            '/customer/account',
            ['customerId' => '7', 'emailHash' => 'h', 'profile' => [
                'email' => 'a@example.com', 'firstName' => 'Ann', 'lastName' => 'Lee',
            ]],
            null,
            '',
            true
        );

        $this->assertSame(
            ['email' => 'a@example.com', 'firstName' => 'Ann', 'lastName' => 'Lee'],
            $event['profile']
        );
        $this->assertSame('h', $event['emailHash']);
    }

    public function testProfileIsDroppedWhenCustomerIdentityIsOff(): void
    {
        $event = $this->published(
            '/customer/account',
            ['customerId' => '7', 'emailHash' => 'h', 'profile' => ['email' => 'a@example.com', 'firstName' => 'Ann']]
        );

        $this->assertArrayNotHasKey('profile', $event);
        $this->assertStringNotContainsString('a@example.com', json_encode($event, JSON_THROW_ON_ERROR));
        $this->assertSame('h', $event['emailHash']);
    }

    public function testEmptyProfileFieldsAndUnknownKeysAreOmitted(): void
    {
        $event = $this->published(
            '/customer/account',
            ['customerId' => '7', 'profile' => [
                'email' => 'a@example.com', 'firstName' => '  ', 'lastName' => '', 'phone' => '555', 'x' => 3,
            ]],
            null,
            '',
            true
        );
        $this->assertSame(['email' => 'a@example.com'], $event['profile']);

        $none = $this->published(
            '/customer/account',
            ['customerId' => '7', 'profile' => ['email' => '', 'firstName' => null]],
            null,
            '',
            true
        );
        $this->assertArrayNotHasKey('profile', $none);
    }

    private function storeUrl(string $basePath = ''): StoreUrl
    {
        $storeUrl = $this->createStub(StoreUrl::class);
        $storeUrl->method('basePath')->willReturn($basePath);
        return $storeUrl;
    }
}
