<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\commerce_live_data\CustomerKeyResolverInterface;
use Drupal\commerce_live_data\Entity\AvailabilityProviderInterface;
use Drupal\commerce_live_data\Entity\PriceProviderInterface;
use Drupal\commerce_live_data\Entity\ProviderInterface;
use Drupal\commerce_live_data\LiveDataCache;
use Drupal\commerce_live_data\Provider\AvailabilityRequest;
use Drupal\commerce_live_data\Provider\PriceRequest;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\ProviderRepository;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_store\CurrentStoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\remote_data_cache\CircuitBreaker;
use Drupal\remote_data_cache\CircuitState;
use Drupal\remote_data_cache\Exception\RemoteCallException;
use Drupal\remote_data_cache\Exception\RemoteCallSkippedException;
use Drupal\remote_data_cache\RemoteCallInvoker;
use Drupal\remote_data_cache\Statistics;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Drush commands for operators and deploy scripts.
 */
final class CommerceLiveDataCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Constructs a new CommerceLiveDataCommands.
   */
  public function __construct(
    protected ProviderRepository $providers,
    protected CircuitBreaker $circuitBreaker,
    protected Statistics $statistics,
    protected RemoteCallInvoker $invoker,
    protected CustomerKeyResolverInterface $customerKeys,
    protected CurrentStoreInterface $currentStore,
    #[Autowire(service: 'cache_tags.invalidator')]
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected TimeInterface $time,
  ) {
    parent::__construct();
  }

  /**
   * Lists providers with their circuit state and last 24 hours of counters.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'commerce-live-data:status', aliases: ['cld-status'])]
  #[CLI\FieldLabels(labels: [
    'kind' => 'Kind',
    'id' => 'ID',
    'label' => 'Label',
    'enabled' => 'Enabled',
    'plugin' => 'Plugin',
    'circuit' => 'Circuit',
    'lookups' => 'Lookups',
    'hit_rate' => 'From cache',
    'stale' => 'Served stale',
    'calls' => 'Calls',
    'failures' => 'Failures',
    'timeouts' => 'Timeouts',
    'skipped' => 'Skipped',
    'fallbacks' => 'Fallbacks',
    'p95' => 'p95 ms',
  ])]
  #[CLI\DefaultTableFields(fields: [
    'kind',
    'id',
    'enabled',
    'circuit',
    'lookups',
    'hit_rate',
    'calls',
    'failures',
    'fallbacks',
    'p95',
  ])]
  #[CLI\Usage(name: 'drush commerce-live-data:status --format=json', description: 'Provider health as JSON, for monitoring.')]
  public function status(array $options = ['format' => 'table']): RowsOfFields {
    $rows = [];
    $since = $this->time->getCurrentTime() - 86400;
    foreach ([ProviderKind::Price, ProviderKind::Availability] as $kind) {
      foreach ($this->providers->getAllProviders($kind) as $provider) {
        $summary = $this->statistics->getSummary($provider->getSourceKey(), $since);
        $rows[] = [
          'kind' => $kind->value,
          'id' => (string) $provider->id(),
          'label' => (string) $provider->label(),
          'enabled' => $provider->status() ? 'yes' : 'no',
          'plugin' => (string) $provider->getPluginId(),
          'circuit' => $this->circuitBreaker->getRecord($provider)['state']->value,
          'lookups' => $summary['lookups'],
          'hit_rate' => $summary['hit_rate'] === NULL ? '' : round((float) $summary['hit_rate'] * 100, 1) . '%',
          'stale' => $summary['stale'],
          'calls' => $summary['calls'],
          'failures' => $summary['failures'],
          'timeouts' => $summary['timeouts'],
          'skipped' => $summary['skipped'],
          'fallbacks' => $summary['fallbacks'],
          'p95' => $summary['latency_p95'] ?? '',
        ];
      }
    }
    return new RowsOfFields($rows);
  }

  /**
   * Checks enabled providers; fails on misconfiguration or open circuits.
   */
  #[CLI\Command(name: 'commerce-live-data:check', aliases: ['cld-check'])]
  #[CLI\Usage(name: 'drush commerce-live-data:check', description: 'Exit 1 when an enabled provider is misconfigured or its circuit is open; for monitoring and post-deploy checks.')]
  public function check(): int {
    $problems = [];
    $count = 0;
    foreach ([ProviderKind::Price, ProviderKind::Availability] as $kind) {
      foreach ($this->providers->getEnabledProviders($kind) as $provider) {
        $count++;
        foreach ($provider->getPlugin()->checkConfiguration() as $problem) {
          $problems[] = sprintf('%s provider %s: %s', $kind->value, $provider->id(), $problem);
        }
        $state = $this->circuitBreaker->getRecord($provider)['state'];
        if ($state !== CircuitState::Closed) {
          $problems[] = sprintf('%s provider %s: circuit %s', $kind->value, $provider->id(), $state->value);
        }
      }
    }
    if ($problems !== []) {
      foreach ($problems as $problem) {
        $this->io()->error($problem);
      }
      return self::EXIT_FAILURE;
    }
    $this->io()->success(sprintf('%d enabled provider(s), all configured, all circuits closed.', $count));
    return self::EXIT_SUCCESS;
  }

  /**
   * Closes a provider's circuit breaker.
   */
  #[CLI\Command(name: 'commerce-live-data:reset-circuit', aliases: ['cld-reset'])]
  #[CLI\Argument(name: 'kind', description: 'price or availability.')]
  #[CLI\Argument(name: 'id', description: 'The provider machine name.')]
  public function resetCircuit(string $kind, string $id): int {
    $provider = $this->loadProvider($kind, $id);
    if ($provider === NULL) {
      return self::EXIT_FAILURE;
    }
    $this->circuitBreaker->reset($provider);
    $this->invoker->reset();
    $this->io()->success(sprintf('The circuit of %s provider %s is closed.', $kind, $id));
    return self::EXIT_SUCCESS;
  }

  /**
   * Asks a provider about one SKU, bypassing the cache and the breaker.
   *
   * @param string $kind
   *   The kind: "price" or "availability".
   * @param string $id
   *   The provider machine name.
   * @param string $sku
   *   The SKU.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'commerce-live-data:lookup', aliases: ['cld-lookup'])]
  #[CLI\Argument(name: 'kind', description: 'price or availability.')]
  #[CLI\Argument(name: 'id', description: 'The provider machine name.')]
  #[CLI\Argument(name: 'sku', description: 'The SKU to look up.')]
  #[CLI\Option(name: 'customer', description: 'The customer key to send, if the provider varies by customer.')]
  #[CLI\Option(name: 'quantity', description: 'The quantity to price (price providers).')]
  #[CLI\Usage(name: 'drush commerce-live-data:lookup price erp ACME-100 --customer=C-1001 --quantity=5', description: 'Price 5 of ACME-100 for customer C-1001.')]
  public function lookup(
    string $kind,
    string $id,
    string $sku,
    array $options = ['customer' => self::REQ, 'quantity' => '1'],
  ): int {
    $provider = $this->loadProvider($kind, $id);
    $store = $this->currentStore->getStore();
    if ($provider === NULL || $store === NULL) {
      if ($store === NULL) {
        $this->io()->error('No store exists.');
      }
      return self::EXIT_FAILURE;
    }
    $customer = is_string($options['customer']) && $options['customer'] !== '' && $provider->variesByCustomer() ? $options['customer'] : NULL;
    $hash = $customer === NULL ? '*' : $this->customerKeys->hashCustomerKey($customer);
    $started = (int) hrtime(TRUE);
    try {
      if ($provider instanceof PriceProviderInterface) {
        $quantity = (string) $options['quantity'];
        if (!is_numeric($quantity) || Calculator::compare($quantity, '0') <= 0) {
          $this->io()->error('The quantity must be a number above zero.');
          return self::EXIT_FAILURE;
        }
        $request = new PriceRequest(0, $sku, Calculator::trim($quantity), $customer, $hash, (string) $store->id(), (string) $store->uuid(), (string) $store->getDefaultCurrencyCode());
        $plugin = $provider->getPlugin();
        $response = $this->invoker->invoke($provider, static fn (): array => $plugin->fetchPrices([$request->key() => $request]), TRUE)[$request->key()] ?? NULL;
        $this->output()->writeln($response?->price !== NULL
          ? sprintf('Price: %s %s', $response->price->getNumber(), $response->price->getCurrencyCode())
          : 'No price for this item.');
      }
      elseif ($provider instanceof AvailabilityProviderInterface) {
        $request = new AvailabilityRequest(0, $sku, $customer, $hash, (string) $store->id(), (string) $store->uuid());
        $plugin = $provider->getPlugin();
        $response = $this->invoker->invoke($provider, static fn (): array => $plugin->fetchAvailability([$request->key() => $request]), TRUE)[$request->key()] ?? NULL;
        if ($response === NULL || !$response->found) {
          $this->output()->writeln('The item is unknown to the provider.');
        }
        else {
          foreach ($response->quantities as $code => $quantity) {
            $this->output()->writeln(sprintf('%s: %s', $code, $quantity));
          }
          $this->output()->writeln('Backorderable: ' . ($response->backorderable ? 'yes' : 'no'));
        }
      }
    }
    catch (RemoteCallException | RemoteCallSkippedException $e) {
      $this->io()->error(sprintf('Failed (%s): %s', $e->reason->value, $e->getMessage()));
      return self::EXIT_FAILURE;
    }
    $this->output()->writeln(sprintf('Took %d ms.', (int) round(((int) hrtime(TRUE) - $started) / 1_000_000)));
    return self::EXIT_SUCCESS;
  }

  /**
   * Drops cached live data, for one SKU or everything.
   *
   * Cached answers and the rendered fragments carry the same cache tags, so
   * both refresh. Invalidated answers are not served stale either. An ERP
   * webhook can do the same by invalidating LiveDataCache::skuTag().
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'commerce-live-data:invalidate', aliases: ['cld-invalidate'])]
  #[CLI\Option(name: 'sku', description: 'Invalidate one SKU (repeatable via commas).')]
  #[CLI\Option(name: 'all', description: 'Invalidate all live data.')]
  public function invalidate(array $options = ['sku' => self::REQ, 'all' => FALSE]): int {
    if (!empty($options['all'])) {
      $this->cacheTagsInvalidator->invalidateTags([
        LiveDataCache::kindTag(ProviderKind::Price),
        LiveDataCache::kindTag(ProviderKind::Availability),
      ]);
      $this->io()->success('All live data was invalidated.');
      return self::EXIT_SUCCESS;
    }
    $skus = array_filter(array_map('trim', explode(',', (string) ($options['sku'] ?? ''))));
    if ($skus === []) {
      $this->io()->error('Give --sku=SKU[,SKU...] or --all.');
      return self::EXIT_FAILURE;
    }
    $this->cacheTagsInvalidator->invalidateTags(array_map([LiveDataCache::class, 'skuTag'], $skus));
    $this->io()->success(sprintf('Invalidated live data for %d SKU(s).', count($skus)));
    return self::EXIT_SUCCESS;
  }

  /**
   * Loads a provider by kind and ID, logging an error when it does not exist.
   */
  protected function loadProvider(string $kind, string $id): ?ProviderInterface {
    $provider_kind = ProviderKind::tryFrom($kind);
    if ($provider_kind === NULL) {
      $this->io()->error('The kind must be "price" or "availability".');
      return NULL;
    }
    $provider = $this->providers->getAllProviders($provider_kind)[$id] ?? NULL;
    if (!$provider instanceof ProviderInterface || !$provider->hasValidPlugin()) {
      $this->io()->error(sprintf('No usable %s provider "%s".', $kind, $id));
      return NULL;
    }
    return $provider;
  }

}
