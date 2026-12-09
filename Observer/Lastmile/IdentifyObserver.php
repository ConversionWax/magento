<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Observer\Lastmile;

use ConversionWax\Connector\Model\Lastmile\IdentifyRecorder;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

class IdentifyObserver implements ObserverInterface
{
    /**
     * Registration dispatches customer_register_success and then customer_login for the same new
     * customer in one request. IdentifyRecorder (one instance per request) keeps that to one identify
     * event, and also skips it when a newsletter signup in the same request already sent it.
     */
    public function __construct(
        private readonly IdentifyRecorder $identifyRecorder,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(Observer $observer): void
    {
        try {
            $customer = $observer->getEvent()->getCustomer();
            if (!is_object($customer) || !method_exists($customer, 'getId')) {
                return;
            }
            $customerId = (string) $customer->getId();
            if ($customerId === '') {
                return;
            }
            $email = method_exists($customer, 'getEmail') ? (string) $customer->getEmail() : '';
            $firstName = method_exists($customer, 'getFirstname') ? (string) $customer->getFirstname() : '';
            $lastName = method_exists($customer, 'getLastname') ? (string) $customer->getLastname() : '';
            $this->identifyRecorder->identifyCustomer($customerId, $email, $firstName, $lastName);
        } catch (\Throwable $exception) {
            // Analytics must never stop login or registration.
            $this->logger->error('ConversionWax Last Mile could not build an identify event.', [
                'exception' => $exception,
            ]);
        }
    }
}
