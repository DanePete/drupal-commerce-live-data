<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

use Drupal\commerce_live_data\Entity\LocationInterface;
use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\commerce_live_data\Event\LocationsEvent;
use Drupal\commerce_live_data\Provider\AvailabilityResponse;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Lists the locations live availability is shown for.
 *
 * The source is Commerce Stock's locations (commerce_stock_local) when that
 * module is installed, otherwise this module's light location entities. The
 * list is an allowlist: provider quantities for codes not on it are neither
 * shown nor counted. When no location is defined at all, every code the
 * provider returns is shown, labelled with the code itself.
 */
final class LocationRepository {

  /**
   * Use Commerce Stock locations when available, otherwise our own.
   */
  public const string SOURCE_AUTO = 'auto';

  /**
   * Use Commerce Stock locations.
   */
  public const string SOURCE_COMMERCE_STOCK = 'commerce_stock';

  /**
   * Use this module's location entities.
   */
  public const string SOURCE_CONFIG = 'config';

  /**
   * More Commerce Stock locations than this are not loaded.
   */
  protected const int STOCK_LOCATION_LIMIT = 500;

  /**
   * The locations loaded in this process, keyed by code.
   *
   * @var array<string, \Drupal\commerce_live_data\LiveLocation>|null
   */
  protected ?array $locations = NULL;

  /**
   * The key-value collection of location code mismatches.
   */
  public const string MISMATCH_COLLECTION = 'commerce_live_data.location_mismatch';

  /**
   * Seconds between mismatch records and log entries per provider.
   */
  protected const int MISMATCH_INTERVAL = 3600;

  /**
   * Constructs a new LocationRepository.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected EventDispatcherInterface $eventDispatcher,
    #[Autowire(service: 'logger.channel.commerce_live_data')]
    protected LoggerInterface $logger,
    #[Autowire(service: 'keyvalue')]
    protected KeyValueFactoryInterface $keyValue,
    protected TimeInterface $time,
  ) {}

  /**
   * Returns the quantities at the locations a customer may see.
   *
   * @param \Drupal\commerce_live_data\Provider\AvailabilityResponse $response
   *   The provider's answer.
   * @param array<string, \Drupal\commerce_live_data\LiveLocation> $locations
   *   The customer's locations (getLocationsFor()). When the site has no
   *   locations at all, every reported code counts.
   * @param string $provider_id
   *   The provider, for the mismatch record.
   *
   * @return array<string, string>|null
   *   Quantities keyed by location code, or NULL when the provider reported
   *   codes and none is a known location: "unknown", never "none in stock".
   *   That is a mapping fault (an ERP code no location carries), so it is
   *   recorded for the status page and logged. Known means one of the site's
   *   locations, not only the customer's: an answer that lists other
   *   branches but not the customer's own is none for that customer, and a
   *   LOCATIONS subscriber that leaves a customer no location narrows the
   *   list to nothing rather than widening it to every code.
   */
  public function allowedQuantities(AvailabilityResponse $response, array $locations, string $provider_id): ?array {
    $known = $this->getLocations() + $locations;
    if ($known === []) {
      return $response->quantities;
    }
    if ($response->quantities !== [] && array_intersect_key($response->quantities, $known) === []) {
      $this->recordMismatch($provider_id, array_map('strval', array_keys($response->quantities)));
      return NULL;
    }
    return array_intersect_key($response->quantities, $locations);
  }

  /**
   * Records codes a provider reported that match no location.
   *
   * Written and logged at most once an hour per provider, so a mapping
   * fault on every product view is one clear entry, not a flood.
   *
   * @param string $provider_id
   *   The provider.
   * @param string[] $codes
   *   The reported codes.
   */
  public function recordMismatch(string $provider_id, array $codes): void {
    $store = $this->keyValue->get(self::MISMATCH_COLLECTION);
    $previous = $store->get($provider_id);
    $now = $this->time->getCurrentTime();
    if (is_array($previous) && $now - (int) ($previous['time'] ?? 0) < self::MISMATCH_INTERVAL) {
      return;
    }
    $codes = array_slice(array_map(static fn (string $code): string => mb_substr($code, 0, 64), $codes), 0, 10);
    $store->set($provider_id, ['codes' => $codes, 'time' => $now]);
    $this->logger->warning('Live availability provider %provider reported location codes that match no location (@codes); those items are treated as unknown, never as out of stock. Give each location the code the provider uses.', [
      '%provider' => $provider_id,
      '@codes' => implode(', ', $codes),
    ]);
  }

  /**
   * Returns the recorded mismatches.
   *
   * @return array<string, array{codes: string[], time: int}>
   *   Mismatches keyed by provider ID.
   */
  public function getMismatches(): array {
    $mismatches = [];
    foreach ($this->keyValue->get(self::MISMATCH_COLLECTION)->getAll() as $provider_id => $record) {
      if (is_array($record) && isset($record['codes'], $record['time']) && is_array($record['codes'])) {
        $mismatches[(string) $provider_id] = [
          'codes' => array_map('strval', $record['codes']),
          'time' => (int) $record['time'],
        ];
      }
    }
    return $mismatches;
  }

  /**
   * Whether Commerce Stock locations are used without a code field.
   *
   * Their codes are then the Drupal location IDs, which no ERP knows.
   */
  public function usesStockIdsAsCodes(): bool {
    return $this->getSource() === self::SOURCE_COMMERCE_STOCK
      && (string) ($this->configFactory->get('commerce_live_data.settings')->get('locations.stock_code_field') ?? '') === '';
  }

  /**
   * Returns the source actually in use.
   *
   * @return string
   *   SOURCE_COMMERCE_STOCK or SOURCE_CONFIG.
   */
  public function getSource(): string {
    $setting = (string) ($this->configFactory->get('commerce_live_data.settings')->get('locations.source') ?? self::SOURCE_AUTO);
    $stock_available = $this->entityTypeManager->hasDefinition('commerce_stock_location');
    if ($setting === self::SOURCE_CONFIG || !$stock_available) {
      return self::SOURCE_CONFIG;
    }
    return self::SOURCE_COMMERCE_STOCK;
  }

  /**
   * Returns every active location, in display order, keyed by code.
   *
   * @return array<string, \Drupal\commerce_live_data\LiveLocation>
   *   The locations.
   */
  public function getLocations(): array {
    if ($this->locations === NULL) {
      $locations = $this->getSource() === self::SOURCE_COMMERCE_STOCK ? $this->loadStockLocations() : $this->loadConfigLocations();
      uasort($locations, static function (LiveLocation $a, LiveLocation $b): int {
        return [$a->weight, $a->label, $a->code] <=> [$b->weight, $b->label, $b->code];
      });
      $this->locations = $locations;
    }
    return $this->locations;
  }

  /**
   * Returns the locations shown to a customer, after the LOCATIONS event.
   *
   * @return array<string, \Drupal\commerce_live_data\LiveLocation>
   *   The locations, in display order, keyed by code. Empty means "no
   *   locations are defined": every provider code is shown.
   */
  public function getLocationsFor(AccountInterface $account, ?string $customer_key, ?StoreInterface $store): array {
    $event = new LocationsEvent($account, $customer_key, $store, $this->getLocations());
    $this->eventDispatcher->dispatch($event, LiveDataEvents::LOCATIONS);
    return $event->getLocations();
  }

  /**
   * Whether the locations shown can differ between customers.
   *
   * True when anything subscribes to the LOCATIONS event; renders must then
   * vary by customer even if availability itself does not.
   */
  public function hasCustomerDependentLocations(): bool {
    return $this->eventDispatcher->hasListeners(LiveDataEvents::LOCATIONS);
  }

  /**
   * Returns the cache tags that invalidate the location list.
   *
   * @return string[]
   *   The cache tags.
   */
  public function getCacheTags(): array {
    $entity_type_id = $this->getSource() === self::SOURCE_COMMERCE_STOCK ? 'commerce_stock_location' : 'commerce_live_data_location';
    return array_merge(
      $this->entityTypeManager->getDefinition($entity_type_id)->getListCacheTags(),
      ['config:commerce_live_data.settings'],
    );
  }

  /**
   * Forgets the locations loaded in this process.
   */
  public function reset(): void {
    $this->locations = NULL;
  }

  /**
   * Loads this module's enabled location entities.
   *
   * @return array<string, \Drupal\commerce_live_data\LiveLocation>
   *   The locations, keyed by code.
   */
  protected function loadConfigLocations(): array {
    $locations = [];
    foreach ($this->entityTypeManager->getStorage('commerce_live_data_location')->loadByProperties(['status' => TRUE]) as $entity) {
      if ($entity instanceof LocationInterface && $entity->getCode() !== '') {
        $locations[$entity->getCode()] = new LiveLocation($entity->getCode(), (string) $entity->label(), $entity->getWeight());
      }
    }
    return $locations;
  }

  /**
   * Loads active Commerce Stock locations.
   *
   * The provider code is the stock location ID, or the value of the field
   * configured in the module settings when the location has one.
   *
   * @return array<string, \Drupal\commerce_live_data\LiveLocation>
   *   The locations, keyed by code.
   */
  protected function loadStockLocations(): array {
    $storage = $this->entityTypeManager->getStorage('commerce_stock_location');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', TRUE)
      ->range(0, self::STOCK_LOCATION_LIMIT + 1)
      ->execute();
    if (count($ids) > self::STOCK_LOCATION_LIMIT) {
      $this->logger->warning('More than @limit active stock locations exist; live availability shows the first @limit.', ['@limit' => self::STOCK_LOCATION_LIMIT]);
      $ids = array_slice($ids, 0, self::STOCK_LOCATION_LIMIT, TRUE);
    }
    $code_field = (string) ($this->configFactory->get('commerce_live_data.settings')->get('locations.stock_code_field') ?? '');
    $locations = [];
    foreach ($storage->loadMultiple($ids) as $entity) {
      $code = (string) $entity->id();
      if ($code_field !== '' && $entity instanceof FieldableEntityInterface && $entity->hasField($code_field) && !$entity->get($code_field)->isEmpty()) {
        $value = $entity->get($code_field)->getString();
        $code = $value !== '' ? $value : $code;
      }
      $locations[$code] = new LiveLocation($code, (string) $entity->label(), 0);
    }
    return $locations;
  }

}
