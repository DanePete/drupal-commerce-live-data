<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

use Drupal\commerce_live_data\Entity\AvailabilityProviderInterface;
use Drupal\commerce_live_data\Event\AvailabilityResponseEvent;
use Drupal\commerce_live_data\Event\FallbackEvent;
use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\commerce_live_data\Lookup\AvailabilityLookup;
use Drupal\commerce_live_data\Provider\AvailabilityRequest;
use Drupal\commerce_live_data\Provider\AvailabilityResponse;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\remote_data_cache\CachePolicy;
use Drupal\remote_data_cache\FailureReason;
use Drupal\remote_data_cache\FetchMode;
use Drupal\remote_data_cache\FetchResult;
use Drupal\remote_data_cache\FetchStatus;
use Drupal\remote_data_cache\RemoteDataFetcher;
use Drupal\remote_data_cache\Statistics;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Looks up live per-location availability.
 *
 * Answers are cached with two lifetimes: a short one while anything is in
 * stock, so a cached "in stock" cannot outlive a real drop to zero, and a
 * separate one for "nothing available" and "unknown item". Stale serving is
 * off unless the provider turns it on.
 */
final class LiveAvailabilityManager {

  /**
   * Lookups made in this process, keyed by purpose and cache ID.
   *
   * @var array<string, array<string, array{lookup: \Drupal\commerce_live_data\Lookup\AvailabilityLookup, at: int}>>
   */
  protected array $memo = ['display' => [], 'transaction' => []];

  /**
   * How long a lookup is reused in one process, in seconds.
   *
   * Transactions (add to cart, a refresh) reuse a fresh answer briefly, as
   * Commerce checks one item several times; displays reuse theirs until
   * their data expires. In a long-running process neither outlives this by
   * much, so a queue worker sees stock change.
   */
  protected const int MEMO_MAX_AGE = 10;

  /**
   * Constructs a new LiveAvailabilityManager.
   */
  public function __construct(
    protected ProviderRepository $providers,
    protected CustomerKeyResolverInterface $customerKeys,
    protected RemoteDataFetcher $fetcher,
    protected Statistics $statistics,
    protected FallbackLogger $fallbackLogger,
    protected TimeInterface $time,
    protected EventDispatcherInterface $eventDispatcher,
  ) {}

  /**
   * Looks up the live availability of a variation.
   *
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface $variation
   *   The variation.
   * @param \Drupal\Core\Session\AccountInterface $customer
   *   The customer.
   * @param \Drupal\commerce_store\Entity\StoreInterface $store
   *   The store.
   * @param \Drupal\commerce_live_data\LookupPurpose $purpose
   *   Display (cache first) or transaction: enforcement at add to cart and
   *   refresh, always asked of the provider.
   * @param \Drupal\Core\Entity\EntityInterface|null $organization
   *   The organization the customer buys for (Commerce 4), if any.
   */
  public function lookup(ProductVariationInterface $variation, AccountInterface $customer, StoreInterface $store, LookupPurpose $purpose = LookupPurpose::Display, ?EntityInterface $organization = NULL): AvailabilityLookup {
    $provider = $this->providers->getAvailabilityProvider($variation);
    if ($provider === NULL) {
      return AvailabilityLookup::notApplicable(NULL, $this->providers->getListCacheTags(ProviderKind::Availability));
    }
    $request = $this->buildRequest($provider, $variation, $customer, $store, $organization);
    if ($request === NULL) {
      return AvailabilityLookup::notApplicable($provider->id(), $this->baseTags($provider), $provider->variesByCustomer());
    }
    $cid = LiveDataCache::cid(ProviderKind::Availability, (string) $provider->id(), $request->key());
    $memoized = $this->memoized($purpose, $cid);
    if ($memoized !== NULL) {
      return $memoized;
    }
    $lookup = $this->fetchLookups($provider, [$cid => $request], $purpose)[$cid];
    $this->memoize($purpose, $cid, $lookup);
    $this->reportFailures($provider, [$cid => $lookup]);
    return $lookup;
  }

  /**
   * Fetches several lookups at once, one batched call per provider.
   *
   * @param list<array{0: \Drupal\commerce_product\Entity\ProductVariationInterface, 1: \Drupal\Core\Session\AccountInterface, 2: \Drupal\commerce_store\Entity\StoreInterface, 3?: \Drupal\Core\Entity\EntityInterface|null}> $items
   *   The items: variation, customer, store, and optionally the
   *   organization.
   * @param \Drupal\commerce_live_data\LookupPurpose $purpose
   *   Display or transaction.
   */
  public function prefetch(array $items, LookupPurpose $purpose = LookupPurpose::Display): void {
    $groups = [];
    foreach ($items as $item) {
      [$variation, $customer, $store] = $item;
      $provider = $this->providers->getAvailabilityProvider($variation);
      if ($provider === NULL) {
        continue;
      }
      $request = $this->buildRequest($provider, $variation, $customer, $store, $item[3] ?? NULL);
      if ($request === NULL) {
        continue;
      }
      $cid = LiveDataCache::cid(ProviderKind::Availability, (string) $provider->id(), $request->key());
      $groups[(string) $provider->id()]['provider'] = $provider;
      $groups[(string) $provider->id()]['requests'][$cid] = $request;
    }
    foreach ($groups as $group) {
      $provider = $group['provider'];
      $requests = array_filter($group['requests'], fn (string $cid): bool => $this->memoized($purpose, $cid) === NULL, ARRAY_FILTER_USE_KEY);
      if ($requests === []) {
        continue;
      }
      $lookups = $this->fetchLookups($provider, $requests, $purpose);
      foreach ($lookups as $cid => $lookup) {
        $this->memoize($purpose, $cid, $lookup);
      }
      $this->reportFailures($provider, $lookups);
    }
  }

  /**
   * Builds the provider request, or NULL if the customer cannot be asked for.
   */
  public function buildRequest(AvailabilityProviderInterface $provider, ProductVariationInterface $variation, AccountInterface $customer, StoreInterface $store, ?EntityInterface $organization = NULL): ?AvailabilityRequest {
    $sku = trim((string) $variation->getSku());
    if ($sku === '' || $variation->id() === NULL) {
      return NULL;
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
    return new AvailabilityRequest((int) $variation->id(), $sku, $customer_key, $customer_hash, (string) $store->id(), (string) $store->uuid());
  }

  /**
   * Forgets everything looked up in this process.
   */
  public function reset(): void {
    $this->memo = ['display' => [], 'transaction' => []];
  }

  /**
   * Returns a lookup made earlier in this process, if still usable.
   */
  protected function memoized(LookupPurpose $purpose, string $cid): ?AvailabilityLookup {
    $entry = $this->memo[$purpose->value][$cid] ?? NULL;
    if ($entry === NULL) {
      return NULL;
    }
    $now = $this->time->getCurrentTime();
    $lookup = $entry['lookup'];
    $still_fresh = $purpose === LookupPurpose::Display && $lookup->expiresAt !== NULL && $now < $lookup->expiresAt && !$lookup->source->isStale() && !$lookup->status->isFailure();
    if ($now - $entry['at'] <= self::MEMO_MAX_AGE || $still_fresh) {
      return $lookup;
    }
    unset($this->memo[$purpose->value][$cid]);
    return NULL;
  }

  /**
   * Remembers a lookup for this process.
   *
   * @param \Drupal\commerce_live_data\LookupPurpose $purpose
   *   What the lookup was for.
   * @param string $cid
   *   The lookup's cache ID.
   * @param \Drupal\commerce_live_data\Lookup\AvailabilityLookup $lookup
   *   The lookup.
   */
  protected function memoize(LookupPurpose $purpose, string $cid, AvailabilityLookup $lookup): void {
    $this->memo[$purpose->value][$cid] = ['lookup' => $lookup, 'at' => $this->time->getCurrentTime()];
    if ($purpose === LookupPurpose::Transaction && $lookup->isAnswered()) {
      // What enforcement just saw, displays in this process may show.
      $this->memo[LookupPurpose::Display->value][$cid] = ['lookup' => $lookup, 'at' => $this->time->getCurrentTime()];
    }
  }

  /**
   * Fetches lookups through the remote data component.
   *
   * Cache first for displays; transactions always ask the provider (and
   * write the answer through, so displays catch up).
   *
   * @param \Drupal\commerce_live_data\Entity\AvailabilityProviderInterface $provider
   *   The provider.
   * @param array<string, \Drupal\commerce_live_data\Provider\AvailabilityRequest> $requests
   *   The requests, keyed by cache ID.
   * @param \Drupal\commerce_live_data\LookupPurpose $purpose
   *   What the lookups are for.
   *
   * @return array<string, \Drupal\commerce_live_data\Lookup\AvailabilityLookup>
   *   One lookup per request, keyed by cache ID.
   */
  protected function fetchLookups(AvailabilityProviderInterface $provider, array $requests, LookupPurpose $purpose = LookupPurpose::Display): array {
    $groups = [];
    foreach ($requests as $cid => $request) {
      $groups[$request->customerHash . '|' . $request->storeId][$cid] = $request;
    }
    $plugin = $provider->getPlugin();
    $lookups = [];
    foreach ($groups as $group) {
      $results = $this->fetcher->fetch(
        $provider,
        $group,
        fn (array $chunk): array => $this->callProvider($provider, $chunk),
        fn (mixed $answer, string $cid): CachePolicy => $this->cachePolicy($provider, $group[$cid], $answer),
        $purpose === LookupPurpose::Transaction ? FetchMode::NetworkOnly : FetchMode::CacheFirst,
        $plugin->getBatchSize(),
      );
      foreach ($results as $cid => $result) {
        $lookups[$cid] = $this->lookupFromResult($provider, $group[$cid], $result);
      }
    }
    return $lookups;
  }

  /**
   * Asks the provider for one batch and returns its answers by cache ID.
   *
   * Runs inside the remote call guard: anything thrown here, by the plugin
   * or by a response event subscriber, counts as a failed call.
   *
   * @param \Drupal\commerce_live_data\Entity\AvailabilityProviderInterface $provider
   *   The provider.
   * @param array<string, \Drupal\commerce_live_data\Provider\AvailabilityRequest> $chunk
   *   The requests, keyed by cache ID.
   *
   * @return array<string, \Drupal\commerce_live_data\Provider\AvailabilityResponse>
   *   The answers, keyed by cache ID.
   */
  protected function callProvider(AvailabilityProviderInterface $provider, array $chunk): array {
    $by_key = [];
    $cid_by_key = [];
    foreach ($chunk as $cid => $request) {
      $by_key[$request->key()] = $request;
      $cid_by_key[$request->key()] = $cid;
    }
    $responses = $provider->getPlugin()->fetchAvailability($by_key);
    $responses = array_filter(array_intersect_key($responses, $by_key), static fn ($response): bool => $response instanceof AvailabilityResponse);
    $event = new AvailabilityResponseEvent($provider, $by_key, $responses);
    $this->eventDispatcher->dispatch($event, LiveDataEvents::AVAILABILITY_RESPONSE);
    $responses = $event->getResponses();

    $answers = [];
    foreach ($by_key as $key => $request) {
      $response = $responses[$key] ?? AvailabilityResponse::notFound();
      if (!$response->found) {
        $this->statistics->increment($provider, 'not_found');
      }
      $answers[$cid_by_key[$key]] = $response;
    }
    return $answers;
  }

  /**
   * Returns how long one answer is kept: short while anything is in stock.
   */
  protected function cachePolicy(AvailabilityProviderInterface $provider, AvailabilityRequest $request, mixed $answer): CachePolicy {
    $in_stock = $answer instanceof AvailabilityResponse && $answer->isInStock();
    return new CachePolicy(
      $in_stock ? $provider->getPositiveTtl() : $provider->getNegativeTtl(),
      $provider->getStaleWhileRevalidate(),
      $provider->getStaleIfError(),
      $this->tags($provider, $request),
    );
  }

  /**
   * Turns the component's result into an availability lookup.
   */
  protected function lookupFromResult(AvailabilityProviderInterface $provider, AvailabilityRequest $request, FetchResult $result): AvailabilityLookup {
    if (!$result->status->hasValue()) {
      $status = $result->status === FetchStatus::Skipped ? LookupStatus::Skipped : LookupStatus::Failed;
      return $this->failedLookup($provider, $request, $status, $result->reason ?? FailureReason::Error);
    }
    $response = $result->value;
    if (!$response instanceof AvailabilityResponse) {
      return $this->failedLookup($provider, $request, LookupStatus::Failed, FailureReason::InvalidResponse);
    }
    $source = match ($result->status) {
      FetchStatus::Cached => LookupSource::Cache,
      FetchStatus::Stale => LookupSource::Stale,
      FetchStatus::StaleOnError => LookupSource::StaleOnError,
      default => LookupSource::Provider,
    };
    $now = $this->time->getCurrentTime();
    return new AvailabilityLookup(
      $response->found ? LookupStatus::Found : LookupStatus::NotFound,
      $provider->id(),
      $request,
      $response,
      $source,
      $result->reason,
      $result->storedAt ?? $now,
      $result->freshUntil ?? $now,
      $this->tags($provider, $request),
      $provider->variesByCustomer(),
      $provider->enforcesAvailability(),
    );
  }

  /**
   * Builds a lookup for a failed or skipped call.
   */
  protected function failedLookup(AvailabilityProviderInterface $provider, AvailabilityRequest $request, LookupStatus $status, FailureReason $reason): AvailabilityLookup {
    return new AvailabilityLookup($status, $provider->id(), $request, NULL, LookupSource::None, $reason, NULL, NULL, $this->tags($provider, $request), $provider->variesByCustomer(), $provider->enforcesAvailability());
  }

  /**
   * Counts, logs and announces lookups that fell back.
   *
   * @param \Drupal\commerce_live_data\Entity\AvailabilityProviderInterface $provider
   *   The provider.
   * @param array<string, \Drupal\commerce_live_data\Lookup\AvailabilityLookup> $lookups
   *   The lookups just made, keyed by cache ID.
   */
  protected function reportFailures(AvailabilityProviderInterface $provider, array $lookups): void {
    $skus = [];
    $reason = NULL;
    foreach ($lookups as $lookup) {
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
      $this->eventDispatcher->dispatch(new FallbackEvent(ProviderKind::Availability, (string) $provider->id(), LookupPurpose::Display, $reason, $skus), LiveDataEvents::FALLBACK);
    }
  }

  /**
   * Returns the cache tags of a provider's answers about one request.
   *
   * @return string[]
   *   The cache tags.
   */
  protected function tags(AvailabilityProviderInterface $provider, AvailabilityRequest $request): array {
    return array_merge($this->baseTags($provider), [LiveDataCache::skuTag($request->sku)]);
  }

  /**
   * Returns the cache tags every answer from a provider carries.
   *
   * @return string[]
   *   The cache tags.
   */
  protected function baseTags(AvailabilityProviderInterface $provider): array {
    return array_merge($provider->getCacheTags(), $this->providers->getListCacheTags(ProviderKind::Availability), [LiveDataCache::kindTag(ProviderKind::Availability)]);
  }

}
