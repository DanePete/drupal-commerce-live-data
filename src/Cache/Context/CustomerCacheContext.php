<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Cache\Context;

use Drupal\commerce_live_data\CustomerKeyResolverInterface;
use Drupal\commerce_live_data\OrganizationResolver;
use Drupal\commerce_store\CurrentStoreInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Varies a render by the customer key live data is fetched for.
 *
 * Cache context ID: 'commerce_live_data_customer'.
 *
 * The value is the keyed hash of the current user's customer key, computed
 * by the same resolver that builds provider requests, so a cached fragment
 * can only ever be served to customers who would have been sent the same
 * data. Users sharing an ERP account share entries, which is correct and
 * keeps the hit rate up; this is why it is not simply the "user" context.
 */
final class CustomerCacheContext implements CacheContextInterface {

  /**
   * Constructs a new CustomerCacheContext.
   */
  public function __construct(
    protected AccountInterface $currentUser,
    protected CurrentStoreInterface $currentStore,
    protected CustomerKeyResolverInterface $customerKeys,
    protected OrganizationResolver $organizations,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getLabel(): TranslatableMarkup {
    return new TranslatableMarkup('Live data customer');
  }

  /**
   * {@inheritdoc}
   */
  public function getContext(): string {
    $key = $this->customerKeys->getCustomerKey($this->currentUser, $this->currentStore->getStore(), $this->organizations->current());
    return $this->customerKeys->hashCustomerKey($key);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata(): CacheableMetadata {
    return new CacheableMetadata();
  }

}
