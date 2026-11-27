<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

/**
 * Why a price is being looked up.
 *
 * The purpose decides which data may be used. A display lookup may be served
 * from the cache. A transaction lookup prices a cart or order item and must
 * come from the provider at that moment: it never reads the display cache, so
 * a stale cached price can never be charged.
 */
enum LookupPurpose: string {

  case Display = 'display';
  case Transaction = 'transaction';

}
