<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Test\Unit\Observer\Lastmile;

use ConversionWax\Connector\Model\Lastmile\EventQueue;
use ConversionWax\Connector\Model\Lastmile\QuoteIdentity;
use ConversionWax\Connector\Model\Lastmile\StoreUrl;
use ConversionWax\Connector\Observer\Lastmile\AddToCartObserver;
use Magento\Framework\App\State;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AddToCartObserverTest extends TestCase
{
    public function testConfigurableAddSendsOneEventForTheParentItem(): void
    {
        $parent = $this->item('MH01-XS-Black', 52.0);
        $child = $this->item('MH01-XS-Black', 0.0, $parent);

        $queue = $this->createMock(EventQueue::class);
        $queue->expects($this->once())
            ->method('enqueue')
            ->with('add_to_cart', ['productId' => 'MH01-XS-Black', 'value' => 52.0]);

        $this->observer($queue)->execute($this->event([$parent, $child]));
    }

    public function testSimpleAddSendsOneEvent(): void
    {
        $queue = $this->createMock(EventQueue::class);
        $queue->expects($this->once())
            ->method('enqueue')
            ->with('add_to_cart', ['productId' => '24-MB01', 'value' => 34.0]);

        $this->observer($queue)->execute($this->event([$this->item('24-MB01', 34.0)]));
    }

    public function testUsesRefererPath(): void
    {
        $queue = $this->createMock(EventQueue::class);
        $queue->expects($this->once())
            ->method('enqueue')
            ->with('add_to_cart', ['productId' => '24-MB01', 'value' => 34.0, 'path' => '/ocmlabs/fees.html']);

        $this->observer($queue, '/ocmlabs/fees.html')->execute($this->event([$this->item('24-MB01', 34.0)]));
    }

    public function testFallsBackWithoutReferer(): void
    {
        $queue = $this->createMock(EventQueue::class);
        $queue->expects($this->once())
            ->method('enqueue')
            ->with(
                'add_to_cart',
                $this->callback(static fn (array $attributes): bool => !array_key_exists('path', $attributes))
            );

        $this->observer($queue, null)->execute($this->event([$this->item('24-MB01', 34.0)]));
    }

    private function observer(
        EventQueue $queue,
        ?string $referer = null,
        ?QuoteIdentity $quoteIdentity = null
    ): AddToCartObserver {
        $state = $this->createMock(State::class);
        $state->method('getAreaCode')->willReturn('frontend');
        $storeUrl = $this->createStub(StoreUrl::class);
        $storeUrl->method('samePageReferer')->willReturn($referer);
        return new AddToCartObserver(
            $queue,
            $state,
            $this->createMock(LoggerInterface::class),
            $storeUrl,
            $quoteIdentity ?? $this->createStub(QuoteIdentity::class)
        );
    }

    /** @param list<object> $items */
    private function event(array $items): Observer
    {
        return new Observer(['event' => new Event(['items' => $items])]);
    }

    private function item(string $sku, float $rowTotal, ?object $parent = null, ?object $quote = null): object
    {
        return new class ($sku, $rowTotal, $parent, $quote) {
            public function __construct(
                private readonly string $sku,
                private readonly float $rowTotal,
                private readonly ?object $parent,
                private readonly ?object $quote
            ) {
            }

            public function getQuote(): ?object
            {
                return $this->quote;
            }

            public function getSku(): string
            {
                return $this->sku;
            }

            public function getRowTotal(): float
            {
                return $this->rowTotal;
            }

            public function getParentItem(): ?object
            {
                return $this->parent;
            }
        };
    }

    /** CWTASKS-101: the cart keeps the ids of its first queued event for later requests without headers. */
    public function testAQueuedAddRemembersTheIdentityOnTheQuote(): void
    {
        $quote = new \stdClass();
        $calls = [];
        $quoteIdentity = $this->createMock(QuoteIdentity::class);
        $quoteIdentity->expects($this->once())->method('adopt')->with($quote)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'adopt';
            });
        $quoteIdentity->expects($this->once())->method('remember')->with($quote)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'remember';
            });
        $queue = $this->createMock(EventQueue::class);
        $queue->method('enqueue')->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'enqueue';
            return true;
        });

        $this->observer($queue, null, $quoteIdentity)
            ->execute($this->event([$this->item('24-MB01', 34.0, null, $quote)]));

        $this->assertSame(['adopt', 'enqueue', 'remember'], $calls);
    }

    public function testAnAddStoppedByConsentStoresNothing(): void
    {
        $quoteIdentity = $this->createMock(QuoteIdentity::class);
        $quoteIdentity->expects($this->never())->method('remember');
        $queue = $this->createMock(EventQueue::class);
        $queue->method('enqueue')->willReturn(false);

        $this->observer($queue, null, $quoteIdentity)
            ->execute($this->event([$this->item('24-MB01', 34.0, null, new \stdClass())]));
    }

    /** @return array<string, array{0: string}> */
    public static function storefrontAreas(): array
    {
        return ['frontend' => ['frontend'], 'REST' => ['webapi_rest'], 'GraphQL' => ['graphql']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('storefrontAreas')]
    public function testAddToCartRunsInEveryStorefrontArea(string $area): void
    {
        // addProductsToCart (GraphQL) and POST /V1/guest-carts/:id/items (REST) dispatch the same event.
        $state = $this->createMock(State::class);
        $state->method('getAreaCode')->willReturn($area);
        $queue = $this->createMock(EventQueue::class);
        $queue->expects($this->once())->method('enqueue')->with('add_to_cart', $this->anything());
        $storeUrl = $this->createStub(StoreUrl::class);

        (new AddToCartObserver(
            $queue,
            $state,
            $this->createMock(LoggerInterface::class),
            $storeUrl,
            $this->createStub(QuoteIdentity::class)
        ))->execute($this->event([$this->item('24-MB01', 34.0)]));
    }
}
