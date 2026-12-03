<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Render;

use CommerceGuys\Intl\Formatter\CurrencyFormatterInterface;
use CommerceGuys\Intl\Formatter\NumberFormatterInterface;
use Drupal\commerce\Context;
use Drupal\commerce_live_data\CustomerKeyResolverInterface;
use Drupal\commerce_live_data\LiveAvailabilityManager;
use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_live_data\LocationRepository;
use Drupal\commerce_live_data\Lookup\AvailabilityLookup;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\LookupSource;
use Drupal\commerce_live_data\LookupStatus;
use Drupal\commerce_live_data\OrganizationResolver;
use Drupal\commerce_live_data\PriceCurrencyResolver;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\ProviderRepository;
use Drupal\commerce_live_data\Resolver\LivePriceResolver;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_price\Price;
use Drupal\commerce_price\Resolver\ChainPriceResolverInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Builds the per-customer price and availability fragments.
 *
 * Used by the HTMX fragment endpoint and by the placeholder lazy builder, so
 * both deliver identical markup and identical cache metadata. Every fragment
 * varies by store and, when its provider varies by customer, by the
 * 'commerce_live_data_customer' cache context; its max-age is the remaining
 * lifetime of the data it shows, and 0 when it shows a fallback.
 */
final class FragmentBuilder {

  use StringTranslationTrait;

  /**
   * Constructs a new FragmentBuilder.
   */
  public function __construct(
    protected LivePriceManager $prices,
    protected LiveAvailabilityManager $availability,
    protected ProviderRepository $providers,
    protected ChainPriceResolverInterface $chainPriceResolver,
    #[AutowireIterator(tag: 'commerce_price.price_resolver')]
    protected iterable $priceResolvers,
    protected CurrencyFormatterInterface $currencyFormatter,
    protected NumberFormatterInterface $numberFormatter,
    protected LocationRepository $locations,
    protected CustomerKeyResolverInterface $customerKeys,
    protected PriceCurrencyResolver $currencies,
    protected OrganizationResolver $organizations,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
  ) {}

  /**
   * Looks up everything several fragments need with batched provider calls.
   *
   * @param list<array{0: \Drupal\commerce_product\Entity\ProductVariationInterface, 1: \Drupal\commerce_live_data\Render\FragmentToken}> $items
   *   The variations and their tokens.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The customer.
   * @param \Drupal\commerce_store\Entity\StoreInterface|null $store
   *   The store.
   */
  public function prefetch(array $items, AccountInterface $account, ?StoreInterface $store): void {
    if ($store === NULL) {
      return;
    }
    $prices = [];
    $availability = [];
    $organization = $this->organizations->current();
    foreach ($items as [$variation, $token]) {
      if ($token->kind === ProviderKind::Price) {
        $prices[] = [$variation, '1', $account, $store, $organization];
      }
      else {
        $availability[] = [$variation, $account, $store, $organization];
      }
    }
    if ($prices !== []) {
      $this->prices->prefetch($prices, LookupPurpose::Display);
    }
    if ($availability !== []) {
      $this->availability->prefetch($availability);
    }
  }

  /**
   * Builds one fragment.
   *
   * @return array<string, mixed>
   *   A render array with complete cache metadata.
   */
  public function build(ProductVariationInterface $variation, FragmentToken $token, AccountInterface $account, ?StoreInterface $store): array {
    return $token->kind === ProviderKind::Price
      ? $this->buildPrice($variation, $token, $account, $store)
      : $this->buildAvailability($variation, $token, $account, $store);
  }

  /**
   * Returns one variation's live price and availability as plain data.
   *
   * For headless and decoupled front ends: the same lookups, rules and
   * cache metadata as the HTML fragments, without markup. Strings are plain
   * text, not HTML.
   *
   * @return array{0: array<string, mixed>, 1: \Drupal\Core\Cache\CacheableMetadata}
   *   The data and its cacheability.
   */
  public function data(ProductVariationInterface $variation, AccountInterface $account, ?StoreInterface $store): array {
    $id = (int) $variation->id();
    $price = $this->buildPrice($variation, FragmentToken::price($id, FALSE, 'symbol', TRUE), $account, $store);
    $availability = $this->buildAvailability($variation, FragmentToken::availability($id, 'quantity', TRUE, TRUE, 0, 0), $account, $store);
    $cache = CacheableMetadata::createFromRenderArray($price)->merge(CacheableMetadata::createFromRenderArray($availability));
    $text = static fn (mixed $value): ?string => $value === NULL ? NULL : (string) $value;
    $locations = [];
    foreach ($availability['#rows'] ?? [] as $row) {
      $locations[] = [
        'code' => (string) $row['code'],
        'label' => (string) $row['label'],
        'available' => $row['quantity'] === NULL ? NULL : (string) $row['quantity'],
        'state' => (string) $row['state'],
      ];
    }
    return [
      [
        'price' => [
          'status' => (string) $price['#status'],
          'formatted' => $text($price['#price'] ?? NULL),
          'notice' => $text($price['#notice'] ?? NULL),
        ] + ($price['#live_data'] ?? []),
        'availability' => [
          'status' => (string) $availability['#status'],
          'locations' => $locations,
          'total' => $availability['#live_data']['total'] ?? NULL,
          'backorderable' => $availability['#live_data']['backorderable'] ?? NULL,
          'message' => $text($availability['#message'] ?? NULL),
          'notice' => $text($availability['#notice'] ?? NULL),
        ],
      ],
      $cache,
    ];
  }

  /**
   * Whether another price resolver runs before this module's.
   */
  protected function otherResolversFirst(): bool {
    // The tagged services, in descending priority: Commerce 3's chain
    // resolver can list them, Commerce 4's cannot, and the tag works on both.
    foreach ($this->priceResolvers as $resolver) {
      return !$resolver instanceof LivePriceResolver;
    }
    return FALSE;
  }

  /**
   * Returns the machine-readable values of a price fragment.
   *
   * @return array{amount: string|null, currency_code: string|null, catalog_amount: string|null, catalog_currency_code: string|null}
   *   The shown price and the catalog price.
   */
  protected static function priceData(?Price $shown, ?Price $catalog): array {
    // Trimmed, so the same price reads the same on every database (MySQL
    // returns stored prices with six decimals, SQLite as saved).
    return [
      'amount' => $shown ? Calculator::trim($shown->getNumber()) : NULL,
      'currency_code' => $shown?->getCurrencyCode(),
      'catalog_amount' => $catalog ? Calculator::trim($catalog->getNumber()) : NULL,
      'catalog_currency_code' => $catalog?->getCurrencyCode(),
    ];
  }

  /**
   * Builds a price fragment.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildPrice(ProductVariationInterface $variation, FragmentToken $token, AccountInterface $account, ?StoreInterface $store): array {
    $cache = $this->baseCacheability($variation, ProviderKind::Price);
    $catalog = $variation->getPrice();
    $build = [
      '#theme' => 'commerce_live_data_price',
      '#status' => 'catalog',
      '#price' => $catalog ? $this->formatPrice($catalog, $token) : NULL,
      // Machine-readable values for data(); themes ignore it.
      '#live_data' => self::priceData($catalog, $catalog),
    ];
    if ($store === NULL || $this->providers->getPriceProvider($variation) === NULL) {
      $cache->applyTo($build);
      return $build;
    }

    $organization = $this->organizations->current();
    $lookup = $this->prices->lookup($variation, '1', $account, $store, LookupPurpose::Display, $organization);
    if ($this->otherResolversFirst()) {
      // A price list or other resolver ahead of this module's may price per
      // user; this fragment cannot know its cacheability (Commerce 3
      // resolvers cannot report it), so it varies by user.
      $cache->addCacheContexts(['user']);
    }
    $cache->addCacheTags($lookup->cacheTags);
    $cache->addCacheContexts($this->currencies->getCacheContexts($account, $store));
    $cache->mergeCacheMaxAge($lookup->maxAge($this->time->getCurrentTime()));
    if ($lookup->variesByCustomer) {
      $cache->addCacheContexts(['commerce_live_data_customer']);
    }

    if ($lookup->status === LookupStatus::NotApplicable) {
      // The visitor cannot be priced live (no customer key).
      if ($account->isAnonymous() && $this->anonymousDisplay() === 'login') {
        $build['#status'] = 'login';
        $build['#price'] = NULL;
        $build['#live_data'] = self::priceData(NULL, $catalog);
        $build['#login_link'] = $this->loginLink($this->t('Log in to see your price'));
      }
      $cache->applyTo($build);
      return $build;
    }

    // Show what the cart would charge: the whole resolver chain, asked as a
    // display so the live answer just looked up is reused.
    // On Commerce 4 the context carries the organization being priced, as the
    // cart's does; without it the resolver would price the user alone.
    // Commerce 3's Context takes no organization, and there is none there.
    $data = [
      'field_name' => 'price',
      LivePriceResolver::CONTEXT_PURPOSE => LookupPurpose::Display->value,
    ];
    $arguments = [$account, $store, NULL, $data];
    if ($organization !== NULL) {
      $arguments[] = $organization;
    }
    $context = new Context(...$arguments);
    $resolved = $this->chainPriceResolver->resolve($variation, '1', $context);
    $resolved = $resolved instanceof Price ? $resolved : $catalog;
    $build['#price'] = $resolved ? $this->formatPrice($resolved, $token) : NULL;
    $build['#live_data'] = self::priceData($resolved, $catalog);

    if ($lookup->status->isFailure()) {
      $build['#status'] = 'unavailable';
      $build['#notice'] = $resolved
        ? $this->t('Your price could not be checked just now, so the catalog price is shown. Your cart is priced again when you check out.')
        : $this->t('Your price could not be checked just now.');
    }
    elseif ($lookup->status === LookupStatus::Found) {
      $build['#status'] = 'live';
      if ($lookup->source === LookupSource::StaleOnError) {
        $build['#status'] = 'stale';
        $build['#notice'] = $this->t('Your price could not be refreshed just now, so your last known price is shown. Your cart is priced again when you check out.');
      }
      if (!empty($token->settings['show_catalog_price']) && $catalog && $resolved
        && $catalog->getCurrencyCode() === $resolved->getCurrencyCode()
        && Calculator::compare($catalog->getNumber(), $resolved->getNumber()) !== 0) {
        $build['#catalog_price'] = $this->formatPrice($catalog, $token);
      }
    }
    $cache->applyTo($build);
    return $build;
  }

  /**
   * Builds an availability fragment.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildAvailability(ProductVariationInterface $variation, FragmentToken $token, AccountInterface $account, ?StoreInterface $store): array {
    $cache = $this->baseCacheability($variation, ProviderKind::Availability);
    $build = [
      '#theme' => 'commerce_live_data_availability',
      '#status' => 'none',
      '#rows' => [],
    ];
    if ($store === NULL || $this->providers->getAvailabilityProvider($variation) === NULL) {
      $cache->applyTo($build);
      return $build;
    }

    $lookup = $this->availability->lookup($variation, $account, $store, LookupPurpose::Display, $this->organizations->current());
    $cache->addCacheTags($lookup->cacheTags);
    $cache->addCacheTags($this->locations->getCacheTags());
    $cache->mergeCacheMaxAge($lookup->maxAge($this->time->getCurrentTime()));
    // Location filtering can be per customer (LOCATIONS subscribers).
    if ($lookup->variesByCustomer || $this->locations->hasCustomerDependentLocations()) {
      $cache->addCacheContexts(['commerce_live_data_customer']);
    }

    if ($lookup->status === LookupStatus::NotApplicable) {
      if ($account->isAnonymous() && $this->anonymousDisplay() === 'login') {
        $build['#status'] = 'login';
        $build['#login_link'] = $this->loginLink($this->t('Log in to see availability'));
      }
      $cache->applyTo($build);
      return $build;
    }
    if ($lookup->status->isFailure()) {
      $build['#status'] = 'unavailable';
      $build['#message'] = $this->t('Availability could not be checked just now.');
      $cache->applyTo($build);
      return $build;
    }
    if ($lookup->status === LookupStatus::NotFound || $lookup->response === NULL) {
      $build['#status'] = 'unknown';
      $build['#message'] = $this->t('Availability is not known for this item.');
      $cache->applyTo($build);
      return $build;
    }

    $this->buildAvailabilityRows($build, $lookup, $token, $account, $store);
    if ($lookup->source === LookupSource::StaleOnError) {
      $build['#notice'] = $this->t('Availability could not be refreshed just now; this is the last known availability.');
    }
    $cache->applyTo($build);
    return $build;
  }

  /**
   * Fills in the per-location rows, total and backorder note.
   *
   * @param array<string, mixed> $build
   *   The render array, by reference.
   * @param \Drupal\commerce_live_data\Lookup\AvailabilityLookup $lookup
   *   The lookup, with a response.
   * @param \Drupal\commerce_live_data\Render\FragmentToken $token
   *   The fragment token.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The customer.
   * @param \Drupal\commerce_store\Entity\StoreInterface $store
   *   The store.
   */
  protected function buildAvailabilityRows(array &$build, AvailabilityLookup $lookup, FragmentToken $token, AccountInterface $account, StoreInterface $store): void {
    $response = $lookup->response;
    assert($response !== NULL);
    $locations = $this->locations->getLocationsFor($account, $this->customerKeys->getCustomerKey($account, $store, $this->organizations->current()), $store);
    if ($this->locations->allowedQuantities($response, $locations, (string) $lookup->providerId) === NULL) {
      // The provider's codes match none of the site's locations.
      $build['#status'] = 'unknown';
      $build['#message'] = $this->t('Availability is not known for this item.');
      return;
    }
    if ($locations === [] && $this->locations->getLocations() === []) {
      // No locations defined: show every code the provider reported. (A
      // customer filtered down to no location sees none.)
      $codes = array_keys($response->quantities);
      sort($codes);
      $labels = array_combine($codes, $codes);
    }
    else {
      $labels = array_map(static fn ($location): string => $location->label, $locations);
    }

    $settings = $token->settings;
    if ($settings['display'] === 'quantity' && !$account->hasPermission('view live stock quantities')) {
      // The display mode travels in the client's token; exact quantities
      // are shown only to those allowed to see them, whatever it says.
      $settings['display'] = 'status';
    }
    $low = (int) $settings['low_threshold'];
    $rows = [];
    foreach ($labels as $code => $label) {
      $quantity = $response->quantities[(string) $code] ?? '0';
      $in_stock = Calculator::compare($quantity, '0') > 0;
      if (!$in_stock && empty($settings['show_zero'])) {
        continue;
      }
      $state = !$in_stock ? 'out' : ($low > 0 && Calculator::compare($quantity, (string) $low) <= 0 ? 'low' : 'in');
      $rows[] = [
        'code' => (string) $code,
        'label' => $label,
        // Raw quantities only where they may be shown.
        'quantity' => $settings['display'] === 'quantity' ? $quantity : NULL,
        'state' => $state,
        'text' => $this->rowText($state, $quantity, (string) $settings['display']),
      ];
    }
    $max = (int) $settings['max_locations'];
    $hidden = 0;
    if ($max > 0 && count($rows) > $max) {
      $hidden = count($rows) - $max;
      $rows = array_slice($rows, 0, $max);
    }

    $total = $response->total(array_map('strval', array_keys($labels)));
    $build['#status'] = Calculator::compare($total, '0') > 0 ? 'in_stock' : 'out_of_stock';
    $build['#live_data'] = [
      'total' => $settings['display'] === 'quantity' ? $total : NULL,
      'backorderable' => $response->backorderable,
    ];
    $build['#rows'] = $rows;
    if ($hidden > 0) {
      $build['#more'] = $this->formatPlural($hidden, 'And 1 more location.', 'And @count more locations.');
    }
    if (!empty($settings['show_total'])) {
      $build['#total'] = $settings['display'] === 'quantity'
        ? $this->t('@count available in total', ['@count' => $this->formatQuantity($total)])
        : ($build['#status'] === 'in_stock' ? $this->t('In stock') : $this->t('Out of stock'));
    }
    if ($build['#status'] === 'out_of_stock') {
      $build['#message'] = $response->backorderable
        ? $this->t('Out of stock; available to backorder.')
        : $this->t('Out of stock.');
    }
  }

  /**
   * Returns the text for one location row.
   *
   * The text carries the state, so it never depends on color.
   */
  protected function rowText(string $state, string $quantity, string $display): string {
    if ($display === 'quantity') {
      return $state === 'out'
        ? (string) $this->t('Out of stock')
        : (string) $this->t('@count available', ['@count' => $this->formatQuantity($quantity)]);
    }
    return match ($state) {
      'out' => (string) $this->t('Out of stock'),
      'low' => (string) $this->t('Low stock'),
      default => (string) $this->t('In stock'),
    };
  }

  /**
   * Returns the cacheability every fragment of a kind starts with.
   */
  protected function baseCacheability(ProductVariationInterface $variation, ProviderKind $kind): CacheableMetadata {
    $cache = CacheableMetadata::createFromObject($variation);
    $cache->addCacheContexts(['store', 'user.roles:anonymous', 'user.permissions', 'languages:language_interface']);
    $cache->addCacheTags($this->providers->getListCacheTags($kind));
    $cache->addCacheTags(['config:commerce_live_data.settings']);
    return $cache;
  }

  /**
   * Formats a price with the token's settings.
   */
  protected function formatPrice(Price $price, FragmentToken $token): string {
    $options = ['currency_display' => (string) $token->settings['currency_display']];
    if (!empty($token->settings['strip_trailing_zeroes'])) {
      $options['minimum_fraction_digits'] = 0;
    }
    return $this->currencyFormatter->format($price->getNumber(), $price->getCurrencyCode(), $options);
  }

  /**
   * Formats a quantity for display.
   */
  protected function formatQuantity(string $quantity): string {
    return $this->numberFormatter->format($quantity, ['maximum_fraction_digits' => 3]);
  }

  /**
   * Returns how prices are shown to visitors without a customer key.
   *
   * @return string
   *   'catalog' or 'login'.
   */
  protected function anonymousDisplay(): string {
    return $this->configFactory->get('commerce_live_data.settings')->get('anonymous.price_display') === 'login' ? 'login' : 'catalog';
  }

  /**
   * Builds a link to the login page.
   *
   * @return array<string, mixed>
   *   The link render array.
   */
  protected function loginLink(\Stringable|string $text): array {
    return [
      '#type' => 'link',
      '#title' => $text,
      '#url' => Url::fromRoute('user.login'),
    ];
  }

}
