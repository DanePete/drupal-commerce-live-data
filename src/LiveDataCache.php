<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

/**
 * Names this module's entries in the remote data cache, and their tags.
 *
 * Storage itself is the remote data component's (RemoteDataCache, in the
 * cache.remote_data_cache bin); this class only decides the cache IDs and
 * tags the Commerce consumers use, so other code can invalidate them.
 */
final class LiveDataCache {

  /**
   * Returns the cache tag for one SKU.
   *
   * Invalidate it (for example from an ERP webhook) to refresh one item's
   * cached data and every fragment that rendered it.
   */
  public static function skuTag(string $sku): string {
    return 'commerce_live_data_sku:' . substr(hash('sha256', $sku), 0, 16);
  }

  /**
   * Returns the cache tag shared by all data of a kind.
   */
  public static function kindTag(ProviderKind $kind): string {
    return 'commerce_live_data:' . $kind->value;
  }

  /**
   * Builds the cache ID for a lookup.
   *
   * Prefixed with the module name: the remote data bin is shared with any
   * other consumer of the component.
   */
  public static function cid(ProviderKind $kind, string $provider_id, string $request_key): string {
    return 'commerce_live_data:' . $kind->value . ':' . $provider_id . ':' . $request_key;
  }

}
