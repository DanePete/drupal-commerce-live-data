<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Resolves the identifier providers know a customer by.
 */
interface CustomerKeyResolverInterface {

  /**
   * Returns the customer key for an account.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account. For transactions this is the order's customer, never the
   *   current user, so an administrator editing an order sees the
   *   customer's price.
   * @param \Drupal\commerce_store\Entity\StoreInterface|null $store
   *   The store, when known.
   * @param \Drupal\Core\Entity\EntityInterface|null $organization
   *   On Commerce 4, the organization the account buys for: the order's for
   *   transactions, the current one for displays.
   *
   * @return string|null
   *   The key, or NULL when the account cannot be priced live (an anonymous
   *   visitor without an anonymous key, or a user without an account number).
   */
  public function getCustomerKey(AccountInterface $account, ?StoreInterface $store = NULL, ?EntityInterface $organization = NULL): ?string;

  /**
   * Returns a keyed hash of a customer key, safe to store in cache IDs.
   *
   * @param string|null $customer_key
   *   The key, or NULL.
   *
   * @return string
   *   The hash; "none" for NULL.
   */
  public function hashCustomerKey(?string $customer_key): string;

  /**
   * Forgets keys resolved earlier in this process.
   */
  public function reset(): void;

}
