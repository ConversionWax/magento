<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Model\Lastmile;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;

/**
 * Keeps the Last Mile visitor and session ids on the quote (CWTASKS-101).
 *
 * A headless front end sends the ids as headers on its own calls, but the order can be placed by a
 * request without them (a payment callback, a client that forgot the headers). The ids are stored on the
 * quote when an event of the cart is queued, and the next event of the same cart reads them as the last
 * fallback (VisitorContext::useStored()), so add_to_cart, checkout_start, identify and purchase join one
 * visitor and session. The same columns hold the checkout_start claim of a headless checkout.
 */
class QuoteIdentity
{
    public const VISITOR_FIELD = 'cwax_visitor_id';
    public const SESSION_FIELD = 'cwax_session_id';
    public const CHECKOUT_STARTED_FIELD = 'cwax_checkout_started';

    public function __construct(
        private readonly VisitorContext $visitorContext,
        private readonly QuoteResource $quoteResource
    ) {
    }

    /**
     * Offers the ids stored on the quote to VisitorContext. Call it before the event is queued. $asConsent
     * (purchase only) lets them stand in for the lm.js consent signal under wait_for_consent.
     */
    public function adopt(mixed $quote, bool $asConsent = false): void
    {
        if (!$quote instanceof Quote) {
            return;
        }
        $this->visitorContext->useStored(
            $this->text($quote->getData(self::VISITOR_FIELD)),
            $this->text($quote->getData(self::SESSION_FIELD)),
            $asConsent
        );
    }

    /**
     * Copies the identity resolved in this request onto the quote, when it differs. Call it only after an
     * event was queued (consent was granted). With $write the two columns are updated at once; without it
     * the caller saves the quote later in the request (an add to cart).
     */
    public function remember(mixed $quote, bool $write = false): void
    {
        $context = $this->visitorContext->current();
        if (!$quote instanceof Quote || $context === null) {
            return;
        }
        $values = [
            self::VISITOR_FIELD => (string) $context['visitorId'],
            self::SESSION_FIELD => (string) $context['sessionId'],
        ];
        if ($this->text($quote->getData(self::VISITOR_FIELD)) === $values[self::VISITOR_FIELD]
            && $this->text($quote->getData(self::SESSION_FIELD)) === $values[self::SESSION_FIELD]
        ) {
            return;
        }
        $quote->addData($values);
        $quoteId = (int) $quote->getId();
        if ($write && $quoteId > 0) {
            $this->quoteResource->getConnection()->update(
                $this->quoteResource->getMainTable(),
                $values,
                ['entity_id = ?' => $quoteId]
            );
        }
    }

    /**
     * Claims the one checkout_start of a quote. The conditional update is atomic, so two checkout calls
     * of the same cart that run at the same time queue one event.
     */
    public function claimCheckoutStart(Quote $quote): bool
    {
        $quoteId = (int) $quote->getId();
        if ($quoteId <= 0 || (int) $quote->getData(self::CHECKOUT_STARTED_FIELD) === 1) {
            return false;
        }
        $claimed = $this->quoteResource->getConnection()->update(
            $this->quoteResource->getMainTable(),
            [self::CHECKOUT_STARTED_FIELD => 1],
            ['entity_id = ?' => $quoteId, self::CHECKOUT_STARTED_FIELD . ' = ?' => 0]
        ) === 1;
        // Keep the loaded quote in step, so a later save of it writes the same value.
        $quote->setData(self::CHECKOUT_STARTED_FIELD, 1);

        return $claimed;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
