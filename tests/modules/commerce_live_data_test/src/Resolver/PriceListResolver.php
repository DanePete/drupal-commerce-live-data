<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data_test\Resolver;

use Drupal\commerce\Context;
use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_price\Resolver\PriceResolverInterface;
use Drupal\Core\State\StateInterface;

/**
 * A per-user price list, standing in for a price list module.
 *
 * Not registered by the test module: a test that wants another resolver
 * ahead of this module's registers it with a priority above 500. State
 * 'commerce_live_data_test.price_list' maps user IDs to amounts.
 */
final class PriceListResolver implements PriceResolverInterface {

  /**
   * The state key holding amounts keyed by user ID.
   */
  public const string KEY = 'commerce_live_data_test.price_list';

  /**
   * Constructs a new PriceListResolver.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function resolve(PurchasableEntityInterface $entity, $quantity, Context $context) {
    $amount = ((array) $this->state->get(self::KEY, []))[(string) $context->getCustomer()->id()] ?? NULL;
    return is_string($amount) ? new Price($amount, 'USD') : NULL;
  }

}
