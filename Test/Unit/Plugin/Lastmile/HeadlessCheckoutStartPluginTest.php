<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Test\Unit\Plugin\Lastmile;

use ConversionWax\Connector\Model\Lastmile\EventQueue;
use ConversionWax\Connector\Model\Lastmile\QuoteIdentity;
use ConversionWax\Connector\Plugin\Lastmile\HeadlessCheckoutStartPlugin;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class HeadlessCheckoutStartPluginTest extends TestCase
{
    /** @var EventQueue&MockObject */
    private EventQueue $queue;
    /** @var QuoteIdentity&MockObject */
    private QuoteIdentity $quoteIdentity;
    private ?string $sessionKey = null;
    private Quote $quote;

    protected function setUp(): void
    {
        $this->queue = $this->createMock(EventQueue::class);
        $this->quoteIdentity = $this->createMock(QuoteIdentity::class);
        $this->quote = $this->quote(2);
    }

    private function quote(int $items): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getItemsCount'])->getMock();
        $quote->method('getId')->willReturn(42);
        $quote->method('getItemsCount')->willReturn($items);

        return $quote;
    }

    private function plugin(): HeadlessCheckoutStartPlugin
    {
        $repository = $this->createStub(CartRepositoryInterface::class);
        $repository->method('get')->willReturnCallback(fn (int $id) => $id === 42 ? $this->quote : null);
        $session = $this->getMockBuilder(CheckoutSession::class)->disableOriginalConstructor()
            ->onlyMethods(['getData'])->getMock();
        $session->method('getData')->willReturnCallback(fn () => $this->sessionKey);

        return new HeadlessCheckoutStartPlugin(
            $this->queue,
            $repository,
            $session,
            $this->quoteIdentity,
            $this->createStub(LoggerInterface::class)
        );
    }

    public function testTheFirstAddressOfAHeadlessCheckoutSendsCheckoutStart(): void
    {
        $calls = [];
        $this->quoteIdentity->method('claimCheckoutStart')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'claim';
                return true;
            }
        );
        $this->quoteIdentity->method('adopt')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'adopt';
        });
        $this->quoteIdentity->expects($this->once())->method('remember')->with($this->quote, true)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'remember';
            });
        $this->queue->expects($this->once())->method('enqueue')->with('checkout_start')
            ->willReturnCallback(static function () use (&$calls): bool {
                $calls[] = 'enqueue';
                return true;
            });

        $result = new \stdClass();
        $this->assertSame($result, $this->plugin()->afterAssign(new \stdClass(), $result, 42));
        $this->assertSame(['claim', 'adopt', 'enqueue', 'remember'], $calls);
    }

    public function testGraphqlAssignAddressSendsCheckoutStartForTheCart(): void
    {
        $this->quoteIdentity->method('claimCheckoutStart')->willReturn(true);
        $this->queue->expects($this->once())->method('enqueue')->with('checkout_start');

        $this->assertNull($this->plugin()->afterExecute(new \stdClass(), null, $this->quote));
    }

    public function testGraphqlAssignWithoutAQuoteSendsNothing(): void
    {
        $this->queue->expects($this->never())->method('enqueue');

        $this->plugin()->afterExecute(new \stdClass(), null, new \stdClass());
    }

    public function testRestShippingInformationSendsCheckoutStart(): void
    {
        $this->quoteIdentity->method('claimCheckoutStart')->willReturn(true);
        $this->queue->expects($this->once())->method('enqueue')->with('checkout_start');

        $this->plugin()->afterSaveAddressInformation(new \stdClass(), null, '42');
    }

    public function testALaterAddressOfTheSameQuoteSendsNothing(): void
    {
        $this->quoteIdentity->method('claimCheckoutStart')->willReturn(false);
        $this->queue->expects($this->never())->method('enqueue');

        $this->plugin()->afterAssign(new \stdClass(), null, 42);
    }

    public function testAnEmptyCartSendsNothing(): void
    {
        $this->quote = $this->quote(0);
        $this->quoteIdentity->expects($this->never())->method('claimCheckoutStart');
        $this->queue->expects($this->never())->method('enqueue');

        $this->plugin()->afterAssign(new \stdClass(), null, 42);
    }

    public function testLumaRestCallsAfterTheCheckoutPageSendNothing(): void
    {
        // CheckoutStartPlugin already queued checkout_start when the Luma checkout page rendered.
        $this->sessionKey = '42';
        $this->quoteIdentity->expects($this->never())->method('claimCheckoutStart');
        $this->queue->expects($this->never())->method('enqueue');

        $this->plugin()->afterAssign(new \stdClass(), null, 42);
    }

    public function testAStoppedEventStoresNoIdentity(): void
    {
        $this->quoteIdentity->method('claimCheckoutStart')->willReturn(true);
        $this->quoteIdentity->expects($this->never())->method('remember');
        $this->queue->method('enqueue')->willReturn(false);

        $this->plugin()->afterAssign(new \stdClass(), null, 42);
    }

    public function testAMaskedOrMissingCartIdIsIgnored(): void
    {
        $this->queue->expects($this->never())->method('enqueue');

        $this->plugin()->afterAssign(new \stdClass(), null, 'Xq1mask');
        $this->plugin()->afterAssign(new \stdClass(), null, 0);
    }

    public function testAFailureNeverStopsTheCheckoutStep(): void
    {
        $this->quoteIdentity->method('claimCheckoutStart')->willThrowException(new \RuntimeException('db'));

        $this->assertSame('ok', $this->plugin()->afterAssign(new \stdClass(), 'ok', 42));
    }
}
