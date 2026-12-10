<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Model\Lastmile;

use ConversionWax\Connector\Api\ConsentResolverInterface;
use ConversionWax\Connector\Api\Data\ConsentDecisionInterface;
use ConversionWax\Connector\Api\StoreConfigProviderInterface;
use ConversionWax\Connector\Model\Config;
use ConversionWax\Connector\Model\Queue\MessagePublisher;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class EventQueue
{
    public const SDK_VERSION = 'magento-1.2.1';
    private bool $sessionStartQueued = false;
    private ?ConsentDecisionInterface $consentDecision = null;

    public function __construct(
        private readonly Config $config,
        private readonly VisitorContext $visitorContext,
        private readonly MessagePublisher $publisher,
        private readonly StoreManagerInterface $storeManager,
        private readonly ConsentResolverInterface $consentResolver,
        private readonly RequestInterface $request,
        private readonly LoggerInterface $logger,
        private readonly StoreUrl $storeUrl,
        private readonly StoreConfigProviderInterface $storeConfigProvider
    ) {
    }

    /**
     * @param array<string, mixed> $attributes
     * @return bool true when the event was queued; false when config, consent or an error stopped it
     */
    public function enqueue(string $type, array $attributes = []): bool
    {
        try {
            return $this->enqueueInternal($type, $attributes);
        } catch (\Throwable $exception) {
            // Tracking must never break rendering, login, cart, or checkout.
            $this->logger->error('ConversionWax Last Mile could not enqueue an event.', [
                'event_type' => $type,
                'exception' => $exception,
            ]);
            return false;
        }
    }

    /** @param array<string, mixed> $attributes */
    private function enqueueInternal(string $type, array $attributes): bool
    {
        if ($this->isSpeculativeLoad()) {
            // Checked before visitorContext->get() so a page the shopper has
            // not opened neither reports an event nor touches their cookies.
            return false;
        }

        $storeId = (int) $this->storeManager->getStore()->getId();
        if (!$this->config->isConfigured($storeId)) {
            return false;
        }

        // The consent decision mirrors the ConversionWax platform's own
        // consentMode (ConversionWax\Connector\Api\ConsentResolverInterface) instead of
        // a Magento-only gate. Storage must be checked, and denied, before
        // visitorContext->get() is ever called, so no cookie is minted
        // without it.
        $decision = $this->resolveConsent($storeId);
        if (!$decision->isStorageGranted()) {
            return false;
        }

        $context = $this->visitorContext->get();
        if ($context === null) {
            // Identity could not be established for this response (eg a
            // cacheable page with no prior cookie); do not report a phantom
            // new visitor.
            return false;
        }

        if (!$decision->isMeasurementGranted()) {
            // Identity may still be usable elsewhere (eg a future Banner
            // personalization read); no event may ship to the collector.
            return false;
        }

        $eventId = bin2hex(random_bytes(16));
        $event = array_filter([
            'eventId' => $eventId,
            'type' => $type,
            'ts' => (int) round(microtime(true) * 1000),
            'path' => substr($this->eventPath($attributes), 0, 2048),
            'productId' => $attributes['productId'] ?? null,
            'orderId' => $attributes['orderId'] ?? null,
            'value' => $attributes['value'] ?? null,
            'currency' => $attributes['currency'] ?? null,
            'customerId' => $attributes['customerId'] ?? null,
            'emailHash' => $attributes['emailHash'] ?? null,
            'grossAmount' => $attributes['grossAmount'] ?? null,
            'subtotalAmount' => $attributes['subtotalAmount'] ?? null,
            'discountAmount' => $attributes['discountAmount'] ?? null,
            'taxAmount' => $attributes['taxAmount'] ?? null,
            'shippingAmount' => $attributes['shippingAmount'] ?? null,
            'netSalesAmount' => $attributes['netSalesAmount'] ?? null,
            // CWTASKS-128: product lines and coupon codes of a purchase (lists, never empty).
            'lineItems' => $attributes['lineItems'] ?? null,
            'discountCodes' => $attributes['discountCodes'] ?? null,
            // Customer name and email: only when the website turned on customer identity. The
            // emailHash above is sent either way.
            'profile' => $this->profile($attributes['profile'] ?? null, $storeId),
        ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);

        $isNew = $context['isNew'] && !$this->sessionStartQueued;
        $this->sessionStartQueued = $this->sessionStartQueued || $isNew;
        $payload = [
            'batchId' => $eventId,
            'schemaVersion' => 1,
            'sentAt' => $event['ts'],
            'storeId' => $this->config->getWebPropertyId($storeId),
            'visitorId' => $context['visitorId'],
            'sessionId' => $context['sessionId'],
            'session' => [
                'startedAt' => $context['startedAt'],
                'lastActivityAt' => $context['lastActivityAt'],
                'entryUrl' => substr($context['entryUrl'], 0, 2048),
                'entryReferrer' => $context['entryReferrer'],
                'isNew' => $isNew,
                'number' => $context['number'],
                'hadPurchase' => $context['hadPurchase'],
            ],
            'device' => [
                'ua' => substr((string) $this->request->getServer('HTTP_USER_AGENT'), 0, 1024),
            ],
            'platform' => 'magento',
            'capture' => 'hook',
            'sdk' => ['v' => self::SDK_VERSION],
            'events' => [$event],
        ];

        // Only set when resolvable: the collector rejects an explicit null,
        // it must be entirely absent when there is nothing to report.
        $geo = $this->extractGeo($context);
        if ($geo !== null) {
            $payload['geo'] = $geo;
        }

        $this->publisher->publishEvent([
            'version' => 1,
            'attempt' => 0,
            'storeViewId' => $storeId,
            'eventId' => $eventId,
            // Not part of the collector wire contract (payload above already
            // matches it exactly). Carried alongside for whichever consumer
            // stage ends up forwarding it as an X-Forwarded-For hop to the
            // collector, so the adapter path can eventually resolve geo the
            // same way the browser-event path already does.
            'clientIp' => $this->resolveClientIp(),
            'payload' => $payload,
        ]);

        return true;
    }

    /**
     * @return array{email?: string, firstName?: string, lastName?: string}|null null when customer
     *     identity is off or no field has a value
     */
    private function profile(mixed $profile, int $storeId): ?array
    {
        if (!is_array($profile) || !$this->storeConfigProvider->isCustomerIdentityEnabled($storeId)) {
            return null;
        }
        $clean = [];
        foreach (['email', 'firstName', 'lastName'] as $field) {
            $value = $profile[$field] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $clean[$field] = trim($value);
            }
        }

        return $clean === [] ? null : $clean;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function eventPath(array $attributes): string
    {
        if (is_string($attributes['path'] ?? null)) {
            return $attributes['path'];
        }
        // The guest cart mask id is a bearer credential for that cart.
        return (string) preg_replace('#/guest-carts/[^/]+#', '/guest-carts/-', $this->requestPath());
    }

    /**
     * Browsers load pages before a click (Hyva's default speculation rules
     * prefetch links on hover, or on viewport on mobile). Those requests run
     * the controller on a page cache miss, so without this a prefetched
     * checkout link reported a checkout_start the shopper never made.
     */
    private function isSpeculativeLoad(): bool
    {
        if (!$this->request instanceof HttpRequest) {
            return false;
        }
        foreach (['Sec-Purpose', 'Purpose', 'X-Purpose', 'X-Moz'] as $header) {
            $value = strtolower((string) $this->request->getHeader($header));
            if (str_contains($value, 'prefetch')
                || str_contains($value, 'prerender')
                || str_contains($value, 'preview')
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The URL rewrite router replaces the path info with the internal route
     * (/catalog/product/view/id/27), so storefront requests report the path the
     * visitor actually requested (/blue-shirt.html). Neither includes the query. Path info excludes the
     * store base path (/ocmlabs), so it is added back to match the URL the visitor sees.
     */
    private function requestPath(): string
    {
        if ($this->request instanceof HttpRequest) {
            $original = (string) $this->request->getOriginalPathInfo();
            if ($original !== '') {
                return $this->storeUrl->basePath() . $original;
            }
        }
        return $this->storeUrl->basePath() . $this->request->getPathInfo();
    }

    /**
     * Memoized per instance: Magento shares one EventQueue instance across a
     * single request, so multiple enqueue() calls in the same request (eg
     * page_view then add_to_cart) resolve consent once, not once per event.
     */
    private function resolveConsent(int $storeId): ConsentDecisionInterface
    {
        return $this->consentDecision ??= $this->consentResolver->resolve($storeId);
    }

    /**
     * Country/region for the collector's geo field. Magento has no geoip
     * database of its own to resolve an IP address, so this only has a
     * value when the store also runs the browser snippet and the collector
     * has already cached a resolved geo on the visitor's _cws cookie
     * (cookies.ts StoredSession.geo, "US,CA" compact form). Server-only
     * installs (no snippet) will still get NULL geo until the collector's
     * adapter path resolves it from an IP itself.
     *
     * @param array<string, mixed> $context
     * @return array{country: string, region?: string}|null
     */
    private function extractGeo(array $context): ?array
    {
        $raw = $context['geo'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $parts = explode(',', $raw, 2);
        $country = trim($parts[0]);
        if ($country === '' || strlen($country) > 64) {
            return null;
        }

        $geo = ['country' => $country];
        if (isset($parts[1])) {
            $region = trim($parts[1]);
            if ($region !== '' && strlen($region) <= 128) {
                $geo['region'] = $region;
            }
        }

        return $geo;
    }

    /**
     * Client IP, preferring the first X-Forwarded-For hop over REMOTE_ADDR -
     * the same precedence Magento's own
     * Magento\Framework\HTTP\PhpEnvironment\RemoteAddress uses when
     * configured to trust that header. Inlined here rather than injecting
     * that class, since wiring its alternative-headers argument needs a
     * di.xml entry outside this module's owned files.
     */
    private function resolveClientIp(): ?string
    {
        $forwardedFor = (string) $this->request->getServer('HTTP_X_FORWARDED_FOR');
        if ($forwardedFor !== '') {
            $firstHop = trim(explode(',', $forwardedFor)[0]);
            if ($firstHop !== '') {
                return substr($firstHop, 0, 64);
            }
        }

        $remoteAddr = (string) $this->request->getServer('REMOTE_ADDR');
        return $remoteAddr !== '' ? substr($remoteAddr, 0, 64) : null;
    }
}
