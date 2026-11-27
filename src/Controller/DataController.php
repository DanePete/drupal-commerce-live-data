<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Controller;

use Drupal\commerce_live_data\Render\FragmentBuilder;
use Drupal\commerce_live_data\Render\FragmentToken;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\CurrentStoreInterface;
use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Serves live price and availability as JSON, for headless front ends.
 *
 * GET /commerce-live-data/data?items=12,13 returns the session customer's
 * data for those variation IDs, under the same rules as the HTML fragments:
 * the customer comes only from the request's authenticated user, every
 * variation is access checked, the response varies by the customer hash and
 * carries the data's lifetime, and anonymous responses stay out of the
 * internal page cache.
 */
final class DataController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * Constructs a new DataController.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FragmentBuilder $fragmentBuilder,
    protected AccountInterface $currentUser,
    protected CurrentStoreInterface $currentStore,
    protected KillSwitch $pageCacheKillSwitch,
    protected ConfigFactoryInterface $configFactory,
    protected EndpointFlood $flood,
  ) {}

  /**
   * Returns the data for the requested variations.
   */
  public function data(Request $request): CacheableJsonResponse {
    $cache = new CacheableMetadata();
    $cache->addCacheContexts(['url.query_args:items', 'user.permissions', 'store', 'languages:language_interface']);
    $cache->addCacheTags(['config:commerce_live_data.settings']);
    if ($this->currentUser->isAnonymous()) {
      $this->pageCacheKillSwitch->trigger();
    }

    $this->flood->register($request, $this->currentUser);
    $raw = $request->query->all()['items'] ?? '';
    $ids = $this->parseIds($raw);
    if ($raw !== implode(',', $ids)) {
      // Answered, but not cached: otherwise reordered or padded ID lists
      // would each fill a cache entry.
      $cache->setCacheMaxAge(0);
    }
    $items = [];
    if ($ids !== []) {
      $store = $this->currentStore->getStore();
      $allowed = [];
      foreach ($this->entityTypeManager->getStorage('commerce_product_variation')->loadMultiple($ids) as $variation) {
        if (!$variation instanceof ProductVariationInterface) {
          continue;
        }
        $access = $variation->access('view', $this->currentUser, TRUE);
        $cache->addCacheableDependency($access);
        if ($access->isAllowed()) {
          $allowed[] = $variation;
        }
      }
      $tokens = [];
      foreach ($allowed as $variation) {
        $id = (int) $variation->id();
        $tokens[] = [$variation, FragmentToken::price($id, FALSE, 'symbol', TRUE)];
        $tokens[] = [$variation, FragmentToken::availability($id, 'quantity', TRUE, TRUE, 0, 0)];
      }
      // One batched call per provider for the whole request.
      $this->fragmentBuilder->prefetch($tokens, $this->currentUser, $store);
      foreach ($allowed as $variation) {
        [$data, $item_cache] = $this->fragmentBuilder->data($variation, $this->currentUser, $store);
        $items[(string) $variation->id()] = $data;
        $cache = $cache->merge($item_cache);
      }
    }

    $response = new CacheableJsonResponse(['items' => (object) $items]);
    $response->addCacheableDependency($cache);
    return $response;
  }

  /**
   * Parses the requested variation IDs, capped at the fragment batch size.
   *
   * @return list<int>
   *   Unique positive IDs, in ascending order.
   */
  protected function parseIds(mixed $raw): array {
    if (!is_string($raw) || $raw === '') {
      return [];
    }
    $limit = min(FragmentController::MAX_ITEMS, max(1, (int) ($this->configFactory->get('commerce_live_data.settings')->get('fragments.batch_size') ?? 50)));
    $ids = [];
    foreach (explode(',', substr($raw, 0, 4096)) as $part) {
      $part = trim($part);
      if (ctype_digit($part) && (int) $part > 0) {
        $ids[(int) $part] = (int) $part;
        if (count($ids) >= $limit) {
          break;
        }
      }
    }
    sort($ids);
    return $ids;
  }

}
