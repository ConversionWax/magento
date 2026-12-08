<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Model\Consent;

use ConversionWax\Connector\Api\ConsentResolverInterface;
use ConversionWax\Connector\Api\Data\ConsentDecisionInterface;
use ConversionWax\Connector\Api\StoreConfigProviderInterface;
use ConversionWax\Connector\Model\Lastmile\HeaderIdentity;
use ConversionWax\Connector\Model\Lastmile\VisitorContext;
use Magento\Framework\Stdlib\CookieManagerInterface;

class SnippetIdentityConsentResolver implements ConsentResolverInterface
{
    /**
     * Must match ConversionWax\Connector\Model\Lastmile\VisitorContext::BROWSER_SESSION_COOKIE.
     * This is lm.js's own true session cookie (no Max-Age -
     * conversionwax_lastmile packages/snippet/src/cookies.ts CWS), not
     * _cwid/_cwvs. Those two persist 400 days and are minted by the same
     * call as this one (session.ts ensureIdentity()), so their presence
     * proves only that consent was granted at some point in that window,
     * not that it applies to this request. _cws resets every browser
     * session, so under wait_for_consent it can only exist here because
     * this session's own boot() already required a genuine cw.consent(true)
     * dispatch - the tightest signal available server-side.
     */
    private const BROWSER_SESSION_COOKIE = '_cws';
    private const DENIAL_REASON = 'no_snippet_consent_signal';

    public function __construct(
        private readonly StoreConfigProviderInterface $storeConfigProvider,
        private readonly CookieManagerInterface $cookieManager,
        private readonly HeaderIdentity $headerIdentity,
        private readonly VisitorContext $visitorContext
    ) {
    }

    public function resolve(int $storeId): ConsentDecisionInterface
    {
        $mode = $this->storeConfigProvider->getConsentMode($storeId);
        if ($mode !== StoreConfigProviderInterface::CONSENT_MODE_WAIT_FOR_CONSENT) {
            // capture_immediately: no snippet-derived gate. Unresolved mode:
            // ModeConsentResolver denies on its own.
            return new ConsentDecision([]);
        }

        $raw = (string) $this->cookieManager->getCookie(self::BROWSER_SESSION_COOKIE);
        // CWTASKS-101: a headless front end sends lm.js's session id as X-Cwax-Session-Id, because its
        // _cws lives on the front end host. lm.js has a session only after cw.consent(true), so the header
        // is the same signal as the cookie.
        // The purchase of a cart whose earlier event was queued with consent: a headless placeOrder or payment
        // callback without the header (PurchaseObserver adopts the quote ids as consent before the event).
        $granted = $this->isSnippetSession($raw)
            || $this->headerIdentity->sessionId() !== null
            || $this->visitorContext->hasStoredConsent();

        return new ConsentDecision(
            [
                ConsentDecisionInterface::SIGNAL_STORAGE => $granted,
                ConsentDecisionInterface::SIGNAL_MEASUREMENT => $granted,
            ],
            $granted ? [] : [self::DENIAL_REASON]
        );
    }

    /**
     * A URL-encoded JSON object with a session id, written by lm.js. A session Magento minted itself (the
     * "mg" key, see VisitorContext) is not evidence of consent: the server only mints after consent was
     * already established some other way, so it must not grant on its own echo.
     */
    private function isSnippetSession(string $raw): bool
    {
        if ($raw === '' || strlen($raw) > 4096) {
            return false;
        }
        try {
            $decoded = json_decode(rawurldecode($raw), true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return false;
        }

        return is_array($decoded)
            && is_string($decoded['sid'] ?? null)
            && $decoded['sid'] !== ''
            && !isset($decoded['mg']);
    }
}
