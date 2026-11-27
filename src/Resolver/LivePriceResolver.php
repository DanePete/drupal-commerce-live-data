<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Resolver;

use Drupal\commerce\Context;
use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_live_data\Lookup\PriceLookup;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\OrganizationResolver;
use Drupal\commerce_live_data\PriceCurrencyResolver;
use Drupal\commerce_price\Resolver\PriceResolverInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyInterface;

/**
 * Resolves a product variation's price from its live price provider.
 *
 * Commerce calls the resolver chain both to display prices and to price
 * cart and order items. A call is treated as a display only when the caller
 * says so: the context carries 'commerce_live_data_purpose' => 'display', or
 * (Commerce's calculated price formatter) a 'field_name' of 'price'.
 * Everything else, including Commerce's add to cart form and order refresh,
 * is a transaction and gets a fresh price from the provider, so a cached
 * display price is never charged.
 *
 * Returns NULL, so the chain falls through to Drupal's own price, when no
 * provider covers the variation, the customer cannot be priced live, the
 * provider has no price, or the provider failed (unless the "keep last"
 * policy kept the item's recent live price).
 */
final class LivePriceResolver implements PriceResolverInterface {

  /**
   * The context data key that states the lookup purpose.
   */
  public const string CONTEXT_PURPOSE = 'commerce_live_data_purpose';

  /**
   * Constructs a new LivePriceResolver.
   */
  public function __construct(
    protected LivePriceManager $prices,
    protected OrganizationResolver $organizations,
    protected PriceCurrencyResolver $currencies,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   *
   * On Commerce 4 the context is cacheable, and a resolver must add the
   * cacheability of the price it returns: the customer, the currency, the
   * provider's tags and the answer's lifetime.
   */
  public function resolve(PurchasableEntityInterface $entity, $quantity, Context $context) {
    if (!$entity instanceof ProductVariationInterface) {
      return NULL;
    }
    // Displays of other price fields (a list price, say) are not ours.
    $field_name = $context->getData('field_name');
    if ($field_name !== NULL && $field_name !== 'price') {
      return NULL;
    }
    $lookup = $this->prices->lookup($entity, (string) ($quantity ?? '1'), $context->getCustomer(), $context->getStore(), self::purpose($context), $this->organizations->fromContext($context));
    $this->addCacheability($context, $lookup, $this->currencies->getCacheContexts($context->getCustomer(), $context->getStore()));
    return $lookup->price;
  }

  /**
   * Adds a lookup's cacheability to a context that can carry it (Commerce 4).
   *
   * @param object $context
   *   The pricing context; on Commerce 3 it is not cacheable.
   * @param \Drupal\commerce_live_data\Lookup\PriceLookup $lookup
   *   The lookup.
   * @param string[] $currency_contexts
   *   The cache contexts the currency depends on.
   */
  protected function addCacheability(object $context, PriceLookup $lookup, array $currency_contexts): void {
    if (!$context instanceof RefinableCacheableDependencyInterface) {
      return;
    }
    $context->addCacheTags($lookup->cacheTags);
    $context->addCacheContexts($currency_contexts);
    if ($lookup->variesByCustomer) {
      $context->addCacheContexts(['commerce_live_data_customer']);
    }
    $context->mergeCacheMaxAge($lookup->maxAge($this->time->getCurrentTime()));
  }

  /**
   * Decides the lookup purpose from a pricing context.
   */
  public static function purpose(Context $context): LookupPurpose {
    $explicit = $context->getData(self::CONTEXT_PURPOSE);
    if ($explicit === LookupPurpose::Display->value || $explicit === LookupPurpose::Display) {
      return LookupPurpose::Display;
    }
    if ($explicit === LookupPurpose::Transaction->value || $explicit === LookupPurpose::Transaction) {
      return LookupPurpose::Transaction;
    }
    return $context->getData('field_name') === 'price' ? LookupPurpose::Display : LookupPurpose::Transaction;
  }

}
