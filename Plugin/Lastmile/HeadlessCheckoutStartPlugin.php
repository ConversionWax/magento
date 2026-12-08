<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Plugin\Lastmile;

use ConversionWax\Connector\Model\Lastmile\EventQueue;
use ConversionWax\Connector\Model\Lastmile\QuoteIdentity;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Psr\Log\LoggerInterface;

/**
 * checkout_start for a checkout that never renders Magento's checkout page (CWTASKS-101): a headless
 * front end sets the first address through GraphQL (setShippingAddressesOnCart, setBillingAddressOnCart)
 * or REST (shipping-information, billing-address). Registered only in the graphql and webapi_rest areas.
 *
 * GraphQL hooks the QuoteGraphQl Assign*AddressToCart classes, not ShippingAddressManagementInterface:
 * every quote save with items calls that interface through the shipping assignment (ShippingProcessor), so
 * a plugin there fired on the second addProductsToCart (found in the local 2.4.9 run).
 *
 * One event per quote: the quote column cwax_checkout_started is claimed atomically. Luma's own REST
 * calls after its checkout page rendered are skipped through the key CheckoutStartPlugin keeps in the
 * checkout session, so a Luma checkout still sends one checkout_start.
 */
class HeadlessCheckoutStartPlugin
{
    public function __construct(
        private readonly EventQueue $eventQueue,
        private readonly CartRepositoryInterface $cartRepository,
        private readonly CheckoutSession $checkoutSession,
        private readonly QuoteIdentity $quoteIdentity,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * GraphQL: AssignShippingAddressToCart::execute and AssignBillingAddressToCart::execute.
     *
     * @param object $subject
     * @param mixed $result
     * @param mixed $cart
     * @return mixed the result, unchanged
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterExecute($subject, $result, $cart)
    {
        if ($cart instanceof Quote) {
            $this->record($cart->getId());
        }

        return $result;
    }

    /**
     * REST: BillingAddressManagementInterface::assign (billing-address, payment-information).
     *
     * @param object $subject
     * @param mixed $result
     * @param int|string $cartId
     * @return mixed the result, unchanged
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterAssign($subject, $result, $cartId)
    {
        $this->record($cartId);

        return $result;
    }

    /**
     * ShippingInformationManagementInterface::saveAddressInformation (REST shipping-information).
     *
     * @param object $subject
     * @param mixed $result
     * @param int|string $cartId
     * @return mixed the result, unchanged
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterSaveAddressInformation($subject, $result, $cartId)
    {
        $this->record($cartId);

        return $result;
    }

    private function record(mixed $cartId): void
    {
        try {
            if (!is_numeric($cartId) || (int) $cartId <= 0) {
                return;
            }
            $quote = $this->cartRepository->get((int) $cartId);
            if (!$quote instanceof Quote || (int) $quote->getItemsCount() === 0) {
                return;
            }
            if ($this->luma($quote)) {
                return;
            }
            if (!$this->quoteIdentity->claimCheckoutStart($quote)) {
                return;
            }
            $this->quoteIdentity->adopt($quote);
            if ($this->eventQueue->enqueue('checkout_start')) {
                $this->quoteIdentity->remember($quote, true);
            }
        } catch (\Throwable $exception) {
            // Analytics must never stop a checkout step.
            $this->logger->error('ConversionWax Last Mile could not build a checkout_start event.', [
                'exception' => $exception,
            ]);
        }
    }

    /** True when Magento's own checkout page already sent checkout_start for this quote. */
    private function luma(Quote $quote): bool
    {
        try {
            $fired = $this->checkoutSession->getData(CheckoutStartPlugin::CHECKOUT_START_FIRED_KEY);
        } catch (\Throwable) {
            return false;
        }

        return $fired !== null && (string) $fired === (string) $quote->getId();
    }
}
