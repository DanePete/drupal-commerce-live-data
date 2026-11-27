<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Render;

use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\CurrentStoreInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Renders live fragments inside the page, for the "placeholder" strategy.
 *
 * Only used for signed-in visitors: their pages are never stored by the
 * internal page cache, so a placeholder is safe. BigPipe, when enabled,
 * streams it after the rest of the page; without BigPipe it is rendered
 * before the response is sent. Anonymous visitors always get HTMX slots,
 * because the internal page cache would keep a rendered placeholder for
 * every later visitor regardless of max-age.
 */
final class LazyBuilder implements TrustedCallbackInterface {

  /**
   * Constructs a new LazyBuilder.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FragmentBuilder $fragmentBuilder,
    protected AccountInterface $currentUser,
    protected CurrentStoreInterface $currentStore,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['build'];
  }

  /**
   * Builds one fragment from its token.
   *
   * @param string $token
   *   The fragment token.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function build(string $token): array {
    $parsed = FragmentToken::fromString($token);
    $variation = $parsed ? $this->entityTypeManager->getStorage('commerce_product_variation')->load($parsed->variationId) : NULL;
    $build = [];
    $cache = new CacheableMetadata();
    $cache->addCacheContexts(['user.permissions']);
    if ($parsed === NULL || !$variation instanceof ProductVariationInterface) {
      $cache->applyTo($build);
      return $build;
    }
    $access = $variation->access('view', $this->currentUser, TRUE);
    $cache->addCacheableDependency($access);
    if (!$access->isAllowed()) {
      $cache->applyTo($build);
      return $build;
    }
    $build = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['commerce-live-data', 'commerce-live-data--' . $parsed->kind->value],
        'data-commerce-live-data-rendered' => $parsed->toString(),
      ],
      'content' => $this->fragmentBuilder->build($variation, $parsed, $this->currentUser, $this->currentStore->getStore()),
      '#attached' => ['library' => ['commerce_live_data/fragment-styles']],
    ];
    $cache->applyTo($build);
    return $build;
  }

}
