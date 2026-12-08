<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Test\Unit\Observer\Lastmile;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CWTASKS-101: a headless storefront runs through the graphql (and sometimes webapi_rest) area. Observers in
 * etc/frontend/events.xml never run there, so each storefront observer is registered in those areas too,
 * and an event that is already global is not registered again (it would queue twice).
 */
class HeadlessRegistrationTest extends TestCase
{
    private const NS = 'ConversionWax\Connector\Observer\Lastmile\\';
    private const PLUGIN = 'ConversionWax\Connector\Plugin\Lastmile\HeadlessCheckoutStartPlugin';

    private function root(): string
    {
        return dirname(__DIR__, 4);
    }

    /** @return array<int, string> "event observer-class" pairs */
    private function observers(string $file): array
    {
        $xml = simplexml_load_file($this->root() . '/' . $file);
        $this->assertNotFalse($xml, $file);
        $found = [];
        foreach ($xml->xpath('/config/event/observer') ?: [] as $observer) {
            $event = $observer->xpath('..')[0];
            $found[] = $event['name'] . ' ' . ltrim((string) $observer['instance'], '\\');
        }

        return $found;
    }

    /** @return string[] plugin classes on a type in one di.xml */
    private function plugins(string $file, string $type): array
    {
        $xml = simplexml_load_file($this->root() . '/' . $file);
        $this->assertNotFalse($xml, $file);
        $plugins = $xml->xpath(sprintf('/config/type[@name="%s"]/plugin', $type)) ?: [];

        return array_map(static fn ($plugin): string => ltrim((string) $plugin['type'], '\\'), $plugins);
    }

    /** @return array<string, array{0: string}> */
    public static function graphqlObservers(): array
    {
        return [
            'identity flush' => ['controller_front_send_response_before ' . self::NS . 'IdentityFlushObserver'],
            'generateCustomerToken' => ['customer_login ' . self::NS . 'IdentifyObserver'],
            'setGuestEmailOnCart' => ['sales_quote_save_after ' . self::NS . 'GuestQuoteEmailObserver'],
            'subscribeEmailToNewsletter' => ['newsletter_subscriber_save_after ' . self::NS . 'NewsletterSubscriberObserver'],
        ];
    }

    #[DataProvider('graphqlObservers')]
    public function testStorefrontObserversRunInGraphql(string $registration): void
    {
        $this->assertContains($registration, $this->observers('etc/graphql/events.xml'));
    }

    public function testRestTokenLoginIdentifies(): void
    {
        $this->assertContains('customer_login ' . self::NS . 'IdentifyObserver', $this->observers('etc/webapi_rest/events.xml'));
    }

    public function testGlobalCommerceObserversAreNotRegisteredAgainInAnArea(): void
    {
        $global = $this->observers('etc/events.xml');
        $this->assertContains('sales_quote_product_add_after ' . self::NS . 'AddToCartObserver', $global);
        $this->assertContains('checkout_submit_all_after ' . self::NS . 'PurchaseObserver', $global);
        foreach (['etc/frontend/events.xml', 'etc/webapi_rest/events.xml', 'etc/graphql/events.xml'] as $file) {
            foreach ($this->observers($file) as $registration) {
                $this->assertNotContains($registration, $global, $file . ' repeats a global observer');
            }
        }
    }

    public function testNoObserverIsRegisteredTwiceForTheSameEventInOneArea(): void
    {
        foreach (['etc/events.xml', 'etc/frontend/events.xml', 'etc/webapi_rest/events.xml', 'etc/graphql/events.xml'] as $file) {
            $registrations = $this->observers($file);
            $this->assertSame(array_values(array_unique($registrations)), $registrations, $file);
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function checkoutStartHooks(): array
    {
        return [
            'GraphQL setShippingAddressesOnCart' => ['etc/graphql/di.xml', 'Magento\QuoteGraphQl\Model\Cart\AssignShippingAddressToCart'],
            'GraphQL setBillingAddressOnCart' => ['etc/graphql/di.xml', 'Magento\QuoteGraphQl\Model\Cart\AssignBillingAddressToCart'],
            'REST shipping-information' => ['etc/webapi_rest/di.xml', 'Magento\Checkout\Api\ShippingInformationManagementInterface'],
            'REST billing-address' => ['etc/webapi_rest/di.xml', 'Magento\Quote\Api\BillingAddressManagementInterface'],
        ];
    }

    #[DataProvider('checkoutStartHooks')]
    public function testHeadlessCheckoutStartIsHooked(string $file, string $type): void
    {
        $this->assertContains(self::PLUGIN, $this->plugins($file, $type));
    }

    public function testShippingAddressManagementIsNeverHooked(): void
    {
        // Every quote save with items calls ShippingAddressManagementInterface::assign (ShippingProcessor), so a
        // plugin there sends checkout_start on the second add to cart (local 2.4.9 run, CWTASKS-101).
        foreach (['etc/graphql/di.xml', 'etc/webapi_rest/di.xml'] as $file) {
            $this->assertSame([], $this->plugins($file, 'Magento\Quote\Model\ShippingAddressManagementInterface'), $file);
        }
    }

    public function testTheHeadlessCheckoutPluginIsNeverGlobal(): void
    {
        // Admin order creation and cron also assign addresses; they are not a visitor's checkout.
        foreach (['etc/di.xml', 'etc/frontend/di.xml'] as $file) {
            $this->assertStringNotContainsString('HeadlessCheckoutStartPlugin', (string) file_get_contents($this->root() . '/' . $file));
        }
    }

    public function testTheQuoteColumnsAreDeclaredAndWhitelisted(): void
    {
        $xml = simplexml_load_file($this->root() . '/etc/db_schema.xml');
        $this->assertNotFalse($xml);
        $columns = array_map('strval', $xml->xpath('/schema/table[@name="quote"]/column/@name') ?: []);
        $this->assertSame(['cwax_visitor_id', 'cwax_session_id', 'cwax_checkout_started'], $columns);
        $whitelist = json_decode((string) file_get_contents($this->root() . '/etc/db_schema_whitelist.json'), true);
        $this->assertSame(array_fill_keys($columns, true), $whitelist['quote']['column']);
    }
}
