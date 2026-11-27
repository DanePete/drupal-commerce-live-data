<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data_test\Controller;

use Drupal\Core\Controller\ControllerBase;

/**
 * Renders several product variations on one page, like a listing.
 */
final class ListingController extends ControllerBase {

  /**
   * Builds the listing.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function listing(string $ids): array {
    $ids = array_slice(array_filter(array_map('intval', explode(',', $ids))), 0, 100);
    $variations = $this->entityTypeManager()->getStorage('commerce_product_variation')->loadMultiple($ids);
    $view_builder = $this->entityTypeManager()->getViewBuilder('commerce_product_variation');
    $build = ['#cache' => ['contexts' => ['url.path']]];
    foreach ($variations as $id => $variation) {
      $build['variation_' . $id] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['test-variation'], 'data-variation' => (string) $id],
        'view' => $view_builder->view($variation, 'default'),
      ];
    }
    return $build;
  }

}
