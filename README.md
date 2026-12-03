# Commerce Live Data

Live, per-customer prices and per-location stock from an ERP (or any other
system of record) for Drupal Commerce, without making product pages
uncacheable and without letting a slow ERP take the storefront down.

- Prices come from a provider for each customer, at the moment they matter.
- Carts and orders are always priced fresh from the provider, never from a
  cached display price.
- Every provider call has a hard, short timeout once the provider's address
  is known. A circuit breaker skips a failing provider, or one that has
  become slow. Customers then see their last known price, or the catalog
  price, with a notice. An answer without a usable price is a failure too,
  not a silent "no price".
- Every price a cart or order uses that is not the provider's current answer
  is logged, and orders placed with one are flagged on the order page. A
  provider can refuse checkout instead while a line is on the catalog price.
- Before the customer pays, and again at placement, live prices older than a
  few minutes are checked with the provider.
- A displayed price past its lifetime can be shown once more while it is
  refreshed after the response is sent (stale-while-revalidate), so no
  visitor waits for the ERP on a cache miss of that kind.
- Product pages contain only placeholders that are the same for every
  visitor, so the page cache and the dynamic page cache keep working. The
  customer's own values load in one batched request after the page (through
  core's HTMX), or in the page itself for signed-in visitors.
- Availability is shown per location (warehouse, branch), using Commerce
  Stock locations when installed.
- A status page, status report entries and Drush commands show provider
  health, circuit state, hit rates and latency.
- The resilience layer (cache with stale windows, background refresh,
  breaker, health, statistics, hardened HTTP client) is a submodule, Remote
  Data Cache, with no Commerce dependency, so it can become its own project
  later without changing anything on sites.


## Contents

- Requirements
- Installation
- Configuration
- Usage
- How it works (architecture)
- HTTP JSON contract
- API
- Remote data component
- Troubleshooting
- FAQ
- Maintainers


## Requirements

- Drupal 11.3 or later (11.4 tested), or Drupal 12.
- PHP 8.3 or later with the curl extension.
- [Commerce](https://www.drupal.org/project/commerce) 3.3 or later, or
  Commerce 4 (which needs Drupal 11.5 or 12): Order, Price, Product and
  Store.
- [Key](https://www.drupal.org/project/key), which holds provider
  credentials.
- Optional: [Commerce Stock](https://www.drupal.org/project/commerce_stock)
  Local Storage, whose stock locations are reused.


## Installation

Install as you would normally install a contributed Drupal module. For
further information, see
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).

```
composer require drupal/commerce_live_data
drush en commerce_live_data
```


## Configuration

All configuration is under **Commerce > Configuration > Live prices and
availability** (`/admin/commerce/config/live-data`).

1. Store the provider's credentials in a key (**Configuration > System >
   Keys**). Secrets never enter this module's configuration.
2. Add a **price provider**. Choose "HTTP JSON endpoint" for an ERP that
   speaks the contract below, or "Fake" to build and test displays before
   the ERP is connected. Set:
   - the variation types it covers (none checked means all);
   - whether prices differ between customers (normally yes);
   - display cache lifetimes for "a price was found" and "no price exists";
   - the stale windows for display: how long past its lifetime a price may
     be shown while it is refreshed (60 seconds by default) and while the
     provider fails (600 seconds), with a notice in the second case;
   - the circuit breaker: failures in a row, cooldown, an optional "slow
     call" threshold (a successful call slower than it counts as a failure)
     and a time budget for one lookup's batches (5 seconds by default);
   - what happens when the provider fails while pricing a cart or order:
     the catalog price, or the item's last live price if recent enough;
   - "Refuse checkout while a line is on the catalog price", to stop a sale
     at a catalog price during an outage instead of flagging it afterwards (a
     line kept at its recent live price does not stop checkout). Turn
     it on when the catalog prices are placeholders (a common setup when
     the ERP holds every price); leave it off when they are real list
     prices, so checkout keeps working while the ERP is down;
   - how old a live price may be at checkout and placement before it is
     checked with the provider again (300 seconds by default);
   - whether a zero price is a real price (off by default: zero is read as
     "no price"), and whether prices are rounded to the currency (on).
3. Add an **availability provider** the same way. Availability is shared
   between customers by default. Keep the "in stock" lifetime short: it is
   what stops a cached "in stock" from outliving a real drop to zero. Its
   stale windows are off by default for the same reason. Tick "Refuse
   quantities above what is available" to enforce stock when an item is
   added and whenever the cart is recalculated. Enforcement asks the
   provider fresh each time, and only a definite "not enough" blocks: a
   failure, a stale answer or an answer that does not cover the item never
   does. If Commerce Stock is installed, set the variation types covered here
   to "always in stock" in Commerce Stock, or its own checker judges
   Drupal's local stock and can refuse items the ERP has.
4. Define **locations**, with the code the provider uses for each (see
   Locations below), unless Commerce Stock Local Storage is installed, in
   which case its stock locations are used. Then choose the field on them
   that holds the provider's code: their Drupal IDs mean nothing to an ERP.
5. Review the **settings**: where the customer key comes from (the user ID,
   or a field such as an account number; keep that field off the account
   form, or customers can type in another account's number), what anonymous
   visitors see, and the limits, including how many fragment requests one
   visitor may make per minute.
6. In the product variation display (**Commerce > Configuration > Products >
   Product variation types > Manage display**):
   - set the **Price** field to the "Live price (loaded per customer)"
     formatter;
   - place the **Live availability** field with the "Live availability by
     location" formatter.

Grant "View live data status" to whoever monitors the store. Grant "View
live stock quantities" to the roles that may see exact quantities per
location; everyone else sees availability in words, whatever the display
asks for. "Administer live prices and availability" is a restricted
permission: it controls endpoints and credentials.


## Usage

Customers see "Loading your price…" for a moment, then their own price (and,
if configured, the catalog price struck through). Availability lists each
location in words ("12 available", "Low stock", "Out of stock"). Both
regions are `aria-live="polite"` and `aria-busy` while loading; turn the
announcement off for listings in the formatter settings.

When a provider is down, customers see their last known price (within the
provider's stale-if-error window) or the catalog price, with a short notice.
Carts keep working on catalog prices (or each line's recent live price, if
the provider is set to keep it), each cart line records why, and orders
placed that way are flagged for review: the order page shows how many lines
came from each source, and a warning naming their SKUs is logged. With
"Refuse checkout while a line is on the catalog price", checkout stops with a
message instead.

Operators watch the status page, or use Drush:

```
drush commerce-live-data:status --format=json
drush commerce-live-data:check          # exit 1 on problems, for monitoring
drush commerce-live-data:lookup price erp ACME-100 --customer=C-1001
drush commerce-live-data:reset-circuit price erp
drush commerce-live-data:invalidate --sku=ACME-100
```


## How it works (architecture)

### The pricing rule

**The price used for a cart or an order is the one the provider returned
when the item was added or the order was recalculated, never a cached
display price.**

Commerce asks the price resolver chain both to show prices and to price cart
lines. This module's resolver (priority 500, ahead of Commerce's default)
treats a call as a display only when the caller says so: the context data
`commerce_live_data_purpose => 'display'`, or Commerce's own
`field_name => 'price'` from the calculated formatter. Everything else,
including the add to cart form and the order refresh, is a transaction:

- Transactions never read the display cache, and are never served a stale
  answer. They call the provider (the component's network-only mode).
- An order refresh fetches every line in one batched call (an order
  preprocessor), pins those answers for the duration of the refresh, and
  then records on each order item where its price came from and what was
  charged (an order processor): `live`, `overridden` (another resolver or a
  manual override set the price), `kept` (the last live price, by policy),
  `held` (the line's earlier price, kept so the order stays in one
  currency), `fallback` (the catalog price, because the provider failed) or
  `not_found` (the catalog price, because the provider has no price), with
  the provider and the time.
- Within one PHP process, a fresh answer is reused for a few seconds (10 by
  default, at most 60). Commerce prices one add to cart several times; the
  window stops those becoming several ERP calls. It is per process, so it
  never spans requests.
- Fresh answers are written to the display cache for their quantity, so
  displays catch up with what was charged.

A cart keeps the prices of its last refresh: Commerce refreshes it when it
changes and when it is loaded after the order type's refresh frequency (300
seconds by default). It does not refresh an order while it is locked for
payment, nor once it is placed, so a cart that sat on the payment step would
be charged old prices. Two checks close that gap:

- **Before payment.** Every checkout step's submission re-prices an order
  whose live prices are older than the provider's placement window (300
  seconds by default). If that changed a price, checkout stops with "Prices
  in your cart were updated", so the customer sees the new price before
  paying.
- **At placement.** Any live price still older than the window is asked of
  the provider again (a unit price staff set by hand is not). The order
  keeps the price the customer saw (they may already have paid it); a price
  that moved, or could not be checked, is recorded on the order item and
  logged for staff.

Every placed order with live-priced lines gets order data
`commerce_live_data`: how many lines came from each source, and the
placement check's counts. The order page shows a "Live prices" line, and a
warning with how many lines were not priced live; the log names their SKUs. A
`FALLBACK` subscriber can act on
it (a custom workflow state, a notification).

A cart never mixes currencies. If one line falls back while the others are
priced live in another currency, the fallback line keeps its earlier price
(`held`) when it has one in the order's currency, or is refused with a
message.

### Resilience

Every provider call goes through the remote data component (below): the
fetcher reads the cache, serves stale answers within their windows and
queues background refreshes, and every actual call passes through one
invoker:

1. If the provider already failed in this process (within its cooldown), the
   call is skipped, so a page never waits for the same dead ERP twice.
2. If its circuit is open, the call is skipped. After a configured number of
   consecutive failures the circuit opens for the cooldown. When the
   cooldown ends, exactly one worker (holding a lock) sends a probe; success
   closes the circuit, failure re-opens it. State is in the key-value store,
   shared by all workers and kept across cache clears.
3. The call is timed. Anything it throws, a plugin bug included, becomes a
   provider failure rather than an error page.
4. The outcome feeds the breaker, a health record (last success, last
   failure, the last 20 failures) and hourly statistics. A success slower
   than the provider's "slow call" threshold counts as a failure, so an ERP
   that slows to just under the timeout still opens the circuit.
5. A lookup too large for one call (a 200-line cart at 50 items a batch)
   calls its batches one after another, within a time budget (5 seconds by
   default). Once the budget is spent, the remaining batches are skipped and
   fall back, so the customer never waits 4 × the timeout.

The reference HTTP providers add their own limits: a connect timeout and a
total timeout (both capped at 10 seconds), no redirects, a response size cap
enforced while reading (curl aborts the transfer), https only unless http is
allowed, and an SSRF guard (below).

### Caching

| What | Where | Lifetime |
|---|---|---|
| Provider answers | `cache.remote_data_cache` bin | positive / negative TTL per provider, plus the stale windows |
| Fragments for signed-in visitors | dynamic page cache, per customer key | remaining lifetime of the data; 0 when stale |
| Product pages with this module's formatters | page cache and dynamic page cache | unchanged by this module |
| Pages rendering a live value inline (Calculated formatter) | dynamic page cache only | the data's lifetime; kept out of the page cache |

- An availability answer with anything in stock uses the short positive TTL;
  "none left" and "unknown item" use the negative TTL.
- Stale windows (display only): within "while revalidating", a stale answer
  is shown and refreshed after the response is sent, by one worker per item
  (a lock); within "if error", it is shown when the provider fails or its
  circuit is open, with a notice. A fragment built from a stale answer is
  never cached. Invalidating a tag removes stale copies too.
- Each cache entry carries its own expiry, checked against the current time,
  so a long-running process (queue worker, Drush) cannot keep using an entry
  past its TTL. Cache backends judge expiry by the request start time. The
  per-process memos (displays, availability, customer keys, currencies)
  expire too, after 10 to 60 seconds.
- Fallbacks are never cached (max-age 0), so recovery shows at once.
- Cache IDs and cache context values hold a keyed hash of the customer key,
  never the key itself.
- The `commerce_live_data_customer` cache context varies by that hash, so
  users who share an ERP account share cached fragments.
- Tags: the provider config entity, the provider list, the variation, a tag
  per SKU (`LiveDataCache::skuTag()`) and a tag per kind. Invalidate a SKU's
  tag (from an ERP webhook, say) to refresh its data and every fragment.

### Deferred rendering

The formatters render a placeholder with a fragment token: the variation ID
plus the display settings in a compact, strictly validated form. Tokens carry
the settings so fields rendered by Views or code with ad hoc settings work
too. Only canonical tokens are accepted; the browser sends them sorted, and a
request whose list is not sorted and unique is answered uncached, so a
client cannot multiply cache entries. Each visitor (the user account when
signed in, the IP address otherwise) may make 600 fragment or JSON requests a
minute by
default; more get a 429. A token cannot widen what is shown: exact
quantities need the "View live stock quantities" permission.

- **HTMX** (default): a behavior collects every placeholder on the page and
  requests them from `/commerce-live-data/fragments?items=…` in batches
  (50 by default) through `htmx.ajax()`. The route uses core's
  `_htmx_route` option, and each fragment comes back as an out-of-band swap
  into every placeholder with the same token. Requests time out in the
  browser after 10 seconds; a placeholder that got no answer shows a short
  message.
- **Placeholder**: for signed-in visitors, a lazy builder renders the
  fragment in the same response (streamed by BigPipe when installed).
  Anonymous visitors always get HTMX, because the internal page cache would
  otherwise keep the rendered page for everyone, regardless of max-age.

- **JSON**, for headless and decoupled front ends:
  `/commerce-live-data/data?items=12,13` (variation IDs) returns each
  variation's price (status, amount, currency, catalog price, formatted
  text, notice) and availability (status, per-location quantities, total,
  backorderable, messages) for the request's user, under the same access,
  isolation and caching rules as the fragments. Quantities are included
  only for users with "View live stock quantities". Strings are plain text;
  amounts and quantities are decimal strings without trailing zeros.

BigPipe is optional. Without it, the placeholder strategy renders the
fragment into the page through core's regular placeholder handling; with it,
the fragment streams after the page. HTMX needs neither.

Anonymous visitors who cannot be priced live (no anonymous customer key) are
answered in the page itself, the same for all of them: the catalog price or
a login link. No request is made for them.

The fragment endpoint never takes a customer from the request: the customer
is the session's user. It checks view access per variation, switches off the
internal page cache, and varies by customer, store, language, permissions
and the requested items.

Commerce's own "Calculated" price formatter renders the resolved price into
the page. With a live provider the module adds the customer cache context to
it, so it cannot serve one customer's price to another, and the lookup's own
lifetime (0 for a fallback). When another resolver runs before this one (a
price list module, say), fragments vary per user, because Commerce 3
resolvers cannot say what they depend on. On Commerce 4 the resolver adds
its cacheability to the price context as that version requires. When the
visitor is priced live it also adds this module's kind tag, and a page cache
response policy keeps such anonymous pages out of the internal page cache,
which would otherwise serve that price long after it changed (it ignores
max-age).
The status report recommends the Live price formatter instead.

Every call made while rendering a page, including an anonymous page on the
internal page cache's miss path, has a hard connect timeout and a hard total
timeout (the reference HTTP client always sets both, capped at 10 seconds).
Tests render an anonymous page through the Calculated formatter and assert
both reach the request. Resolving the provider's host name happens before
that and cannot be bounded from PHP: it is cached for 60 seconds, and a
failure for 30, so a DNS outage costs one stall per interval rather than
one per call.

### Locations

Locations come from Commerce Stock Local Storage when installed, otherwise
from this module's location entities. Each location has a **code**, and the
code must be exactly what the provider sends in `locations[].code`:

| Source | Code |
|---|---|
| This module's locations | the Code field |
| Commerce Stock locations | the field chosen in the settings ("Stock location field holding the provider code"), or the location's Drupal ID when none is chosen |

The list is an allowlist: quantities for codes not on it are neither shown
nor counted. If an answer reports codes and none of them is a known
location, the item's availability is **unknown**, never zero: nothing is
refused, nothing is removed from a cart, the mismatch is logged once an
hour per provider, and the status page and status report list the codes
that matched nothing. Using Commerce Stock's Drupal IDs as codes also shows
a warning. With no locations at all, every code the provider reports is
shown under its code. A `LOCATIONS` event filters and orders the list per
customer (for example the home branch first). A filtered list is still an
allowlist: an answer that lists other branches but not the customer's own
means none for that customer, and a customer left with no location sees
nothing in stock. Only codes that match none of the site's locations make
an item unknown.

### SSRF guard

The endpoint is checked before any connection: https only (http when
allowed), no credentials in the URL, the host resolved, and every resolved
address must be public unless "Allow private network addresses" is on. The
checked addresses (all of them, so curl can still fail over between them)
are then pinned for the connection (`CURLOPT_RESOLVE`), so a DNS answer that
changed in between cannot reach an internal address. A proxy configured in
`$settings['http_client_config']['proxy']` resolves the host itself, so the
pinning does not apply through it: the proxy must refuse internal addresses.
Loopback, RFC 1918, carrier-grade NAT, link-local (cloud metadata),
documentation, multicast and IPv4-mapped IPv6 ranges are refused.

### Data kept

| Data | Storage | Removed |
|---|---|---|
| Providers, locations, settings | config | with the module |
| Breaker state, health | key-value `remote_data_cache.circuit`, `remote_data_cache.health` | this module's keys on its uninstall and on provider delete; the rest with Remote Data Cache |
| Hourly counters | table `remote_data_cache_stats` | cron after retention; this module's rows on its uninstall |
| Provider answers | cache bin `remote_data_cache` | expiry; uninstall |
| Location codes that matched nothing | key-value `commerce_live_data.location_mismatch` | on uninstall |
| Where each line's price came from | order item data `commerce_live_data_price` | kept: it belongs to the order |
| How a placed order was priced | order data `commerce_live_data` | kept: it belongs to the order |

No customer data is logged or stored outside the cache and the orders: logs
and health records name providers, SKUs and reasons only.

Database cost: each request that calls a provider writes one statistics row
(a MERGE on the provider's current hour), a health key-value entry at most
once a minute while calls succeed, and reads the breaker state; a background
refresh takes a lock per item. That is fine for most stores. Under heavy load
the statistics row is a hot row: switch off "Collect statistics" on this
module's Settings tab, or route the `remote_data_cache` cache bin and
key-value to a faster backend.


## HTTP JSON contract

The reference "HTTP JSON endpoint" providers send one POST per batch.

Price request:

```json
{
  "type": "price",
  "customer": "C-1001",
  "store": "6f1c0a2e-0000-4000-8000-000000000000",
  "currency": "USD",
  "items": [
    {"id": "1", "sku": "ACME-100", "quantity": "3"},
    {"id": "2", "sku": "ACME-200", "quantity": "1"}
  ]
}
```

`customer` is `null` when the provider does not vary by customer. Headers:
`Content-Type: application/json`, an `X-Request-Id`, and the authentication
from the key (Bearer, a custom header, HTTP Basic, or a query parameter
added at request time). An endpoint URL whose query string holds something
that looks like a credential is refused: the URL is exported with the
configuration, so the key belongs in a key.

Price response (`Content-Type` must be JSON):

```json
{
  "items": [
    {"id": "1", "found": true, "amount": "84.10", "currency": "USD"},
    {"id": "2", "found": false}
  ]
}
```

Availability request and response:

```json
{"type": "availability", "customer": null, "store": "…",
 "items": [{"id": "1", "sku": "ACME-100"}]}
```

```json
{"items": [{"id": "1", "found": true, "backorderable": false,
  "locations": [{"code": "N1", "available": "12"},
                {"code": "S1", "available": 0}]}]}
```

Rules:

- Every requested item must be answered. "No price for this item" is said
  explicitly, with `"found": false`. An answer that leaves an item out, or a
  found item without an `amount` (missing, renamed or `null`), fails the
  whole call: it counts against the breaker, is logged, and the provider's
  failure policy applies. A contract change on the ERP side is noticed,
  never read as "no price".
- `amount` is a non-negative decimal string or number, in the currency
  asked for; a negative amount fails the call like any other malformed one.
  A price in any other currency, or with more than 13 digits before the
  decimal point (more than an order item can store), is refused and logged.
  A zero price is read as "no price" and logged, unless the provider allows
  zero prices (for genuinely free items). Prices are rounded to the
  currency's precision unless the provider turns that off, so the line total
  is the unit price the customer read times the quantity; a price that
  rounds to zero (0.004 in USD) counts as a zero price.
- A found availability item must have a `locations` list; without one the
  call fails. Negative quantities are treated as zero. Codes must match
  your locations (see Locations); unknown codes make the item "unknown",
  never "out of stock".
- Unknown and repeated IDs are ignored. Any other shape fails the whole call.

Nothing in the module is specific to one ERP. To connect an ERP whose API
has its own shape (SAP, NetSuite, Business Central, Odoo, a custom REST
service) without writing a plugin, subscribe to
`LiveDataEvents::HTTP_REQUEST` and `LiveDataEvents::HTTP_RESPONSE` and map
between its shape and the contract. The mapped answer is still validated.
For example, for an API that answers
`{"data": [{"itemNo": "ACME-100", "unitPrice": 9.5, "currencyCode": "EUR"}]}`:

```php
public function onResponse(HttpResponseEvent $event): void {
  if ($event->kind !== ProviderKind::Price) {
    return;
  }
  // The request event kept the IDs by SKU, for example in a property.
  $items = [];
  foreach ($event->getData()['data'] ?? [] as $row) {
    $items[] = [
      'id' => $this->idsBySku[$row['itemNo']] ?? '',
      'found' => TRUE,
      'amount' => (string) $row['unitPrice'],
      'currency' => $row['currencyCode'],
    ];
  }
  $event->setData(['items' => $items]);
}
```

For anything the HTTP contract cannot express (SOAP, a vendor SDK, a
message queue), write a provider plugin; see API below.


## API

### Plugins

- `#[LivePriceProvider]` plugins in `Plugin/Commerce/LivePriceProvider`
  implement `LivePriceProviderInterface::fetchPrices()`.
- `#[LiveAvailabilityProvider]` plugins in
  `Plugin/Commerce/LiveAvailabilityProvider` implement
  `LiveAvailabilityProviderInterface::fetchAvailability()`.

Both receive a batch of requests for one customer and store (and, for
prices, one currency), and return
answers keyed by request key. A plugin must not cache, retry or swallow
failures: it throws `RemoteCallException`, and the module applies the
breaker, caching, stale serving and fallbacks around it. A plugin that makes
HTTP calls should use `remote_data_cache.http_client`, which enforces the
timeouts, size cap and SSRF guard. Extend
`LiveProviderPluginBase`; provide config schema at
`commerce_live_data.price_provider_plugin.PLUGIN_ID` or
`commerce_live_data.availability_provider_plugin.PLUGIN_ID`.

### Events

See `commerce_live_data.api.php`. Constants on `LiveDataEvents`:

- `PRICE_CURRENCY`: for multi-currency stores, choose the currency prices
  are requested in and name the cache contexts it depends on.
- `CUSTOMER_KEY`: choose the key an account is priced under (an
  organization's account number, a price group). On Commerce 4 the event
  carries the organization being priced for.
- `PRICE_RESPONSE`, `AVAILABILITY_RESPONSE`: adjust fresh answers before
  they are cached and used.
- `LOCATIONS`: filter and order locations per customer.
- `FALLBACK`: live data was unavailable; transaction fallbacks carry the
  order.
- `HTTP_REQUEST`, `HTTP_RESPONSE`: adapt the reference HTTP providers.

Response subscribers run inside the guarded call: one that throws counts as
a failed provider call. Circuit changes are the component's
`RemoteDataEvents::CIRCUIT_STATE`.

### Services

- `commerce_live_data.price_manager` (`LivePriceManager`): `lookup()`,
  `prefetch()` for display or transaction lookups.
- `commerce_live_data.availability_manager` (`LiveAvailabilityManager`).
- `commerce_live_data.customer_key_resolver`.
- `commerce_live_data.currency_resolver`: the currency an account is priced
  in, and the cache contexts it depends on.
- `commerce_live_data.fragment_builder`: renders a fragment for code of your
  own; `data()` returns the same as plain data.
- The component's `remote_data_cache.*` services, below.

To display a live price from your own code, call the resolver chain with
`new Context($account, $store, NULL, [LivePriceResolver::CONTEXT_PURPOSE =>
'display'])`; anything without that flag is priced as a transaction.

## Remote data component

The submodule `modules/remote_data_cache` (Remote Data Cache, namespace
`Drupal\remote_data_cache`) knows nothing about Commerce, and a test keeps
it that way. It is the layer several unrelated teams keep rebuilding by
hand: serve stale while revalidating, refresh in the background, fall back
on failure, bound every call, and stop calling a system that is down. It
owns its storage (cache bin, statistics table, key-value collections, its
own settings), and this module only removes its own records from them on
uninstall.

The price and availability managers are its only consumers for now. It is
documented here so it can become its own project later under the same
machine name, with nothing changing on sites; until then, treat it as part
of this module rather than a general-purpose dependency.

### A source

Implement `RemoteSourceInterface`: a stable key (it names the breaker,
health record, statistics and refresh locks), a label, and the breaker
policy (failures in a row that open the circuit, the cooldown, the slow-call
threshold and the time budget for one fetch's batches).

### Fetching

`remote_data_cache.fetcher` (`RemoteDataFetcher`):

```php
$results = $fetcher->fetch(
  $source,
  // Items keyed by cache ID; prefix the IDs with your module name.
  ['example_rates:rate:ACME-1' => 'ACME-1'],
  // Asks the source for one batch, keyed by the same IDs. Throws
  // RemoteCallException on failure; an item missing from the answer
  // fails alone.
  fn (array $batch): array => $client->rates($batch),
  // Says how long one answer is kept: fresh for 300 s, then shown while
  // revalidating for 60 s, or when the source fails for 600 s.
  fn (mixed $answer, string $cid): CachePolicy =>
    new CachePolicy(300, 60, 600, ['example_rates']),
  FetchMode::CacheFirst,
  50,
);
```

Each `FetchResult` has a `status` (`FetchStatus`): `Fetched`, `Cached`,
`Stale` (served while a refresh is queued), `StaleOnError` (served because
the call failed or was skipped; `reason` says why), `Failed` or `Skipped`;
plus `value`, `reason`, `storedAt` and `freshUntil`.

- `FetchMode::CacheFirst` for anything shown; `FetchMode::NetworkOnly` for
  anything charged or committed: it always calls the source, never serves
  stale, and writes the answer through so cache-first readers catch up.
- `CachePolicy(ttl, staleWhileRevalidate, staleIfError, tags)`, per answer,
  so a risky answer can stay strictly fresh while harmless ones are served
  stale. A TTL of 0 with an error window means "always ask, show the last
  answer if the source is down". `CachePolicy::noStore()` keeps nothing.
- Expiry is checked against the current time, not the request start, so
  long-running processes cannot outlive a TTL.
- Background refreshes run in `destruct()`, at kernel termination, after
  the response has been sent: PHP-FPM and LiteSpeed finish the response
  first (`fastcgi_finish_request()`, `litespeed_finish_request()`). Other
  servers (Apache mod_php, plain CGI) cannot, and a refresh there would hold
  the visitor's request open, so stale-while-revalidate is off on them: an
  expired answer is fetched during the request, and a stale one is served
  only if the source fails. The status report says when that applies, and
  `$settings['remote_data_cache_refresh_after_response'] = FALSE;` (or
  `TRUE`) overrides the detection, for example behind a proxy that buffers
  whole responses. One worker refreshes an item, holding
  `RemoteDataFetcher::refreshLockName()`; a refresh that fails is logged and
  never surfaces.
- The fetcher keeps no memory between calls; keep a per-request memo if you
  ask for the same item twice in one request.

### Calls, breaker, health, statistics

- `remote_data_cache.invoker` (`RemoteCallInvoker::invoke($source,
  $callable)`) runs any callable under the rules: skip a source that failed
  earlier in this process (for its cooldown), skip an open circuit, time
  the call, turn anything thrown (bugs included) into `RemoteCallException`,
  and feed the breaker, health and statistics. `RemoteCallSkippedException`
  means the source was not called.
- `remote_data_cache.circuit_breaker` (`CircuitBreaker`): `getRecord()`,
  `allowsCall()`, `reset()`, `getRetryAfter()`. State in key-value
  `remote_data_cache.circuit`, shared by all workers; one probe per cooldown,
  under a lock. Changes dispatch `RemoteDataEvents::CIRCUIT_STATE`.
- `remote_data_cache.health` (`HealthStore`): last success, last failure,
  the last 20 failures with reasons and log-safe details.
- `remote_data_cache.statistics` (`Statistics`): hourly counters per source
  (lookups, cache hits, stale serves, not found, calls, failures, timeouts,
  skips, fallbacks, a latency histogram) written once per request;
  `getSummary()`, `purge()`, `deleteSource()`.
- `FailureReason`: why a call produced nothing usable.

### HTTP

`remote_data_cache.http_client` (`JsonHttpClient::postJson($url, $body,
$headers, $limits)`) always sets a connect timeout and a total timeout (1
and 2.5 seconds by default, capped at 10), refuses redirects, caps the
response size while reading, decodes JSON strictly and turns every failure
into a `RemoteCallException` whose message never holds the URL query, the
body or the response. Before connecting, `remote_data_cache.url_guard`
(`OutboundUrlGuard`) applies the SSRF rules above and pins the connection to
the checked address. These limits are per source: each provider sets its
own endpoint and timeouts.

### Stability

The service IDs, `RemoteSourceInterface`, `RemoteDataFetcher::fetch()`,
`CachePolicy`, `FetchMode`, `FetchResult`, `FetchStatus`, `FailureReason`,
the two exceptions and `RemoteDataEvents` are the public API and follow
semantic versioning. Everything else in the namespace is internal.


## Troubleshooting

- **Everyone sees catalog prices.** Check the status page: is the provider
  enabled, does it cover the variation type, is its circuit open? Run
  `drush commerce-live-data:lookup` to see the provider's answer and timing.
  Anonymous visitors see catalog prices unless an anonymous customer key is
  set.
- **"Resolves to a private … address".** The endpoint is on a private
  network. Tick "Allow private network addresses" for that provider if that
  is intended.
- **Prices load but never change.** Lower the positive TTL, or invalidate the
  SKU's cache tag when the ERP changes a price.
- **A price changed in the ERP shows one view late.** That is the
  stale-while-revalidate window at work: the first view after the lifetime
  shows the old price and refreshes it. Set "While it is refreshed" to 0 for
  strict freshness. Carts are never affected.
- **A cached "in stock" lingered.** The in-stock lifetime is the positive TTL
  of the availability provider; keep it short.
- **Placeholders stay on "Loading".** JavaScript must be on. Check the
  browser console and the response of `/commerce-live-data/fragments`. A
  failed request shows "could not be loaded" after the browser timeout.
- **The status report warns about the Calculated formatter.** Switch the
  variation price field to the Live price formatter.
- **Items vanished from carts.** With availability enforcement on, Commerce
  removes unavailable items when it recalculates a cart. Only a definite
  "not enough" from the provider makes an item unavailable; an answer whose
  location codes match no location is "unknown" and never removes anything.
  If Commerce Stock is installed, check that its own checker is set to
  "always in stock" for these variation types.
- **Availability shows "unknown" everywhere.** The provider's location codes
  do not match yours. The status page lists the codes it sent; give each
  location that code, or choose the Commerce Stock field that holds it.
- **The log says a provider "failed (Invalid response)".** The answer had
  the wrong shape: an item left out, a found item without an amount or
  locations, or a renamed field. The health detail on the status page says
  which.
- **"Returned a zero price".** The provider sent 0. It is read as "no price"
  unless the provider allows zero prices.
- **"Prices in your cart were updated" at checkout.** A price was older than
  the placement window and the provider now says otherwise; the customer
  reviews the new total and continues.


## FAQ

**Does a slow ERP slow down product pages?**
No. Pages hold placeholders. A fragment request waits at most the provider
timeout once; after repeated failures the circuit breaker skips the provider
for its cooldown. Within the stale-while-revalidate window nobody waits at
all: the refresh runs after the response.

**Can a customer see another customer's price?**
No. The fragment endpoint takes the customer only from the session, and
cached fragments vary by a keyed hash of the customer key. Tests prove this
with two customers requesting the same URL with the dynamic page cache on.

**Why not render live prices straight into the page?**
The internal page cache ignores max-age and serves the same HTML to every
anonymous visitor, and per-customer data in a page makes the dynamic page
cache store one copy per customer. Placeholders avoid both.

**Does it work without Commerce Stock?**
Yes. Define locations in this module, or none at all. With Commerce Stock
Local Storage installed, its locations are used instead. Both are tested.

**Does it need BigPipe, Redis or a particular host?**
No. HTMX works with every page cache and host; BigPipe only streams the
in-page strategy; the remote data cache bin is an ordinary cache bin
(database by default, Redis or Memcache when the site routes it there).
Background refreshes run after the response under PHP-FPM and LiteSpeed;
on other servers expired answers are fetched during the request instead (the
status report says so).

**Which currencies?**
Any currency Commerce knows. Prices are requested in the store's currency
by default; a multi-currency store subscribes to `PRICE_CURRENCY` to ask in
the visitor's currency (and names the cache context that currency comes
from). A price in any other currency than the one asked for is never shown
or charged.

**Does it work for a headless front end?**
Yes: `/commerce-live-data/data` returns the same data as JSON. Routes take
the site's cookie authentication by default; add other authentication
providers to the route with a route subscriber if your front end needs
them.

**What about Commerce 4 organizations?**
The order's organization (or the current one, for displays) is passed to
`CUSTOMER_KEY`, and the customer key memo and cache context follow it.
Subscribe to the event and return the organization's account number: users
of the same organization then share cached prices.


## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)
