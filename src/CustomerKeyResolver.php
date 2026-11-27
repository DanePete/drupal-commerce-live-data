<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

use Drupal\commerce_live_data\Event\CustomerKeyEvent;
use Drupal\commerce_live_data\Event\LiveDataEvents;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Resolves customer keys from the module settings and the CUSTOMER_KEY event.
 */
final class CustomerKeyResolver implements CustomerKeyResolverInterface {

  /**
   * Keys resolved in this process, keyed by "uid:store".
   *
   * @var array<string, string|null>
   */
  protected array $resolved = [];

  /**
   * When each key was resolved, for long-running processes.
   *
   * @var array<string, int>
   */
  protected array $resolvedAt = [];

  /**
   * How long a resolved key is reused, in seconds.
   *
   * A request is over long before this; a queue worker or a Drush command
   * sees a customer's changed account number within a minute.
   */
  protected const int MEMO_MAX_AGE = 60;

  /**
   * Constructs a new CustomerKeyResolver.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EventDispatcherInterface $eventDispatcher,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getCustomerKey(AccountInterface $account, ?StoreInterface $store = NULL, ?EntityInterface $organization = NULL): ?string {
    // Keyed by organization too: on Commerce 4 a user can switch the
    // organization they buy for mid-request.
    $memo_key = $account->id() . ':' . ($store?->id() ?? '') . ':' . ($organization?->id() ?? '');
    $now = $this->time->getCurrentTime();
    if (array_key_exists($memo_key, $this->resolved) && $now - $this->resolvedAt[$memo_key] <= self::MEMO_MAX_AGE) {
      return $this->resolved[$memo_key];
    }

    $settings = $this->configFactory->get('commerce_live_data.settings');
    $key = NULL;
    if ($account->isAnonymous()) {
      $key = self::clean($settings->get('anonymous.customer_key'));
    }
    elseif ($settings->get('customer_key.source') === 'field') {
      $key = $this->keyFromField($account, (string) $settings->get('customer_key.field'));
    }
    else {
      $key = (string) $account->id();
    }

    $event = new CustomerKeyEvent($account, $store, $key, $organization);
    $this->eventDispatcher->dispatch($event, LiveDataEvents::CUSTOMER_KEY);
    $this->resolvedAt[$memo_key] = $now;
    return $this->resolved[$memo_key] = self::clean($event->getCustomerKey());
  }

  /**
   * {@inheritdoc}
   */
  public function hashCustomerKey(?string $customer_key): string {
    if ($customer_key === NULL) {
      return 'none';
    }
    // Keyed so cache IDs and cache context values reveal nothing about the
    // account numbers behind them.
    return substr(Crypt::hmacBase64($customer_key, Settings::getHashSalt() . ':commerce_live_data'), 0, 22);
  }

  /**
   * {@inheritdoc}
   */
  public function reset(): void {
    $this->resolved = [];
    $this->resolvedAt = [];
  }

  /**
   * Reads the key from a field on the user entity.
   */
  protected function keyFromField(AccountInterface $account, string $field_name): ?string {
    if ($field_name === '') {
      return NULL;
    }
    $user = $this->entityTypeManager->getStorage('user')->load($account->id());
    if (!$user instanceof FieldableEntityInterface || !$user->hasField($field_name)) {
      return NULL;
    }
    $items = $user->get($field_name);
    if ($items->isEmpty()) {
      return NULL;
    }
    $property = $items->getFieldDefinition()->getFieldStorageDefinition()->getMainPropertyName();
    $value = $property !== NULL ? $items->first()?->get($property)->getValue() : NULL;
    return is_scalar($value) ? self::clean((string) $value) : NULL;
  }

  /**
   * Normalizes a key: trimmed, NULL when empty or absurdly long.
   */
  protected static function clean(mixed $key): ?string {
    if (!is_scalar($key)) {
      return NULL;
    }
    $key = trim((string) $key);
    return $key === '' || strlen($key) > 255 ? NULL : $key;
  }

}
