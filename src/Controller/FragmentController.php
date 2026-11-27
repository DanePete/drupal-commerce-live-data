<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Controller;

use Drupal\commerce_live_data\Render\FragmentBuilder;
use Drupal\commerce_live_data\Render\FragmentToken;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\CurrentStoreInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Serves price and availability fragments for HTMX to swap into pages.
 *
 * Product pages stay cacheable because they only contain placeholders; this
 * endpoint fills them in for the visitor asking. Rules that keep it safe:
 *
 * - The customer is always the session's user. No request parameter names a
 *   customer, so one customer can never ask for another's price.
 * - Each variation is checked for view access; inaccessible ones are left
 *   out rather than failing the whole batch.
 * - The response varies by the customer cache context, the store, the
 *   language, permissions and the requested items, and its max-age is the
 *   remaining lifetime of the data. The dynamic page cache honors that.
 * - The internal page cache ignores max-age and keys only by URL, so it is
 *   switched off for these responses.
 * - At most the configured number of fragments are served per request.
 */
final class FragmentController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * The hard cap on fragments per request.
   */
  public const int MAX_ITEMS = 100;

  /**
   * Constructs a new FragmentController.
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
   * Builds the requested fragments as out-of-band swaps.
   *
   * @return array<string, mixed>
   *   The render array; HtmxRenderer wraps it in a minimal HTML document.
   */
  public function fragments(Request $request): array {
    $cache = new CacheableMetadata();
    $cache->addCacheContexts(['url.query_args:items', 'user.permissions', 'store', 'languages:language_interface']);
    $cache->addCacheTags(['config:commerce_live_data.settings']);
    if ($this->currentUser->isAnonymous()) {
      $this->pageCacheKillSwitch->trigger();
    }

    $this->flood->register($request, $this->currentUser);
    $build = [];
    $raw = $request->query->all()['items'] ?? '';
    $tokens = $this->parseTokens($raw);
    if ($raw !== implode(',', array_keys($tokens))) {
      // Answered, but not cached: every order or repetition of the same
      // tokens would otherwise fill its own cache entry. The page script
      // always sends them sorted.
      $cache->setCacheMaxAge(0);
    }
    if ($tokens === []) {
      $cache->applyTo($build);
      return $build;
    }

    $ids = array_values(array_unique(array_map(static fn (FragmentToken $token): int => $token->variationId, $tokens)));
    $variations = $this->entityTypeManager->getStorage('commerce_product_variation')->loadMultiple($ids);
    $store = $this->currentStore->getStore();
    $allowed = [];
    foreach ($tokens as $token) {
      $variation = $variations[$token->variationId] ?? NULL;
      if (!$variation instanceof ProductVariationInterface) {
        continue;
      }
      $access = $variation->access('view', $this->currentUser, TRUE);
      $cache->addCacheableDependency($access);
      if ($access->isAllowed()) {
        $allowed[] = [$variation, $token];
      }
    }

    $this->fragmentBuilder->prefetch($allowed, $this->currentUser, $store);
    foreach ($allowed as [$variation, $token]) {
      $key = $token->toString();
      $build[$key] = [
        '#type' => 'container',
        '#attributes' => [
          'data-hx-swap-oob' => 'innerHTML:[data-commerce-live-data-slot="' . $key . '"]',
        ],
        'content' => $this->fragmentBuilder->build($variation, $token, $this->currentUser, $store),
      ];
    }
    $cache->applyTo($build);
    return $build;
  }

  /**
   * Parses the comma-separated token list, canonical tokens only.
   *
   * @return array<string, \Drupal\commerce_live_data\Render\FragmentToken>
   *   The tokens, keyed by their string form, capped in number.
   */
  protected function parseTokens(mixed $raw): array {
    if (!is_string($raw) || $raw === '') {
      return [];
    }
    $limit = min(self::MAX_ITEMS, max(1, (int) ($this->configFactory->get('commerce_live_data.settings')->get('fragments.batch_size') ?? 50)));
    $tokens = [];
    foreach (explode(',', substr($raw, 0, 4096)) as $part) {
      $token = FragmentToken::fromString(trim($part));
      if ($token !== NULL) {
        $tokens[$token->toString()] = $token;
        if (count($tokens) >= $limit) {
          break;
        }
      }
    }
    ksort($tokens, SORT_STRING);
    return $tokens;
  }

}
