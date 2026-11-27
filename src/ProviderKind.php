<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The two kinds of live data a provider can supply.
 *
 * Price and availability have separate plugin types and config entity types
 * because they fail differently: a wrong price is a financial error, a wrong
 * stock figure is a broken promise. Each kind keeps its own breaker, cache
 * policy and statistics.
 */
enum ProviderKind: string {

  case Price = 'price';
  case Availability = 'availability';

  /**
   * Returns the config entity type ID that stores providers of this kind.
   */
  public function entityTypeId(): string {
    return match ($this) {
      self::Price => 'commerce_live_price_provider',
      self::Availability => 'commerce_live_stock_provider',
    };
  }

  /**
   * Returns a human-readable label for this kind.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Price => new TranslatableMarkup('Price'),
      self::Availability => new TranslatableMarkup('Availability'),
    };
  }

}
