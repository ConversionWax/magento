<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Test\Unit\Observer\Lastmile;

use ConversionWax\Connector\Model\Lastmile\EmailHasher;
use ConversionWax\Connector\Model\Lastmile\EventQueue;
use ConversionWax\Connector\Model\Lastmile\IdentifyRecorder;
use ConversionWax\Connector\Observer\Lastmile\IdentifyObserver;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class IdentifyObserverTest extends TestCase
{
    public function testSignInSendsOneIdentify(): void
    {
        $queue = $this->createMock(EventQueue::class);
        $queue->expects($this->once())
            ->method('enqueue')
            ->with('identify', ['customerId' => '7', 'emailHash' => 'hash', 'profile' => ['email' => 'shopper@example.com']]);

        $this->observer($queue)->execute($this->event('7'));
    }

    public function testSignInPassesTheNameAndEmailAsAProfile(): void
    {
        $queue = $this->createMock(EventQueue::class);
        $queue->expects($this->once())
            ->method('enqueue')
            ->with('identify', [
                'customerId' => '7',
                'emailHash' => 'hash',
                'profile' => ['email' => 'shopper@example.com', 'firstName' => 'Sam', 'lastName' => 'Shopper'],
            ]);

        $this->observer($queue)->execute($this->event('7', 'Sam', 'Shopper'));
    }

    public function testAnEmptyNameIsLeftOutOfTheProfile(): void
    {
        $queue = $this->createMock(EventQueue::class);
        $queue->expects($this->once())
            ->method('enqueue')
            ->with('identify', [
                'customerId' => '7',
                'emailHash' => 'hash',
                'profile' => ['email' => 'shopper@example.com', 'firstName' => 'Sam'],
            ]);

        $this->observer($queue)->execute($this->event('7', 'Sam', ''));
    }

    public function testSignInReadsMagicGettersOfTheCustomerModel(): void
    {
        // customer_login passes Magento\Customer\Model\Customer, whose email and name getters are
        // magic (__call on DataObject), so method_exists() is false for them.
        $queue = $this->createMock(EventQueue::class);
        $queue->expects($this->once())
            ->method('enqueue')
            ->with('identify', [
                'customerId' => '7',
                'emailHash' => 'hash',
                'profile' => ['email' => 'shopper@example.com', 'firstName' => 'Sam', 'lastName' => 'Shopper'],
            ]);
        $customer = new DataObject([
            'id' => '7',
            'email' => 'shopper@example.com',
            'firstname' => 'Sam',
            'lastname' => 'Shopper',
        ]);

        $this->observer($queue)->execute(new Observer(['event' => new Event(['customer' => $customer])]));
    }

    public function testRegistrationThenAutoLoginSendsOneIdentify(): void
    {
        // Magento dispatches customer_register_success and then customer_login for the new
        // customer in the same request; both reach this shared observer instance.
        $queue = $this->createMock(EventQueue::class);
        $queue->expects($this->once())->method('enqueue');

        $observer = $this->observer($queue);
        $observer->execute($this->event('7'));
        $observer->execute($this->event('7'));
    }

    public function testADifferentCustomerInTheSameRequestStillSendsIdentify(): void
    {
        $queue = $this->createMock(EventQueue::class);
        $queue->expects($this->exactly(2))->method('enqueue');

        $observer = $this->observer($queue);
        $observer->execute($this->event('7'));
        $observer->execute($this->event('8'));
    }

    public function testCustomerWithoutIdSendsNothing(): void
    {
        $queue = $this->createMock(EventQueue::class);
        $queue->expects($this->never())->method('enqueue');

        $this->observer($queue)->execute($this->event(''));
    }

    private function observer(EventQueue $queue): IdentifyObserver
    {
        $hasher = $this->createMock(EmailHasher::class);
        $hasher->method('hash')->willReturn('hash');

        $recorder = new IdentifyRecorder(
            $queue,
            $hasher,
            $this->createStub(CheckoutSession::class),
            $this->createStub(LoggerInterface::class)
        );

        return new IdentifyObserver($recorder, $this->createMock(LoggerInterface::class));
    }

    private function event(string $customerId, string $first = '', string $last = ''): Observer
    {
        $customer = new class ($customerId, $first, $last) {
            public function __construct(
                private readonly string $id,
                private readonly string $first,
                private readonly string $last
            ) {
            }

            public function getFirstname(): string
            {
                return $this->first;
            }

            public function getLastname(): string
            {
                return $this->last;
            }

            public function getId(): string
            {
                return $this->id;
            }

            public function getEmail(): string
            {
                return 'shopper@example.com';
            }
        };
        $event = new Event(['customer' => $customer]);

        return new Observer(['event' => $event]);
    }
}
