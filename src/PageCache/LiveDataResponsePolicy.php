<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\PageCache;

use Drupal\commerce_live_data\LiveDataCache;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps anonymous pages holding live data out of the internal page cache.
 *
 * The internal page cache ignores max-age: an anonymous page it stores is
 * served until a cache tag is invalidated. A page that renders live data
 * inline (Commerce's calculated price formatter with a live provider that
 * prices anonymous visitors) would show that price for days. Such a page
 * carries this module's kind tag and a finite max-age, which is exactly what
 * this policy refuses to store. Pages using this module's formatters hold
 * only placeholders, carry neither, and stay cacheable.
 */
final class LiveDataResponsePolicy implements ResponsePolicyInterface {

  /**
   * {@inheritdoc}
   */
  public function check(Response $response, Request $request): ?string {
    if (!$response instanceof CacheableResponseInterface) {
      return NULL;
    }
    $metadata = $response->getCacheableMetadata();
    if ($metadata->getCacheMaxAge() === Cache::PERMANENT) {
      return NULL;
    }
    $live_tags = [
      LiveDataCache::kindTag(ProviderKind::Price),
      LiveDataCache::kindTag(ProviderKind::Availability),
    ];
    return array_intersect($live_tags, $metadata->getCacheTags()) !== [] ? self::DENY : NULL;
  }

}
