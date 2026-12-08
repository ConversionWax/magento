<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Test\Unit\Model\Lastmile;

use ConversionWax\Connector\Model\Lastmile\QuoteIdentity;
use ConversionWax\Connector\Model\Lastmile\VisitorContext;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class QuoteIdentityTest extends TestCase
{
    private const VISITOR_ID = '11111111-2222-4333-8444-555555555555';
    private const SESSION_ID = '66666666-7777-4888-8999-aaaaaaaaaaaa';

    /** @var VisitorContext&MockObject */
    private VisitorContext $visitorContext;
    /** @var AdapterInterface&MockObject */
    private AdapterInterface $connection;

    protected function setUp(): void
    {
        $this->visitorContext = $this->createMock(VisitorContext::class);
        $this->connection = $this->createMock(AdapterInterface::class);
    }

    private function quoteIdentity(): QuoteIdentity
    {
        $resource = $this->createStub(QuoteResource::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getMainTable')->willReturn('quote');

        return new QuoteIdentity($this->visitorContext, $resource);
    }

    /** @param array<string, mixed> $data */
    private function quote(array $data, int $id = 42): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()->onlyMethods(['getId'])->getMock();
        $quote->method('getId')->willReturn($id);
        $quote->setData($data);

        return $quote;
    }

    /** @return array{visitorId: string, sessionId: string} */
    private function context(): array
    {
        return ['visitorId' => self::VISITOR_ID, 'sessionId' => self::SESSION_ID];
    }

    public function testAdoptOffersTheStoredIds(): void
    {
        $this->visitorContext->expects($this->once())->method('useStored')
            ->with(self::VISITOR_ID, self::SESSION_ID, false);

        $this->quoteIdentity()->adopt($this->quote([
            'cwax_visitor_id' => self::VISITOR_ID,
            'cwax_session_id' => self::SESSION_ID,
        ]));
    }

    public function testAdoptForThePurchasePassesConsent(): void
    {
        $this->visitorContext->expects($this->once())->method('useStored')
            ->with(self::VISITOR_ID, self::SESSION_ID, true);

        $this->quoteIdentity()->adopt($this->quote([
            'cwax_visitor_id' => self::VISITOR_ID,
            'cwax_session_id' => self::SESSION_ID,
        ]), true);
    }

    public function testAdoptIgnoresAnythingButAQuote(): void
    {
        $this->visitorContext->expects($this->never())->method('useStored');

        $this->quoteIdentity()->adopt(null);
        $this->quoteIdentity()->adopt(new \stdClass());
    }

    public function testRememberSetsTheIdsForTheCallerToSave(): void
    {
        $this->visitorContext->method('current')->willReturn($this->context());
        $this->connection->expects($this->never())->method('update');
        $quote = $this->quote([]);

        $this->quoteIdentity()->remember($quote);

        $this->assertSame(self::VISITOR_ID, $quote->getData('cwax_visitor_id'));
        $this->assertSame(self::SESSION_ID, $quote->getData('cwax_session_id'));
    }

    public function testRememberWithWriteUpdatesTheTwoColumns(): void
    {
        $this->visitorContext->method('current')->willReturn($this->context());
        $this->connection->expects($this->once())->method('update')->with(
            'quote',
            ['cwax_visitor_id' => self::VISITOR_ID, 'cwax_session_id' => self::SESSION_ID],
            ['entity_id = ?' => 42]
        );

        $this->quoteIdentity()->remember($this->quote([]), true);
    }

    public function testRememberWritesNothingWhenTheIdsAreUnchanged(): void
    {
        $this->visitorContext->method('current')->willReturn($this->context());
        $this->connection->expects($this->never())->method('update');

        $this->quoteIdentity()->remember($this->quote([
            'cwax_visitor_id' => self::VISITOR_ID,
            'cwax_session_id' => self::SESSION_ID,
        ]), true);
    }

    public function testRememberWithoutAResolvedIdentityDoesNothing(): void
    {
        // current() never resolves: nothing is minted or stored without the consent EventQueue checked.
        $this->visitorContext->method('current')->willReturn(null);
        $this->visitorContext->expects($this->never())->method('get');
        $quote = $this->quote([]);

        $this->quoteIdentity()->remember($quote, true);

        $this->assertNull($quote->getData('cwax_visitor_id'));
    }

    public function testTheFirstCheckoutClaimWins(): void
    {
        $this->connection->expects($this->once())->method('update')->with(
            'quote',
            ['cwax_checkout_started' => 1],
            ['entity_id = ?' => 42, 'cwax_checkout_started = ?' => 0]
        )->willReturn(1);
        $quote = $this->quote(['cwax_checkout_started' => 0]);

        $this->assertTrue($this->quoteIdentity()->claimCheckoutStart($quote));
        $this->assertSame(1, $quote->getData('cwax_checkout_started'));
    }

    public function testAClaimLostToAnotherRequestQueuesNothing(): void
    {
        $this->connection->method('update')->willReturn(0);

        $this->assertFalse($this->quoteIdentity()->claimCheckoutStart($this->quote(['cwax_checkout_started' => 0])));
    }

    public function testAQuoteAlreadyClaimedIsNotUpdatedAgain(): void
    {
        $this->connection->expects($this->never())->method('update');

        $this->assertFalse($this->quoteIdentity()->claimCheckoutStart($this->quote(['cwax_checkout_started' => '1'])));
    }

    public function testAnUnsavedQuoteCannotBeClaimed(): void
    {
        $this->connection->expects($this->never())->method('update');

        $this->assertFalse($this->quoteIdentity()->claimCheckoutStart($this->quote([], 0)));
    }
}
