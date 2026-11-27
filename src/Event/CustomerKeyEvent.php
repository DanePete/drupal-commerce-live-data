<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Event;

use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\EventDispatcher\Event;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Lets modules decide which customer key an account is priced under.
 */
final class CustomerKeyEvent extends Event {

  /**
   * Constructs a new CustomerKeyEvent.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account being priced (the order's customer for transactions).
   * @param \Drupal\commerce_store\Entity\StoreInterface|null $store
   *   The store, when known.
   * @param string|null $customerKey
   *   The key resolved from the module settings; NULL means "no key".
   * @param \Drupal\Core\Entity\EntityInterface|null $organization
   *   On Commerce 4, the organization the account buys for (the order's for
   *   carts and orders, the current one for displays); NULL on Commerce 3.
   *   Return its account number to price every buyer of a company alike.
   */
  public function __construct(
    public readonly AccountInterface $account,
    public readonly ?StoreInterface $store,
    protected ?string $customerKey,
    public readonly ?EntityInterface $organization = NULL,
  ) {}

  /**
   * Returns the customer key.
   */
  public function getCustomerKey(): ?string {
    return $this->customerKey;
  }

  /**
   * Sets the customer key; NULL prices the account like an anonymous visitor.
   */
  public function setCustomerKey(?string $customer_key): void {
    $this->customerKey = $customer_key;
  }

}
