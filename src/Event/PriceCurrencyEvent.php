<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Event;

use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\EventDispatcher\Event;
use Drupal\Core\Session\AccountInterface;

/**
 * Lets a multi-currency store choose the currency live prices are asked in.
 *
 * Commerce prices a store in its default currency. A store that shows other
 * currencies (with a currency resolver module, by country, by the
 * customer's account) sets the currency here and names the cache contexts
 * that currency depends on, so fragments vary by it.
 */
final class PriceCurrencyEvent extends Event {

  /**
   * Cache contexts the currency depends on.
   *
   * @var string[]
   */
  protected array $cacheContexts = [];

  /**
   * Constructs a new PriceCurrencyEvent.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account being priced (the order's customer for transactions).
   * @param \Drupal\commerce_store\Entity\StoreInterface $store
   *   The store.
   * @param string $currencyCode
   *   The currency: the store's default unless a subscriber changes it.
   */
  public function __construct(
    public readonly AccountInterface $account,
    public readonly StoreInterface $store,
    protected string $currencyCode,
  ) {}

  /**
   * Returns the currency code.
   */
  public function getCurrencyCode(): string {
    return $this->currencyCode;
  }

  /**
   * Sets the currency code (ISO 4217, for example "EUR").
   */
  public function setCurrencyCode(string $currency_code): void {
    $this->currencyCode = strtoupper(trim($currency_code));
  }

  /**
   * Adds cache contexts the chosen currency depends on.
   *
   * @param string[] $contexts
   *   Cache context IDs, for example "cookies:commerce_currency".
   */
  public function addCacheContexts(array $contexts): void {
    $this->cacheContexts = array_values(array_unique(array_merge($this->cacheContexts, $contexts)));
  }

  /**
   * Returns the cache contexts added by subscribers.
   *
   * @return string[]
   *   Cache context IDs.
   */
  public function getCacheContexts(): array {
    return $this->cacheContexts;
  }

}
