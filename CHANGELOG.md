# Changelog

## 1.2.1 (2026-12-10)

- Fix: sign-in and registration now send the customer's email hash, and the name and email when the website
  turned on "Show customer names and emails". Magento passes its customer model to `customer_login`, and that
  model answers `getEmail`, `getFirstname` and `getLastname` through magic getters, which the observer did not
  see, so sign-in identify events carried only the customer ID. Events now report `magento-1.2.1`.
- Upgrade: `composer require conversionwax/module-connector:^1.2.1`, then `bin/magento setup:upgrade`,
  `bin/magento setup:di:compile` in production mode, and `bin/magento cache:flush`. No database change.

## 1.2.0 (2026-12-10)

- New: signed-in customer name and email on `identify` and `purchase`, only when the website turned on
  "Show customer names and emails" in ConversionWax. The module reads `customerIdentity` from
  `GET /v1/integrations/config` (same call and 5 minute cache as the consent mode; missing means off).
  When on, `identify` from login and registration, and `purchase` of a registered customer's order, add
  an optional `profile` with `email`, `firstName` and `lastName` (empty values omitted). `emailHash` is
  sent as before. Guest checkout email, newsletter and quote email identifies never send a profile, and
  guest orders send none. With the switch off nothing changes on the wire. Neither the profile nor the
  email is written to a log.
- Upgrade: `composer require conversionwax/module-connector:^1.2`, then `bin/magento setup:upgrade`,
  `bin/magento setup:di:compile` in production mode (EventQueue has a new constructor argument), and
  `bin/magento cache:flush`. No database change. The config cache key is new (`cwax_banner_store_config_v2_`), so a downgrade never reads the new value. Events now report `magento-1.2.0`. Needs a collector that answers `customerIdentity`; an
  older one reads as off.

## 1.1.1 (2026-12-08)

- New: the `purchase` event carries `netSalesAmount`, the order subtotal minus its discount, before tax
  and shipping (the rule of the refund and cancel events). Reports then show net sales for every new
  order, not "No net amount" until a refund. Orders sent by an older version keep no net amount.
- Changed: the admin no longer says "Last Mile". The settings section is now Stores > Configuration >
  ConversionWax > Tracking, the storefront setting is Load tracking on Magento storefront, and the
  admin role resource is ConversionWax Tracking Configuration. Labels and help text only.
- Unchanged: the section id `conversionwax_lastmile`, every config path and saved value, the ACL
  resource id `ConversionWax_Connector::lastmile_config` (role grants stay), the queue and consumer
  names `conversionwax.lastmile.*`, and the `lm.js` URLs.
- Upgrade: `composer require conversionwax/module-connector:^1.1`, then `bin/magento setup:upgrade`,
  `bin/magento setup:di:compile` in production mode, and `bin/magento cache:flush`. No database change.

## 1.1.0 (2026-12-08)

- New: the entry URL of a session that Magento starts also keeps `dclid`, `rdt_cid`, `gad_source`,
  `gad_campaignid` and `pp`. All 12 click ids and the extra ad parameters that the collector stores in
  `ad_params` now reach it. Every other query parameter is still dropped. Consent behavior is unchanged.
  CWTASKS-140, CWTASKS-260.
- Fix: the entry URL never holds a cut click id. A click id or ad parameter value over 200 characters is
  dropped, not cut. `utm_source`, `utm_medium` and `utm_campaign` are kept at any length, as before.
  Over 20 parameters or 2048 characters, whole parameters are dropped: other `utm_*` and ad parameters
  first, then the three campaign parameters, click ids last.
- Fix: a same-host Referer is read up to 8192 characters (was 2048), so a long landing URL keeps a click id
  at its end. A longer Referer is cut back to its last whole parameter.
- Upgrade: `composer require conversionwax/module-connector:^1.1`, then `bin/magento cache:flush`. No
  database change.

## 1.0.0 (2026-12-08)

- Changed: the Magento module is now `ConversionWax_Connector` (was `Cwax_Banner`) and the PHP
  namespace is `ConversionWax\Connector` (was `Cwax\Banner`). Needs `setup:upgrade`.
- New: a data patch moves widgets, widget placements, admin role permissions and setup records to the
  new name. Settings, tokens, database columns, queues, cookies and headers are unchanged.
- By hand: rename theme overrides and any custom `di.xml` or code that names the old module.

## 0.8.0 (2026-12-08)

- Changed: the Composer package is now `conversionwax/module-connector` (was `cwax/banner`). The module
  name `Cwax_Banner`, the PHP namespace and all settings are unchanged.
- Upgrade: `composer remove cwax/banner`, then `composer require conversionwax/module-connector:^0.8`,
  then `bin/magento setup:upgrade` and `bin/magento cache:flush`. `composer update` alone does not move
  to the new name.

## 0.7.0 (2026-12-01)

- New: server commerce events read the visitor and session ids from the `X-Cwax-Visitor-Id` and
  `X-Cwax-Session-Id` request headers first, then the `_cwid` / `_cws` cookies, then the ids stored on
  the quote, then a Magento mint. A value that is not a UUID is ignored. Ids from a header or the quote
  are never written back as cookies. Under `wait_for_consent` a valid session header counts like the
  lm.js `_cws` cookie, and for the purchase only, the session stored on the cart does too.
- New: quote columns `cwax_visitor_id`, `cwax_session_id` and `cwax_checkout_started`
  (`etc/db_schema.xml`, needs `setup:upgrade`). The cart keeps the ids of its first queued event, so
  `placeOrder` or a payment callback without headers or cookies joins the same visitor and session.
- New: `checkout_start` for a headless checkout, once per quote: the first GraphQL
  `setShippingAddressesOnCart` / `setBillingAddressOnCart` (QuoteGraphQl `Assign*AddressToCart`; not
  `ShippingAddressManagementInterface`, which every quote save with items calls), or REST `shipping-information` /
  `billing-address`. Luma's REST calls after its checkout page send nothing more.
- New: `identify` on GraphQL `generateCustomerToken` and REST customer token (`customer_login` in the
  graphql and webapi_rest areas), on GraphQL `setGuestEmailOnCart` and `subscribeEmailToNewsletter`.
  The identity flush also runs in the graphql area.
- Fix: before this change a cross-host GraphQL add to cart or `placeOrder` minted a new visitor and
  session on every request (the cookies never reached Magento and were never written back), so server
  events never joined the browser views.

## 0.6.3

- New (CWTASKS-254): a category page queues the lm.js context `category` (id), `categoryName` and
  `categoryUrl` (path and query) so the collector can keep the last viewed category claim. Name and
  path are left out when they fail the cookie contract rules. Consent flow unchanged.

## 0.6.2

- New (CWTASKS-128): `refund` events now carry `refundLines` (one per refunded order line:
  `lineId` = the order item id that the `purchase` event sent as `lineId`, `quantity` = refunded
  quantity, `amount` = row total minus discount, before tax, in the order currency). A child item
  of a configurable or bundle product is added to its parent line, so each line is sent once.
  Amounts come from the items that Magento counts in the credit memo subtotal, so they add up to
  `refundAmount` (except a shipping discount, see README "Refunds and cancels"). Lines with no
  refunded quantity are left out. A line that cannot be read (for example a fractional quantity)
  leaves the whole list out, and more than 500 lines too; the refund event with `refundAmount`
  still goes out. Product reports then show refunded quantity and amount per product line.

## 0.6.1

- New (CWTASKS-128): purchase events now carry `lineItems` (one per visible order item: item id,
  product id, the chosen simple product id for a configurable item, SKU, name, ordered quantity,
  unit price and item discount, in the order currency) and `discountCodes` (the order coupon code or codes; the
  amount only for a single code). Product and price data only: no customer data and no custom
  options. A line that cannot be read (for example a fractional quantity) leaves the whole list
  out. Needs a collector with CWTASKS-128 (lastmile 75b77d5 or later) and BigQuery
  `migrate_lastmile.order_line_items.sql` on that project to store them; an older collector
  accepts the purchase and ignores the two lists.

## 0.6.0

- New (CWTASKS-100): `identify` before an order exists, from the guest checkout email (saved on
  the quote, or Luma `set-payment-information`) and from newsletter signup. Email hash only for
  guests, plus customer ID for a logged-in signup. One identify per identity per request, and once
  per Magento session for guest email and newsletter. Adds the `Magento_Newsletter` dependency.
  See README "Guest email and newsletter identify".
- New (CWTASKS-159): Last Mile `refund` events for full and partial credit memos and `cancel`
  events for order cancels, with `refundAmount` and `netSalesAmount` (net after the change,
  before tax and shipping). They use the server order event shape of the collector route
  `/v1/integrations/events` and the same queue and consumer. See README "Refunds and cancels".
- Cart for the banner embed (CWTASKS-132): every storefront page sets `window.cwaxCart`
  (`total` = cart section `subtotalAmount`, `currency` = store view currency, `items` =
  `summary_count`) and dispatches `cwax:cart` on each cart change, from Magento customer data on
  Luma and `private-content-loaded` on Hyva. No cart value in cached HTML, nothing sent to a
  server. Needs the embed with cart support (conversionwax_js CWTASKS-132) to have any effect.

## 0.5.5

- Fix: creating an account sent two `identify` events, because Magento dispatches
  `customer_register_success` and then `customer_login` for the new customer in the same request.
  The visit page showed "Account link observed" twice (prod test 2026-11-15). The observer now
  sends one `identify` per customer per request. Identity data was not affected.

## 0.5.4

- Fix: `checkout_start` was recorded once per Magento checkout session, and that session outlives
  an order. A shopper who placed an order and then checked out again in the same session (prod
  order 020263316) got no `checkout_start`. The once-only guard is now keyed by quote id, so a
  reload of the same cart is still ignored but a new cart counts. Earlier rows are not corrected.

## 0.5.3

- Fix: 0.5.2 built the purchase amounts but the event queue dropped them, so `grossAmount`,
  `subtotalAmount`, `discountAmount`, `taxAmount` and `shippingAmount` never reached the
  collector (prod order 020263306 arrived with all five NULL). The queue now forwards them.
  Earlier rows are not corrected.

## 0.5.2

- Purchase events now carry `grossAmount` (grand total), `subtotalAmount`, `discountAmount`
  (absolute value), `taxAmount` and `shippingAmount` as decimal strings in the order currency.
  An amount Magento does not report is left out. `value` and `currency` are unchanged. Needs a
  collector that accepts these fields (the current one does). Earlier rows are not corrected.

## 0.5.1

- `checkout_start` is now recorded only when the checkout page renders. It used to fire before
  Magento's guest-checkout check, so a guest on a store with guest checkout disabled was counted
  as starting checkout and then redirected to the cart.
- Server events carry the store base path. A store installed under a path such as `/ocmlabs`
  reported `/checkout/` instead of `/ocmlabs/checkout/`.
- `add_to_cart` records the page the visitor added from (the same-host Referer path) instead of
  the add-to-cart POST URL. Without a usable Referer it falls back to the request path.
- Earlier rows are not corrected.
- Docs and admin text: the Integration ID is on the install's Connect Magento step in
  ConversionWax. The Magento install never had an Embed code tab.

## 0.5.0

Breaking. Needs the Last Mile release with commit ec3b503 or later: the collector must serve
`/v1/config/<integrationId>` for Magento installs with `serverCommerce: true` (an older collector
answers 404, and `lm.js` then tracks nothing), and `lm.js` must support `['context', ...]` and
`serverCommerce` (an older `lm.js` ignores the product context, so no `product_view` is sent, and
could also pick up dataLayer commerce events).

- `page_view` and `product_view` now come from the Last Mile browser snippet (`lm.js`), which the
  module loads on every storefront page on Luma and Hyva themes. Pages served by the
  built-in full-page cache, Varnish or a CDN such as Cloudflare were invisible before: a cache hit
  never ran the product controller (no `product_view`), and a CDN or Varnish hit never reached PHP
  (no `page_view` after the session start). A page view now causes no request to Magento PHP.
- There is no static `lm.js` tag: a small inline script queues the page's product
  (`['context', { productId: '<sku>', pageType: 'product', platform: 'magento' }]`) on the array
  form of `window.cw` and then injects the tag. With Cookie Restriction Mode on, it waits for the
  visitor's Allow (or an existing allow cookie), queues `['consent', true]` and only then injects
  the tag, once, so `lm.js` sets no cookie and calls no collector before consent, whatever the
  install's consent mode. The module no longer installs a `window.cw` object or a `consentState`
  shim of its own: `lm.js` provides `cw.consentState()` and the `cw:consent` event.
- Cart, checkout, login and order events stay server events and read `lm.js`'s `_cwid` and `_cws`
  (session id) cookies, so browser and server events join on visitor and session. Magento mints
  `_cwid` and a session only on uncacheable commerce responses (add to cart, checkout, order
  placement, login, registration) when consent is granted and `_cwid` is missing, and sends an
  existing `_cwid` again on those responses so Safari's 7-day limit on script-written cookies does
  not cut the visitor short. It never sets a cookie on a cacheable response.
- The `PageViewObserver` and `ProductViewObserver` server observers are removed, so an uncached
  page is not counted twice.
- Product pages render `<meta name="cwax-product" content="<sku>">` in the head. It is the same for
  every visitor, so it is safe in the full-page cache, and another front end can read it.
- Browser prefetch and prerender requests (`Sec-Purpose`, `Purpose`, `X-Purpose` or `X-Moz` with
  prefetch, prerender or preview) no longer send Last Mile events or touch visitor cookies.
- New setting: Integration ID (`conversionwax_lastmile/connection/integration_id`), from the
  install's Embed code tab in ConversionWax, checked as a UUID at save time. Without it no `lm.js`
  tag is added and no views are tracked.
- Renamed setting: Enable Hyva Support (`connection/hyva_enabled`) is replaced by Load Last Mile on
  Magento storefront (`connection/storefront_snippet`, default Yes), one switch for Luma and Hyva.
  No means another front end runs its own `lm.js`; server commerce events are sent either way. A
  data patch gives every store view on a Hyva theme (the theme or a parent under `Hyva/`) whose
  effective Enable Hyva Support was No the new setting = No at its store-view scope, so it stays
  off. Luma store views never read the old setting and now load `lm.js` by default. The old rows are
  deleted.
- Removed settings: Browser Snippet Installed (`consent/snippet_installed`) and Server-Only Fallback
  Policy (`consent/fallback_policy`), and the Consent group. A consent mode that cannot be resolved
  from ConversionWax now always denies server events (it was the Deny default before). The stored
  values are deleted by the same data patch.
- Retired: the `_cwms` cookie (lm.js's `_cws` is the only session cookie), the `cwax-visitor`
  private-content section and its `customer/section/load` requests, the visitor-sync scripts (Luma
  RequireJS component and Hyva start-up), the `_cwer` referrer cookie, and the server-side
  `/v1/session` call that minted `_cws` and `_cwvs` from Magento (`lm.js` does that now). The buyer
  claims (`hp`, `lp`) in `_cwvs` are no longer refreshed by Magento right after an order.
- The tag sets `data-cwax-gpc="honor"`, so Global Privacy Control stops `lm.js` as it already
  stopped server events.

## 0.4.1

- Last Mile events now report the URL the visitor requested (for example `/blue-shirt.html`), not
  the internal route the URL rewrite resolves to (`/catalog/product/view/id/27`). Pages without a
  rewrite and REST calls are unchanged, and guest cart ids are still masked.
- Tests now pin that each product page request sends one `product_view` and one `page_view`, that
  a delivered message is never queued again, and that a retry keeps its event id.

## 0.4.0

- The collector endpoint is no longer a merchant setting. A new Environment select (Production by
  default, or Staging) picks a fixed ConversionWax collector host.
- Server events now go to `/v1/integrations/events` on the selected host. The old
  `/v1/integrations/magento/events` route is no longer used.
- The session call uses the same selected host.
- Consent mode is now read from `GET /v1/integrations/config` with the connection token as a Bearer
  header. The old `/v1/config/<websiteId>` lookup is gone. Caching and the fallback on errors are
  unchanged. A store with no token makes no request.
- The `conversionwax_lastmile/connection/endpoint` setting and its default are removed. Any saved
  value is ignored, so no data patch is needed.
- Admin help text no longer shows a URL.

Releases up to 0.3.2 are recorded in their git tags and release commits.
