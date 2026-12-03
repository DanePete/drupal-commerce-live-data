<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

use Drupal\commerce_live_data\Entity\PriceProviderInterface;
use Drupal\commerce_live_data\Event\FallbackEvent;
use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\commerce_live_data\Event\PriceResponseEvent;
use Drupal\commerce_live_data\Lookup\PriceLookup;
use Drupal\commerce_live_data\Provider\PriceRequest;
use Drupal\commerce_live_data\Provider\PriceResponse;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_price\Price;
use Drupal\commerce_price\RounderInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\remote_data_cache\CachePolicy;
use Drupal\remote_data_cache\Exception\RemoteCallException;
use Drupal\remote_data_cache\FailureReason;
use Drupal\remote_data_cache\FetchMode;
use Drupal\remote_data_cache\FetchResult;
use Drupal\remote_data_cache\FetchStatus;
use Drupal\remote_data_cache\RemoteDataFetcher;
use Drupal\remote_data_cache\Statistics;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Looks up live prices for display and for transactions.
 *
 * The rule this class exists to keep: the price used for a cart or an order
 * is the one the provider returned when the item was added or the order was
 * recalculated. Display lookups are cache-first, and may be served stale
 * within the provider's stale windows. Transaction lookups never read the
 * cache (FetchMode::NetworkOnly); they call the provider and reuse its
 * answer only within the same PHP process, briefly (Commerce prices one add
 * to cart several times) or for the duration of one order refresh. Their
 * answers are written to the cache, so displays catch up with what was
 * charged.
 *
 * Caching, stale serving, the circuit breaker and statistics are the remote
 * data component's (RemoteDataFetcher); this class decides what to ask,
 * validates what comes back and applies the Commerce rules on top.
 */
final class LivePriceManager {

  /**
   * The order item data key holding the price source record.
   */
  public const string ORDER_ITEM_DATA_KEY = 'commerce_live_data_price';

  /**
   * The longest a pinned transaction answer is reused, in seconds.
   *
   * A refresh normally unpins within a second. The cap protects long-running
   * processes from an unpinned leftover after an exception.
   */
  protected const int PIN_MAX_AGE = 300;

  /**
   * How long a display lookup is reused in one process past its expiry.
   */
  protected const int MEMO_MAX_AGE = 10;

  /**
   * The most digits a price may have before the decimal point.
   *
   * Commerce stores prices as numeric(19, 6): 13 digits, then 6 decimals.
   */
  protected const int MAX_INTEGER_DIGITS = 13;

  /**
   * Display lookups made in this process, keyed by cache ID.
   *
   * @var array<string, array{lookup: \Drupal\commerce_live_data\Lookup\PriceLookup, at: int}>
   */
  protected array $displayMemo = [];

  /**
   * Transaction lookups made in this process, keyed by cache ID.
   *
   * @var array<string, array{lookup: \Drupal\commerce_live_data\Lookup\PriceLookup, at: int, pinned: bool}>
   */
  protected array $transactionMemo = [];

  /**
   * Last live prices of order items, for the "keep last" policy.
   *
   * @var array<string, array{price: \Drupal\commerce_price\Price, fetched: int}>
   */
  protected array $kept = [];

  /**
   * Current unit prices of order items, held to avoid mixing currencies.
   *
   * @var array<string, \Drupal\commerce_price\Price>
   */
  protected array $held = [];

  /**
   * Catalog price currencies of the items looked up, keyed by cache ID.
   *
   * @var array<string, string|null>
   */
  protected array $catalogCurrency = [];

  /**
   * Constructs a new LivePriceManager.
   */
  public function __construct(
    protected ProviderRepository $providers,
    protected CustomerKeyResolverInterface $customerKeys,
    protected PriceCurrencyResolver $currencies,
    protected RemoteDataFetcher $fetcher,
    protected Statistics $statistics,
    protected FallbackLogger $fallbackLogger,
    protected TimeInterface $time,
    protected EventDispatcherInterface $eventDispatcher,
    #[Autowire(service: 'logger.channel.commerce_live_data')]
    protected LoggerInterface $logger,
    #[Autowire(service: 'commerce_price.rounder')]
    protected RounderInterface $rounder,
  ) {}

  /**
   * Looks up the live price of a variation.
   *
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface $variation
   *   The variation.
   * @param string $quantity
   *   The quantity (prices may be tiered).
   * @param \Drupal\Core\Session\AccountInterface $customer
   *   The customer: the order's customer for transactions.
   * @param \Drupal\commerce_store\Entity\StoreInterface $store
   *   The store.
   * @param \Drupal\commerce_live_data\LookupPurpose $purpose
   *   Display (cache allowed) or transaction (fresh from the provider).
   * @param \Drupal\Core\Entity\EntityInterface|null $organization
   *   The organization the customer buys for (Commerce 4), if any.
   */
  public function lookup(ProductVariationInterface $variation, string $quantity, AccountInterface $customer, StoreInterface $store, LookupPurpose $purpose, ?EntityInterface $organization = NULL): PriceLookup {
    $provider = $this->providers->getPriceProvider($variation);
    if ($provider === NULL) {
      return PriceLookup::notApplicable(NULL, $this->providers->getListCacheTags(ProviderKind::Price));
    }
    $request = $this->buildRequest($provider, $variation, $quantity, $customer, $store, $organization);
    if ($request === NULL) {
      return PriceLookup::notApplicable($provider->id(), $this->baseTags($provider), $provider->variesByCustomer());
    }
    $cid = LiveDataCache::cid(ProviderKind::Price, (string) $provider->id(), $request->key());
    $this->catalogCurrency[$cid] = $variation->getPrice()?->getCurrencyCode();
    return $purpose === LookupPurpose::Display
      ? $this->lookupDisplay($provider, $cid, $request)
      : $this->lookupTransaction($provider, $cid, $request);
  }

  /**
   * Fetches several lookups at once, so each provider gets one batched call.
   *
   * Later lookup() calls for the same items are answered from memory.
   *
   * @param list<array{0: \Drupal\commerce_product\Entity\ProductVariationInterface, 1: string, 2: \Drupal\Core\Session\AccountInterface, 3: \Drupal\commerce_store\Entity\StoreInterface, 4?: \Drupal\Core\Entity\EntityInterface|null}> $items
   *   The items: variation, quantity, customer, store, and optionally the
   *   organization.
   * @param \Drupal\commerce_live_data\LookupPurpose $purpose
   *   Display or transaction.
   * @param bool $pin
   *   For transactions: keep these answers for reuse until release() is
   *   called (an order refresh pins its prices for its own duration).
   *
   * @return string[]
   *   The cache IDs of the items a live provider covers.
   */
  public function prefetch(array $items, LookupPurpose $purpose, bool $pin = FALSE): array {
    $groups = [];
    $cids = [];
    foreach ($items as $item) {
      [$variation, $quantity, $customer, $store] = $item;
      $provider = $this->providers->getPriceProvider($variation);
      if ($provider === NULL) {
        continue;
      }
      $request = $this->buildRequest($provider, $variation, $quantity, $customer, $store, $item[4] ?? NULL);
      if ($request === NULL) {
        continue;
      }
      $cid = LiveDataCache::cid(ProviderKind::Price, (string) $provider->id(), $request->key());
      $this->catalogCurrency[$cid] = $variation->getPrice()?->getCurrencyCode();
      $cids[] = $cid;
      $groups[(string) $provider->id()]['provider'] = $provider;
      $groups[(string) $provider->id()]['requests'][$cid] = $request;
    }

    foreach ($groups as $group) {
      $provider = $group['provider'];
      $requests = $group['requests'];
      if ($purpose === LookupPurpose::Display) {
        $requests = array_filter($requests, fn (string $cid): bool => $this->memoizedDisplay($cid) === NULL, ARRAY_FILTER_USE_KEY);
        if ($requests !== []) {
          foreach ($this->fetchLookups($provider, $requests, FetchMode::CacheFirst) as $cid => $lookup) {
            $this->memoizeDisplay($cid, $lookup);
          }
          $this->reportDisplayFailures($provider, $requests);
        }
        continue;
      }

      $now = $this->time->getCurrentTime();
      foreach ($requests as $cid => $request) {
        if ($this->freshTransaction($provider, $cid, $now) !== NULL) {
          if ($pin) {
            $this->transactionMemo[$cid]['pinned'] = TRUE;
          }
          unset($requests[$cid]);
        }
      }
      if ($requests === []) {
        continue;
      }
      $lookups = [];
      foreach ($this->fetchLookups($provider, $requests, FetchMode::NetworkOnly) as $cid => $lookup) {
        $lookups[$cid] = $this->applyTransactionPolicy($provider, $cid, $lookup);
        $this->rememberTransaction($provider, $cid, $lookups[$cid], $pin);
      }
      $this->logTransactionOutcomes($provider, $lookups);
    }
    return array_values(array_unique($cids));
  }

  /**
   * Returns the cache ID a lookup would use, or NULL when none applies.
   */
  public function getLookupId(ProductVariationInterface $variation, string $quantity, AccountInterface $customer, StoreInterface $store, ?EntityInterface $organization = NULL): ?string {
    $provider = $this->providers->getPriceProvider($variation);
    $request = $provider ? $this->buildRequest($provider, $variation, $quantity, $customer, $store, $organization) : NULL;
    return $provider && $request ? LiveDataCache::cid(ProviderKind::Price, (string) $provider->id(), $request->key()) : NULL;
  }

  /**
   * Returns a transaction lookup made earlier in this process.
   */
  public function getTransactionLookup(string $cid): ?PriceLookup {
    return isset($this->transactionMemo[$cid]) ? $this->transactionMemo[$cid]['lookup'] : NULL;
  }

  /**
   * Stops reusing pinned transaction answers.
   *
   * @param string[] $cids
   *   The cache IDs returned by prefetch().
   */
  public function release(array $cids): void {
    foreach ($cids as $cid) {
      if (isset($this->transactionMemo[$cid])) {
        $this->transactionMemo[$cid]['pinned'] = FALSE;
      }
    }
  }

  /**
   * Registers an order item's last live price for the "keep last" policy.
   */
  public function registerKeptPrice(string $cid, Price $price, int $fetched): void {
    $this->kept[$cid] = ['price' => $price, 'fetched' => $fetched];
  }

  /**
   * Registers an order item's current unit price, to hold if need be.
   *
   * When an item cannot be priced live and the catalog price is in another
   * currency than the cart, falling back would mix currencies in one order
   * (which Commerce refuses with an exception). The item keeps this price
   * instead, and is recorded as "held".
   */
  public function registerHeldPrice(string $cid, Price $price): void {
    $this->held[$cid] = $price;
  }

  /**
   * Builds the provider request for a variation, or NULL if none can be made.
   *
   * NULL means the customer cannot be priced live: the provider varies by
   * customer and the account has no customer key (an anonymous visitor
   * without an anonymous key, a user without an account number), or the
   * variation has no SKU.
   */
  public function buildRequest(PriceProviderInterface $provider, ProductVariationInterface $variation, string $quantity, AccountInterface $customer, StoreInterface $store, ?EntityInterface $organization = NULL): ?PriceRequest {
    $sku = trim((string) $variation->getSku());
    if ($sku === '' || $variation->id() === NULL) {
      return NULL;
    }
    $quantity = trim($quantity);
    if (!is_numeric($quantity) || Calculator::compare($quantity, '0') <= 0) {
      $quantity = '1';
    }
    $customer_key = NULL;
    $customer_hash = '*';
    if ($provider->variesByCustomer()) {
      $customer_key = $this->customerKeys->getCustomerKey($customer, $store, $organization);
      if ($customer_key === NULL) {
        return NULL;
      }
      $customer_hash = $this->customerKeys->hashCustomerKey($customer_key);
    }
    return new PriceRequest(
      (int) $variation->id(),
      $sku,
      Calculator::trim($quantity),
      $customer_key,
      $customer_hash,
      (string) $store->id(),
      (string) $store->uuid(),
      $this->currencies->getCurrencyCode($customer, $store),
    );
  }

  /**
   * Forgets everything looked up in this process.
   */
  public function reset(): void {
    $this->displayMemo = [];
    $this->transactionMemo = [];
    $this->kept = [];
    $this->held = [];
    $this->catalogCurrency = [];
  }

  /**
   * Returns a display lookup made earlier in this process, if still usable.
   *
   * Within a request the memo always answers. In a long-running process (a
   * queue worker, a Drush import) an entry is dropped once its data has
   * expired and the memo is older than MEMO_MAX_AGE, so the process sees
   * what the cache would.
   */
  protected function memoizedDisplay(string $cid): ?PriceLookup {
    $entry = $this->displayMemo[$cid] ?? NULL;
    if ($entry === NULL) {
      return NULL;
    }
    $now = $this->time->getCurrentTime();
    $lookup = $entry['lookup'];
    if ($now - $entry['at'] <= self::MEMO_MAX_AGE || ($lookup->expiresAt !== NULL && $now < $lookup->expiresAt && !$lookup->source->isStale() && !$lookup->status->isFailure())) {
      return $lookup;
    }
    unset($this->displayMemo[$cid]);
    return NULL;
  }

  /**
   * Remembers a display lookup for this process.
   */
  protected function memoizeDisplay(string $cid, PriceLookup $lookup): void {
    $this->displayMemo[$cid] = ['lookup' => $lookup, 'at' => $this->time->getCurrentTime()];
  }

  /**
   * Answers a display lookup from memory, the cache, or the provider.
   */
  protected function lookupDisplay(PriceProviderInterface $provider, string $cid, PriceRequest $request): PriceLookup {
    $memoized = $this->memoizedDisplay($cid);
    if ($memoized !== NULL) {
      return $memoized;
    }
    $lookup = $this->fetchLookups($provider, [$cid => $request], FetchMode::CacheFirst)[$cid];
    $this->memoizeDisplay($cid, $lookup);
    $this->reportDisplayFailures($provider, [$cid => $request]);
    return $lookup;
  }

  /**
   * Answers a transaction lookup; never from the cache.
   *
   * The answer comes from this process's fresh answers or the provider.
   */
  protected function lookupTransaction(PriceProviderInterface $provider, string $cid, PriceRequest $request): PriceLookup {
    $fresh = $this->freshTransaction($provider, $cid, $this->time->getCurrentTime());
    if ($fresh !== NULL) {
      return $fresh->withSource(LookupSource::Memo);
    }
    $lookup = $this->applyTransactionPolicy($provider, $cid, $this->fetchLookups($provider, [$cid => $request], FetchMode::NetworkOnly)[$cid]);
    $this->rememberTransaction($provider, $cid, $lookup, FALSE);
    $this->logTransactionOutcomes($provider, [$cid => $lookup]);
    return $lookup;
  }

  /**
   * Returns a reusable transaction answer from this process, if any.
   */
  protected function freshTransaction(PriceProviderInterface $provider, string $cid, int $now): ?PriceLookup {
    $entry = $this->transactionMemo[$cid] ?? NULL;
    if ($entry === NULL) {
      return NULL;
    }
    $age = $now - $entry['at'];
    if (($entry['pinned'] && $age <= self::PIN_MAX_AGE) || $age <= $provider->getTransactionReuseWindow()) {
      return $entry['lookup'];
    }
    return NULL;
  }

  /**
   * Stores a transaction answer and lets displays in this process use it.
   */
  protected function rememberTransaction(PriceProviderInterface $provider, string $cid, PriceLookup $lookup, bool $pin): void {
    $this->transactionMemo[$cid] = [
      'lookup' => $lookup,
      'at' => $this->time->getCurrentTime(),
      'pinned' => $pin,
    ];
    if ($lookup->isAnswered() && $lookup->source === LookupSource::Provider) {
      $this->memoizeDisplay($cid, $lookup);
    }
  }

  /**
   * Applies the provider's transaction policy to a lookup with no price.
   *
   * A failed lookup either keeps the item's recent live price (the "keep
   * last" policy, same currency only) or stays unpriced, so the resolver
   * chain falls through to Drupal's own price. Whatever the policy, an item
   * whose catalog price is in another currency than the one asked for keeps
   * its current price ("held") rather than mixing currencies in the order.
   */
  protected function applyTransactionPolicy(PriceProviderInterface $provider, string $cid, PriceLookup $lookup): PriceLookup {
    if ($lookup->status === LookupStatus::Found && $lookup->price !== NULL) {
      return $lookup;
    }
    if (!$lookup->status->isFailure() && $lookup->status !== LookupStatus::NotFound) {
      return $lookup;
    }
    $currency = $lookup->request?->currencyCode;
    if ($lookup->status->isFailure()) {
      $this->statistics->increment($provider, 'fallbacks');
      $kept = $this->kept[$cid] ?? NULL;
      if ($provider->getTransactionFailurePolicy() === PriceProviderInterface::POLICY_KEEP_LAST && $kept !== NULL
        && $kept['price']->getCurrencyCode() === $currency
        && $this->time->getCurrentTime() - $kept['fetched'] <= $provider->getKeepLastMaxAge()) {
        return $this->withPrice($lookup, $kept['price'], LookupSource::Kept, $kept['fetched']);
      }
    }
    $catalog = $this->catalogCurrency[$cid] ?? NULL;
    $held = $this->held[$cid] ?? NULL;
    if ($catalog !== NULL && $currency !== NULL && $catalog !== $currency && $held !== NULL && $held->getCurrencyCode() === $currency) {
      return $this->withPrice($lookup, $held, LookupSource::Held, NULL);
    }
    return $lookup;
  }

  /**
   * Copies a lookup with a price from somewhere other than the provider.
   */
  protected function withPrice(PriceLookup $lookup, Price $price, LookupSource $source, ?int $fetched): PriceLookup {
    return new PriceLookup(
      $lookup->status,
      $lookup->providerId,
      $lookup->request,
      $price,
      $source,
      $lookup->reason,
      $fetched,
      NULL,
      $lookup->cacheTags,
      $lookup->variesByCustomer,
    );
  }

  /**
   * Logs what one transaction call could not price live, in few entries.
   *
   * Every transaction fallback is logged (unlike display fallbacks, which
   * are throttled): a cart or order priced without the provider is something
   * finance needs to be able to find. So are items the provider has no price
   * for, items held at an earlier price, and zero prices a provider allows.
   *
   * @param \Drupal\commerce_live_data\Entity\PriceProviderInterface $provider
   *   The provider.
   * @param array<string, \Drupal\commerce_live_data\Lookup\PriceLookup> $lookups
   *   The lookups, after the transaction policy was applied.
   */
  protected function logTransactionOutcomes(PriceProviderInterface $provider, array $lookups): void {
    $groups = ['catalog' => [], 'kept' => [], 'not_found' => [], 'held' => [], 'zero' => []];
    $reason = NULL;
    $currency = '';
    foreach ($lookups as $lookup) {
      $sku = $lookup->request->sku ?? '';
      if ($lookup->source === LookupSource::Held) {
        $groups['held'][] = $sku;
        $currency = (string) $lookup->price?->getCurrencyCode();
      }
      elseif ($lookup->status->isFailure()) {
        $reason ??= $lookup->reason;
        $groups[$lookup->source === LookupSource::Kept ? 'kept' : 'catalog'][] = $sku;
      }
      elseif ($lookup->status === LookupStatus::NotFound) {
        $groups['not_found'][] = $sku;
      }
      elseif ($lookup->price !== NULL && Calculator::compare($lookup->price->getNumber(), '0') === 0) {
        $groups['zero'][] = $sku;
      }
    }
    $context = [
      '%provider' => $provider->id(),
      '@reason' => ($reason ?? FailureReason::Error)->logLabel(),
    ];
    $messages = [
      'catalog' => 'Live price provider %provider failed (@reason) while pricing a cart or order; @count item(s) were priced from the catalog: @skus.',
      'kept' => 'Live price provider %provider failed (@reason) while pricing a cart or order; @count item(s) kept their last live price: @skus.',
      'not_found' => 'Live price provider %provider has no price for @count item(s) in a cart or order; they were priced from the catalog: @skus.',
      'held' => 'Live price provider %provider could not price @count item(s) of a cart or order in @currency; they keep their earlier price rather than mixing currencies: @skus.',
    ];
    foreach ($messages as $group => $message) {
      if ($groups[$group] !== []) {
        $this->logger->warning($message, $context + [
          '@count' => count($groups[$group]),
          '@skus' => self::summarizeSkus($groups[$group]),
          '@currency' => $currency,
        ]);
      }
    }
    if ($groups['zero'] !== []) {
      $this->logger->notice('Live price provider %provider charged a zero price for @skus (zero prices are allowed for this provider).', [
        '%provider' => $provider->id(),
        '@skus' => self::summarizeSkus($groups['zero']),
      ]);
    }
  }

  /**
   * Lists SKUs for a log message, capped so one entry stays readable.
   *
   * @param string[] $skus
   *   The SKUs.
   */
  protected static function summarizeSkus(array $skus): string {
    $skus = array_values(array_unique($skus));
    $shown = array_slice($skus, 0, 20);
    $more = count($skus) - count($shown);
    return implode(', ', $shown) . ($more > 0 ? sprintf(' (and %d more)', $more) : '');
  }

  /**
   * Fetches lookups through the remote data component.
   *
   * @param \Drupal\commerce_live_data\Entity\PriceProviderInterface $provider
   *   The provider.
   * @param array<string, \Drupal\commerce_live_data\Provider\PriceRequest> $requests
   *   The requests, keyed by cache ID.
   * @param \Drupal\remote_data_cache\FetchMode $mode
   *   CacheFirst for displays, NetworkOnly for transactions.
   *
   * @return array<string, \Drupal\commerce_live_data\Lookup\PriceLookup>
   *   One lookup per request, keyed by cache ID.
   */
  protected function fetchLookups(PriceProviderInterface $provider, array $requests, FetchMode $mode): array {
    // The plugin contract promises one customer, store and currency per call.
    $groups = [];
    foreach ($requests as $cid => $request) {
      $groups[$request->customerHash . '|' . $request->storeId . '|' . $request->currencyCode][$cid] = $request;
    }
    $plugin = $provider->getPlugin();
    $lookups = [];
    foreach ($groups as $group) {
      $results = $this->fetcher->fetch(
        $provider,
        $group,
        fn (array $chunk): array => $this->callProvider($provider, $chunk),
        fn (mixed $answer, string $cid): CachePolicy => $this->cachePolicy($provider, $group[$cid], $answer),
        $mode,
        $plugin->getBatchSize(),
      );
      foreach ($results as $cid => $result) {
        $lookups[$cid] = $this->lookupFromResult($provider, $group[$cid], $result);
      }
    }
    return $lookups;
  }

  /**
   * Asks the provider for one batch and returns the usable answers.
   *
   * Runs inside the remote call guard: anything thrown here, by the plugin
   * or by a response event subscriber, counts as a failed call, and so does
   * an item the provider left out. Answers that break the rules (wrong
   * currency, negative amount) are left out, which the component treats as
   * an invalid answer for that item only: it is not cached, and a stale
   * answer may be shown instead. A zero is "no price" unless the provider
   * allows it; prices are rounded to their currency unless it says not to.
   *
   * @param \Drupal\commerce_live_data\Entity\PriceProviderInterface $provider
   *   The provider.
   * @param array<string, \Drupal\commerce_live_data\Provider\PriceRequest> $chunk
   *   The requests, keyed by cache ID.
   *
   * @return array<string, \Drupal\commerce_live_data\Provider\PriceResponse>
   *   The answers, keyed by cache ID.
   */
  protected function callProvider(PriceProviderInterface $provider, array $chunk): array {
    $by_key = [];
    $cid_by_key = [];
    foreach ($chunk as $cid => $request) {
      $by_key[$request->key()] = $request;
      $cid_by_key[$request->key()] = $cid;
    }
    $responses = $provider->getPlugin()->fetchPrices($by_key);
    $responses = array_filter(array_intersect_key($responses, $by_key), static fn ($response): bool => $response instanceof PriceResponse);
    $event = new PriceResponseEvent($provider, $by_key, $responses);
    $this->eventDispatcher->dispatch($event, LiveDataEvents::PRICE_RESPONSE);
    $responses = $event->getResponses();

    $missing = array_diff_key($by_key, $responses);
    if ($missing !== []) {
      // "No price" is an answer a provider gives (PriceResponse::notFound());
      // an item it leaves out is a contract fault, counted as a failure.
      throw RemoteCallException::invalidResponse(sprintf('The provider answered %d of %d items.', count($by_key) - count($missing), count($by_key)));
    }

    $answers = [];
    foreach ($by_key as $key => $request) {
      $response = $responses[$key];
      $price = $response->price;
      if ($price !== NULL) {
        $context = ['%provider' => $provider->id(), '@sku' => $request->sku, '@currency' => $request->currencyCode];
        if ($price->getCurrencyCode() !== $request->currencyCode) {
          $this->logger->warning('Live price provider %provider returned a price for SKU @sku in another currency than @currency; the item is treated as unpriced.', $context);
          continue;
        }
        $sign = Calculator::compare($price->getNumber(), '0');
        if ($sign < 0) {
          $this->logger->warning('Live price provider %provider returned a negative price for SKU @sku; the item is treated as unpriced.', $context);
          continue;
        }
        if ($provider->roundsPrices()) {
          // Rounded before the zero check: 0.004 USD is charged as 0.00.
          $price = $this->rounder->round($price);
          $response = PriceResponse::found($price);
        }
        if (!preg_match('/^0*\d{1,' . self::MAX_INTEGER_DIGITS . '}(\.\d+)?$/', $price->getNumber())) {
          // An order item cannot store it (or, in exponent notation, a
          // database may read it as such): the cart's save would fail.
          $this->logger->warning('Live price provider %provider returned a price for SKU @sku that is too large to charge or not a plain decimal number; the item is treated as unpriced.', $context);
          continue;
        }
        if (!$provider->allowsZeroPrice() && Calculator::compare($price->getNumber(), '0') === 0) {
          // Many ERPs say 0 for "no contract price" or "call for price".
          $this->logger->warning($sign === 0
            ? 'Live price provider %provider returned a zero price for SKU @sku; it is treated as no price (allow zero prices for this provider if it sells free items).'
            : 'Live price provider %provider returned a price for SKU @sku that rounds to zero in @currency; it is treated as no price (allow zero prices for this provider if it sells free items, or turn off rounding).', $context);
          $response = PriceResponse::notFound();
          $price = NULL;
        }
      }
      if ($price === NULL) {
        $this->statistics->increment($provider, 'not_found');
      }
      $answers[$cid_by_key[$key]] = $response;
    }
    return $answers;
  }

  /**
   * Returns how long one answer is kept: by outcome, with the stale windows.
   */
  protected function cachePolicy(PriceProviderInterface $provider, PriceRequest $request, mixed $answer): CachePolicy {
    $found = $answer instanceof PriceResponse && $answer->isFound();
    return new CachePolicy(
      $found ? $provider->getPositiveTtl() : $provider->getNegativeTtl(),
      $provider->getStaleWhileRevalidate(),
      $provider->getStaleIfError(),
      $this->tags($provider, $request),
    );
  }

  /**
   * Turns the component's result into a price lookup.
   */
  protected function lookupFromResult(PriceProviderInterface $provider, PriceRequest $request, FetchResult $result): PriceLookup {
    if (!$result->status->hasValue()) {
      $status = $result->status === FetchStatus::Skipped ? LookupStatus::Skipped : LookupStatus::Failed;
      return $this->failedLookup($provider, $request, $status, $result->reason ?? FailureReason::Error);
    }
    $response = $result->value;
    if (!$response instanceof PriceResponse) {
      // Not something this module stored; never trust it.
      return $this->failedLookup($provider, $request, LookupStatus::Failed, FailureReason::InvalidResponse);
    }
    $source = match ($result->status) {
      FetchStatus::Cached => LookupSource::Cache,
      FetchStatus::Stale => LookupSource::Stale,
      FetchStatus::StaleOnError => LookupSource::StaleOnError,
      default => LookupSource::Provider,
    };
    $now = $this->time->getCurrentTime();
    return new PriceLookup(
      $response->isFound() ? LookupStatus::Found : LookupStatus::NotFound,
      $provider->id(),
      $request,
      $response->price,
      $source,
      $result->reason,
      $result->storedAt ?? $now,
      $result->freshUntil ?? $now,
      $this->tags($provider, $request),
      $provider->variesByCustomer(),
    );
  }

  /**
   * Builds a lookup for a failed or skipped call.
   */
  protected function failedLookup(PriceProviderInterface $provider, PriceRequest $request, LookupStatus $status, FailureReason $reason): PriceLookup {
    return new PriceLookup($status, $provider->id(), $request, NULL, LookupSource::None, $reason, NULL, NULL, $this->tags($provider, $request), $provider->variesByCustomer());
  }

  /**
   * Counts, logs and announces display lookups that fell back.
   *
   * A stale answer served because the provider failed is logged with the
   * fallbacks (the provider is still down) but is not a fallback to the
   * catalog price, so it is not counted or announced as one.
   *
   * @param \Drupal\commerce_live_data\Entity\PriceProviderInterface $provider
   *   The provider.
   * @param array<string, \Drupal\commerce_live_data\Provider\PriceRequest> $requests
   *   The requests just fetched, keyed by cache ID.
   */
  protected function reportDisplayFailures(PriceProviderInterface $provider, array $requests): void {
    $skus = [];
    $reason = NULL;
    foreach (array_keys($requests) as $cid) {
      $lookup = $this->memoizedDisplay($cid);
      if ($lookup === NULL) {
        continue;
      }
      if ($lookup->status->isFailure()) {
        $skus[] = $lookup->request->sku ?? '';
        $reason ??= $lookup->reason;
      }
      elseif ($lookup->source === LookupSource::StaleOnError) {
        $reason ??= $lookup->reason;
      }
    }
    if ($reason === NULL) {
      return;
    }
    $this->fallbackLogger->logDisplayFallback($provider, $reason);
    if ($skus !== []) {
      $this->statistics->increment($provider, 'fallbacks', count($skus));
      $this->eventDispatcher->dispatch(new FallbackEvent(ProviderKind::Price, (string) $provider->id(), LookupPurpose::Display, $reason, $skus), LiveDataEvents::FALLBACK);
    }
  }

  /**
   * Returns the cache tags of a provider's answers about one request.
   *
   * @return string[]
   *   The cache tags.
   */
  protected function tags(PriceProviderInterface $provider, PriceRequest $request): array {
    return array_merge($this->baseTags($provider), [LiveDataCache::skuTag($request->sku)]);
  }

  /**
   * Returns the cache tags every answer from a provider carries.
   *
   * @return string[]
   *   The cache tags.
   */
  protected function baseTags(PriceProviderInterface $provider): array {
    return array_merge($provider->getCacheTags(), $this->providers->getListCacheTags(ProviderKind::Price), [LiveDataCache::kindTag(ProviderKind::Price)]);
  }

}
