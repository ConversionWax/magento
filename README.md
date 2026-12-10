# ConversionWax for Magento

Magento 2 module `ConversionWax_Connector` provides the existing ConversionWax banner widget and the native
server-event tracking integration.

## Last Mile architecture

Page and product views come from the Last Mile browser snippet (`lm.js`), which the module loads on
the storefront (see "Views come from lm.js" below). Cart, checkout, login and order events stay on
the server: storefront observers only build a small event envelope and publish it to Magento's
`conversionwax.lastmile.events` queue. They never call ConversionWax over HTTP. The queue consumer
performs authenticated delivery, so a slow or unavailable collector is outside page rendering,
cart, login, and checkout requests.

This module declares its queues, publisher, and consumers explicitly on Magento's database queue
(`connection="db"` in `etc/queue_topology.xml`, `etc/queue_publisher.xml`, and
`etc/queue_consumer.xml`). It does not use RabbitMQ or ActiveMQ Artemis and does not auto-detect
one; the database transport is every Magento 2 install's built-in option and needs no broker.
Moving to an AMQP broker would require changing this module's queue XML and adding an AMQP package
dependency, neither of which this release does.

Both the `conversionwax.lastmile.events` queue and the `conversionwax.lastmile.failed` queue are
processed only when Magento's `consumers` cron group is running (see "Run the consumer" below).
Publishing an event only writes a row to `queue_message`; nothing else moves that row until a
consumer process reads it, so a stopped or excluded `consumers` cron group means events queue up
and never ship, even though enqueuing keeps succeeding silently on the storefront.

Transient delivery failures retry eight times with consumer-side backoff. Permanent failures and
exhausted retries move to the `conversionwax.lastmile.failed` queue, where a dedicated consumer
logs the failure metadata (event ID, attempt count, reason, failure time) at error level and lets
the message complete. No event payload, PII, or connection token is ever written to Magento logs,
and none is retained once that log line is written: the failed queue is a drain point for cleanup,
not a replay buffer.

## Events

| Source | Last Mile event | Key data |
| --- | --- | --- |
| `lm.js` in the browser, every page | `page_view` | path, referrer, device (snippet provenance) |
| `lm.js` on a product page | `product_view` | SKU from `cw.push(['context', ...])` |
| `sales_quote_product_add_after` | `add_to_cart` | SKU, including REST and GraphQL quote mutation |
| Checkout page render (after the controller) | `checkout_start` | path |
| First address of a headless checkout (GraphQL or REST, see "Headless storefronts") | `checkout_start` | once per quote |
| `checkout_submit_all_after` | `purchase` | increment ID, grand total, currency, customer, first SKU (and `profile` of a registered customer when customer identity is on) |
| `customer_login` (storefront login, GraphQL `generateCustomerToken`, REST customer token) | `identify` | customer ID, SHA-256 email hash (and `profile` when customer identity is on) |
| `customer_register_success` | `identify` | customer ID, SHA-256 email hash (and `profile` when customer identity is on) |
| `sales_order_creditmemo_refund`, then the first save of that credit memo | `refund` | increment ID, credit memo ID, `refundAmount`, `netSalesAmount`, currency |
| `order_cancel_after` | `cancel` | increment ID, `cancelledAt`, `netSalesAmount`, currency |

Raw email addresses and visitor IP addresses are not sent by Magento, except for the customer profile
described in "Customer names and emails" below, which is off by default.

### Customer names and emails

When the website turns on "Show customer names and emails" in ConversionWax, the collector's
`GET /v1/integrations/config` answer carries `customerIdentity: true` (cached for 5 minutes with the
consent mode; a missing field means off). Then, and only then, these events add an optional `profile`
object with the signed-in customer's `email`, `firstName` and `lastName` (empty values are left out):

- `identify` from `customer_login` and `customer_register_success`: first and last name and email of the
  customer.
- `purchase` of an order that has a customer ID (a registered customer): the order's `customer_email`,
  `customer_firstname` and `customer_lastname`. Guest orders send no profile.

`emailHash` is sent as before. Guest checkout email, newsletter and quote email identifies never send a
profile. With the switch off the events are byte for byte those of 1.1.1. The profile is never written
to the Magento log: queue and failure logs name only the event ID, attempt and reason. The consent rules
are unchanged: no consent, no event.

### Refunds and cancels

Each full or partial credit memo (admin, REST refund order or refund invoice) sends one `refund`.
Each order cancel (admin, REST, pending order cleanup cron) sends one `cancel`. They are server order
events: visitor `server`, session `server-order-events`, `session.isNew` false, no customer ID, email
hash, device or IP. Consent is not checked, because the events carry no visitor data. The order's
store view config decides whether they are sent.

- `refundAmount` = credit memo subtotal minus its discount. No tax, shipping or adjustments.
- `netSalesAmount` = order net after the change: subtotal minus canceled and refunded subtotal, minus
  the discount that is still applied. No tax, shipping or adjustments. A full cancel or a full refund
  gives `0`. A discount that includes tax (Apply Discount On Prices: Including Tax) is counted without
  its tax part (discount tax compensation), in `refundAmount` too. The canceled discount is capped at
  the discount not yet invoiced, because Magento 2.4.6 stores too large a `discount_canceled` on a
  partly invoiced order.
- Amounts and currency are the order currency, the same as the `purchase` event.
- `refundLines` (0.6.2) = the refunded lines of the credit memo: `lineId` (the order item id, the same
  `lineId` as the `purchase` line), `quantity` (refunded quantity, a whole number) and `amount` (row
  total minus discount, before tax). A configurable or bundle child item is counted on its parent
  line, and the amount comes from the item that Magento counts in the credit memo subtotal (the parent
  of a configurable, the children of a dynamic bundle). Lines with no refunded quantity are left out.
  If any line cannot be read, or there are more than 500, no `refundLines` are sent; the refund event
  still goes out. The line amounts add up to `refundAmount`, except when shipping with a shipping
  discount is refunded: Magento puts that shipping discount in the credit memo discount.
- `eventId` is `refund-<credit memo entity ID>` or `cancel-<order increment ID>`, so a retry is
  deduplicated.
- An error never stops the refund or the cancel. It is logged.
- Since 1.1.1 the `purchase` event also carries `netSalesAmount`: the placed order's subtotal minus its
  discount, before tax and shipping, by the same rule. Orders placed with an older version show "No net
  amount" in ConversionWax reports until they are refunded or canceled.

### Views come from lm.js

A page served from Magento's built-in full-page cache, Varnish, Fastly, Cloudflare or another CDN
never runs the product controller, and a CDN hit never reaches PHP at all, so a server observer
cannot see those views. The module therefore adds the Last Mile browser snippet (`lm.js`) to every
storefront page, on Luma and Hyva themes alike, and `lm.js` sends `page_view` and `product_view`
straight to the ConversionWax collector. A page view costs no request to Magento PHP: the inline
script that loads it is the same for every visitor, so it is safe in any HTML cache.

The module renders one inline script in the page head and no static `lm.js` tag. The script
queues on the array form of `window.cw`, which `lm.js` drains when it loads and then replaces with
its live API, and then injects the tag itself (appended to `document.head`):

```html
<script async src="https://assets.conversionwax.com/lastmile/v1/lm.js"
        data-cwax-site-id="WEBSITE_ID" data-cwax-integration-id="INTEGRATION_ID"
        data-cwax-gpc="honor"></script>
```

- On a product page it first queues `['context', { productId: '<SKU>', pageType: 'product',
  platform: 'magento' }]`. The SKU is the same `productId` the server commerce events use. The
  product page also keeps `<meta name="cwax-product" content="<SKU>">` for any other front end.
- On a category page (0.6.3) it queues `['context', { category: '<id>', categoryName: '<name>', categoryUrl:
  '<path and query>', pageType: 'category', platform: 'magento' }]`, so lm.js sends a category view
  and the collector can set the last viewed category (`lc`) claim (CWTASKS-254). The name (1 to 40
  characters, no `< > { } "` or backslash) and path (1 to 64 URL-safe characters) are sent only when
  they pass the cookie contract rules; otherwise only `category` is sent. Nothing is sent before
  consent: lm.js gates on it.
- Magento Cookie Restriction Mode off: the tag is injected at once and `lm.js` applies the install's
  own consent mode.
- Restriction on and cookies already allowed (`user_allowed_save_cookie`): it queues
  `['consent', true]` and injects the tag at once.
- Restriction on and not allowed yet: nothing more. `lm.js` is not loaded, so it sets no cookie and
  calls no collector, whatever the install's consent mode. When the visitor clicks Allow (Hyva's
  `user-allowed-save-cookie` window event, Luma's `user:allowed:save:cookie` jQuery event) it queues
  `['consent', true]` and injects the tag, once, without a page load.

`lm.js` finds the injected tag through `document.currentScript` (or `script[data-cwax-site-id]`).

The collector serves Magento installs a config with `serverCommerce: true` and no commerce
patterns, so `lm.js` sends views, `identify` and `track` only. Cart, checkout, login and order
events stay server events, whatever caches the HTML. A visitor whose browser blocks `lm.js` (or
has JavaScript off) sends no views; there is no server fallback for views. Browser prefetches and
prerenders run no snippet code until the page is shown, and server events skip prefetch and
prerender requests (`Sec-Purpose`, `Purpose`, `X-Purpose`, `X-Moz`).

The Staging environment loads the staging build
(`https://dev.assets.conversionwax.com/lastmile/v1/lm.js`), which reports to the staging collector.
`lm.js` does not start on `localhost`, `*.localhost` or `*.local` hosts.

### Guest email and newsletter identify

Two more sources send `identify`, with the same email hash as login (EmailHasher) and the visitor's
`_cwid` and `_cws`, so the visit is joined to the email before an order exists:

| Source | Area | Key data |
| --- | --- | --- |
| Guest email saved on the quote (`sales_quote_save_after`, email changed, no customer): Hyva Checkout, other one page checkouts, and the order placement | storefront, REST | email hash only |
| Luma guest `set-payment-information` (plugin on `GuestPaymentInformationManagementInterface::savePaymentInformation`) | REST | email hash only |
| Newsletter signup (`newsletter_subscriber_save_after`, into Subscribed or Not Activated) | storefront | email hash; customer ID when logged in |

- Luma checkout keeps the guest email in the browser until a payment method calls
  `set-payment-information` or the order is placed. The email availability check
  (`customers/isEmailAvailable`) is not used: it does not save the email and runs while the guest
  types.
- One identify per identity (customer ID plus email hash) per request for every source. Guest
  checkout and newsletter also send it once per Magento session: the session keeps the last
  identity that was queued (a hash, never the email), so a reload sends nothing and a changed email
  sends a new identify. A signup during registration does not add a second identify.
- Consent is the same as for every commerce event: no storage consent, no measurement consent, or
  no connection means nothing is queued, and the identity is not remembered.
- The newsletter confirmation link sends nothing. Admin, cron and GraphQL saves send nothing.
- An error is logged and never stops checkout or the signup.

## Goals

A goal is a store action that is not an order, like a newsletter signup, a contact form, a quote
request or an account created. Magento stores have the same goals as every other ConversionWax
website. The module adds no goal code and has no goal setting: goals come from `lm.js`, which the
module already loads ("Views come from lm.js").

There are two kinds of goal:

- **Page goal.** A visitor views a page, for example a CMS thank-you page at `/thank-you`. No
  code is needed, because `lm.js` already sends every page view.
- **Event goal.** A visitor does an action. Send a named event from a template with a
  `data-cw-event` attribute or with `cw.track`.

### Send an event with `data-cw-event`

A `<form>` with `data-cw-event` sends the event on submit. Any other element sends it on click.
Props come from `data-cw-prop-<key>` attributes. `lm.js` never reads input values.

Luma, for example in your theme copy of `Magento_Newsletter::subscribe.phtml`:

```html
<form class="form subscribe" data-cw-event="newsletter_signup" action="..." method="post">
```

Hyva, for example a quote request button in your theme:

```html
<button type="button" data-cw-event="quote_request" data-cw-prop-source="product_page">Request a quote</button>
```

### Send an event with `cw.track`

Use the queue form. It works before and after `lm.js` has loaded:

```html
<script>(window.cw = window.cw || []).push(['track', 'wishlist_add']);</script>
```

In a Hyva Alpine component: `@click="(window.cw = window.cw || []).push(['track', 'wishlist_add'])"`.

### Rules

- Event names use lowercase letters, digits and underscores, start with a letter, have 64
  characters at most and are not `purchase`. A bad name is dropped.
- Props must never carry personal data (emails, names, phone numbers, IDs). Such values are
  dropped.
- A form event counts the submit, not a successful save on the server.
- Consent is the same as for views. With Cookie Restriction Mode on, nothing is sent before the
  visitor allows cookies.
- Each visitor can send 30 events per minute. Events over that limit are dropped.
- Clear the full page cache after you change a template.

### Make it a goal

After the first event arrives (about 10 minutes), open the website in ConversionWax and go
to Settings > **Goals**. The event name is in the list of events seen in the last 30 days.
Mark it as a goal, give it a label and, if you want, a value. For a page goal, choose **A visitor
views a page** and enter the page path. A website can have up to 20 goals.

Tested on 2026-11-16 with module 0.5.5 on a live store: a button click and a form submit with
`data-cw-event` each reached the collector and showed in the list of events seen.

## Visitor identity

`lm.js` owns visitor identity on the storefront. It writes the first-party cookies `_cwid` (visitor
UUID, 400 days), `_cws` (session, URI-encoded JSON with the session id `sid`) and `_cwvs` (the
collector-signed visitor summary), as described in the Last Mile cookie contract (C1). It applies the
install's consent mode (`wait_for_consent` or `capture_immediately`) itself, and deletes the three
cookies when consent is withdrawn.

Server commerce events read `_cwid` and `_cws.sid`, so server and browser events join on the same
visitor and session. They take the session count and has-purchased flag from the `_cwvs` claims.
Magento writes cookies only on responses that are never cacheable (an add to cart, login,
registration or order POST, a REST order call, the checkout page), never on a cacheable page:

- With storage consent and no `_cwid` (because `lm.js` is blocked, or another front end runs it), it
  mints `_cwid` and a session. Its own `_cws` carries an extra `"mg": 1` key; Magento keeps that
  session alive for 30 minutes of inactivity and never rewrites a session `lm.js` started.
- It sends the existing `_cwid` again with `Set-Cookie` (same value, Max-Age 400 days, `Path=/`,
  `SameSite=Lax`, `Secure`, not `HttpOnly`). Safari limits a cookie written by script to 7 days, or 24
  hours after a tracked link, but not one set by an HTTP response.

The module has no private-content section, no `_cwms` cookie and no visitor-sync script any more.

## Headless storefronts

Since 0.7.0. A store with its own front end (PWA Studio, Next.js) sets **Load tracking on Magento storefront** to
No and loads `lm.js` on that front end with this install's Website ID and Integration ID. Full guide:
`docs/install-magento-headless.md` in the conversionwax_lastmile repo.

- The `_cwid` and `_cws` cookies of the front end never reach the Magento API host. The front end sends
  the ids on every GraphQL and REST call as `X-Cwax-Visitor-Id` and `X-Cwax-Session-Id`
  (`lastMileHeaders()` in `@conversionwax/lastmile`). The store's CORS setup must allow both headers;
  the module does not change CORS.
- Identity order for a server event: the headers, the cookies, the ids stored on the quote
  (`cwax_visitor_id`, `cwax_session_id`), a Magento mint. A header value that is not a UUID is ignored.
  Ids from a header or the quote are never written as cookies.
- The quote keeps the ids of its first queued event and is updated when they change, so `placeOrder` or
  a payment callback without the headers joins the cart's visitor and session.
- Under `wait_for_consent`, a valid `X-Cwax-Session-Id` counts like the lm.js `_cws` cookie (lm.js has a
  session only after `cw.consent(true)`). For the purchase only, the session stored on the cart counts too
  (it is stored only after a consented event of that cart), so a `placeOrder` without the header is sent. Keep Magento Cookie Restriction Mode off on a headless store:
  Magento cannot see the front end's `user_allowed_save_cookie`, so with it on no server event is sent.
- Areas: add to cart and purchase are global. In `graphql`: identity flush, `customer_login`, guest
  email (`sales_quote_save_after`), newsletter signup, and `checkout_start` on the first
  `AssignShippingAddressToCart` or `AssignBillingAddressToCart` (QuoteGraphQl) of a quote. Not
  `ShippingAddressManagementInterface`: every quote save with items calls it. In `webapi_rest`: also `customer_login` and `checkout_start` on `saveAddressInformation` or a
  billing address `assign`. `checkout_start` is claimed once per quote (`cwax_checkout_started`); a Luma
  checkout that rendered the checkout page sends no second one.
- No server page or product views in any mode: the browser sends them.

## Install or upgrade

The Composer package is `conversionwax/module-connector`. The Magento module name is `ConversionWax_Connector`.

```bash
composer config repositories.conversionwax vcs https://github.com/ConversionWax/magento.git
composer require conversionwax/module-connector:^1.0
```

Before 0.8.0 the package was `cwax/banner`. To upgrade from it, remove the old name first. Do not run
`setup:upgrade` between these two commands, and do not run `module:uninstall`.

```bash
composer remove cwax/banner
composer require conversionwax/module-connector:^1.0
```

1.0.0 also renamed the Magento module from `Cwax_Banner` to `ConversionWax_Connector`. `setup:upgrade`
moves widgets, widget placements, admin role permissions and the setup records to the new name.
Settings, the connection token, queues and cookies do not change. Do these by hand:

- Rename theme overrides from `app/design/**/Cwax_Banner/` to `ConversionWax_Connector/`.
- A manual install: delete `app/code/Cwax/Banner` and copy the new version to
  `app/code/ConversionWax/Connector`.
- Custom `di.xml` or code that names a `Cwax\Banner` class: use `ConversionWax\Connector`.
- A widget tag saved in a third-party extension's own table keeps the old name and renders nothing.
  Replace `Cwax\Banner` with `ConversionWax\Connector` there.
- If your deployment commits `app/etc/config.php`, run `setup:upgrade` locally and commit it.

A manual copy in `app/code/ConversionWax/Connector` also works. Then run:

```bash
bin/magento module:enable ConversionWax_Connector
bin/magento setup:upgrade
bin/magento cache:flush
```

`setup:upgrade` also adds the quote columns `cwax_visitor_id`, `cwax_session_id` and
`cwax_checkout_started` (headless storefronts).

The package requires PHP 8.1 or later and Magento 2.4.

## Connect a site

1. In ConversionWax, open the website and add a Magento install under Settings >
   Integrations.
2. The install's Connect Magento step lists every setting under the name Magento Admin uses:
   ConversionWax Website ID, Integration ID and Connection Token. Generate the token there and
   copy it immediately (it is shown once).
3. In Magento Admin, open Stores > Configuration > ConversionWax > Tracking.
4. Set Enabled to Yes and enter the ConversionWax Website ID, Integration ID and Connection Token.
5. Leave Environment on Production. Choose Staging only to test against the ConversionWax staging
   service.
6. Leave Load tracking on Magento storefront on Yes, unless another front end already loads its
   own `lm.js` for this website. Flush the cache.

Settings (all can be set per store view):

- **ConversionWax Website ID.** The `data-cwax-site-id` of the tag and the `storeId` of every server
  event.
- **Integration ID.** The install's id, shown on its Connect Magento step in ConversionWax. It must be a UUID (checked at save
  time). While it is empty, Magento adds no `lm.js` tag, so no views are tracked; server commerce
  events do not need it.
- **Connection Token.** Authenticates server events and the consent mode lookup. Stored encrypted.
- **Environment.** Production or Staging. Each maps to a fixed collector host and `lm.js` URL in the
  module; no URL is a setting.
- **Load tracking on Magento storefront** (default Yes). One switch for Luma and Hyva. No means
  another front end (for example a headless storefront) runs its own `lm.js`: the module adds no tag
  and no browser script, and keeps sending server commerce events.

The token is shown once by ConversionWax, stored only as a SHA-256 digest centrally, and stored by
Magento using its encrypted configuration backend. Configure values per store view when different
Magento storefronts map to different ConversionWax websites.

## Consent

In the browser, `lm.js` decides. Its `window.cw.consentState()` returns `'granted'`, `'denied'` or
`'pending'` (`pending` under `wait_for_consent` before any decision), and `window` dispatches
`cw:consent` with `{ detail: { state } }` on every change; `granted` is dispatched only once the
cookies exist. Before `lm.js` has loaded (or, under restriction, before Allow), `window.cw` is the
plain array queue and has no `consentState`; readers fall back to cookie presence. The ConversionWax banner embed reads these.

**A store using a third-party CMP (OneTrust, Cookiebot, etc.) under `wait_for_consent` must wire that
CMP to call `cw.consent(true)` (and `cw.consent(false)` on decline)**, or push
`['consent', true|false]` onto `window.cw` before `lm.js` loads. The module only forwards Magento's
own cookie notice. A CMP that never calls `cw.consent()` leaves every visitor `pending`: no views,
no `_cws`, and no server events (see below).

**With Magento Cookie Restriction Mode on, `lm.js` is only loaded once the visitor has allowed
cookies** (see "Views come from lm.js"), so under either consent mode nothing runs in the browser
before that decision. A visitor who never clicks Allow is not tracked at all.

On the server, a composite of small resolvers (`ConversionWax\Connector\Api\ConsentResolverInterface`, wired in
`etc/di.xml`) decides whether a server commerce event may be sent. Each resolver either abstains,
grants, or denies two named signals, `storage` (may `_cwid`/`_cws` be read or minted at all) and
`measurement` (may an event be published to the queue). A signal is only ever `true` in the final
decision when at least one resolver granted it and no resolver denied it - any single denial vetoes
that signal for the whole request, no matter how many resolvers granted it.

Resolvers included in this module:

- **Global Privacy Control.** A `Sec-GPC: 1` request header denies both signals unconditionally.
  Its absence proves nothing and is not treated as consent. The tag sets `data-cwax-gpc="honor"`,
  so `lm.js` refuses under GPC too.
- **Magento Cookie Restriction Mode.** Denies both signals only when restriction mode is enabled
  and the visitor has not accepted. It never affirmatively grants on its own; it is a veto, not a
  primary gate.
- **Consent mode.** Reads the store's `consentMode` (`capture_immediately` or `wait_for_consent`)
  from the ConversionWax collector (`GET /v1/integrations/config` on the selected environment's
  host, authenticated with the connection token as `Authorization: Bearer`), cached locally for 5
  minutes on success and 30 seconds when unresolved. Under `capture_immediately` it grants both
  signals, matching `lm.js`. Under `wait_for_consent` it abstains and lets the resolver below
  decide. If the config cannot be resolved at all (network failure, unknown or inactive token,
  website switched off), it denies both signals: there is no fallback policy.
- **Browser snippet identity.** Under a confirmed `wait_for_consent` mode only, this resolver reads
  `lm.js`'s session cookie (`_cws`, not `_cwid`/`_cwvs`, which persist 400 days and only prove
  consent was granted at some point, not that it applies now). An `lm.js` session (a JSON object
  with a `sid` and no `mg` key) means `cw.consent(true)` ran this browser session; anything else is
  treated as an explicit denial. A session Magento minted is never evidence of consent.

**Under `wait_for_consent` a visitor without `lm.js` consent sends no server events.** No cookie is
minted and no event is queued until `lm.js` has written `_cws` after `cw.consent(true)`. This
mirrors `lm.js`'s own behavior, and nothing in this module buffers events across requests to work
around it.

A third party (or a future ConversionWax module) adds its own resolver purely by declaring, in its
own `di.xml`, the same `ConversionWax\Connector\Model\Consent\CompositeConsentResolver` array-argument node with
one additional `<item>` - no edit to this module, no plugin, no preference override.

There is no setting to disable consent checking entirely.

## Run the consumer

For a direct test:

```bash
bin/magento queue:consumers:start conversionwax.lastmile.events --max-messages=100
bin/magento queue:consumers:start conversionwax.lastmile.failed --max-messages=100
```

In production, supervise both consumers or add them to Magento's cron consumers runner. For
example, the `cron_consumers_runner` section of `app/etc/env.php` can include:

```php
'cron_consumers_runner' => [
    'cron_run' => true,
    'max_messages' => 100,
    'consumers' => [
        'conversionwax.lastmile.events',
        'conversionwax.lastmile.failed',
    ],
],
```

This only takes effect while Magento's own cron scheduler is installed and running
(`bin/magento cron:install`) and the `consumers` cron group is not excluded from that run. If
neither an external process supervisor nor Magento cron is actually executing the `consumers`
group, messages accumulate in `queue_message` and nothing is ever delivered, even though the
storefront keeps enqueuing successfully.

Monitor the `conversionwax.lastmile.events` backlog for delivery health. The
`conversionwax.lastmile.failed` queue is drained automatically: its consumer logs failure metadata
for investigation and completes the message so Magento's queue cleanup cron can purge the row.
There is no replay from this queue; use the logged event ID, attempt count, and reason to diagnose
and correct the underlying configuration or collector problem, then let the storefront's normal
event flow produce a fresh event.

## Banner widget

The original widget remains available. It accepts a `banner_div` value and loads
`https://assets.conversionwax.com/dist/app.js` on storefront pages. The CSP whitelist permits
ConversionWax script, style, image, and connection hosts (`*.conversionwax.com`), which also covers
`lm.js` and the collector it reports to.

## Cart for the banner embed

Banner content can show the live cart: the tokens `{{cart_remaining N}}`, `{{cart_total}}` and
`{{cart_items}}` and the audience keys `cart_total` and `cart_open` (free-shipping bar,
left-in-cart message). On every storefront page `cart.phtml` gives the embed the cart in the form
it expects on sites that are not Shopify: `window.cwaxCart = {total, currency, items}` and, on
each change, a `cwax:cart` window event with the same object as `detail`.

- `total` is the cart section's `subtotalAmount`: the quote subtotal in the store view's current
  currency, before discounts and shipping (tax as the store's subtotal setting). `items` is
  `summary_count` (rounded up to a whole number). `currency` is the store view's current currency.
- Luma reads the `cart` section through `Magento_Customer/js/customer-data` and follows each update
  (add, remove, quantity, mini cart reload, section reload on a cached page). Hyva reads
  `private-content-loaded`. No RequireJS config and no separate Hyva layout are needed.
- Full-page cache safe: the HTML holds only the currency code, which is part of the page cache key.
  Cart values exist only in the browser, from Magento's private content. Nothing is stored and
  nothing is sent to a server, so no consent gate applies (the embed gates claim-based keys itself).
- Until Magento has loaded the cart section (a new visitor who has not used the cart yet), nothing
  is set and the embed treats the cart as unknown: only the default variant shows.
