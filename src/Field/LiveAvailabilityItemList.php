<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Field;

use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;

/**
 * Computes the "Live availability" field of a product variation.
 *
 * The field exists so live availability can be placed, ordered and
 * configured in the variation's Manage display like any field, and so
 * Commerce swaps it with the other variation fields when a customer picks
 * another variation. Its value is only the SKU the provider is asked about;
 * the availability itself is never part of the entity, so serializers and
 * caches of the entity can never carry one customer's data to another.
 *
 * @extends \Drupal\Core\Field\FieldItemList<\Drupal\Core\Field\FieldItemInterface>
 */
class LiveAvailabilityItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $variation = $this->getEntity();
    if ($variation instanceof ProductVariationInterface && (string) $variation->getSku() !== '') {
      $this->list[0] = $this->createItem(0, (string) $variation->getSku());
    }
  }

}
