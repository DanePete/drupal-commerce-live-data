<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Hook;

use Drupal\commerce_checkout\Plugin\Commerce\CheckoutFlow\CheckoutFlowInterface;
use Drupal\commerce_live_data\Checkout\CheckoutGuard;
use Drupal\commerce_live_data\CustomerKeyResolverInterface;
use Drupal\commerce_live_data\EventSubscriber\OrderPlacementSubscriber;
use Drupal\commerce_live_data\Field\LiveAvailabilityItemList;
use Drupal\commerce_live_data\LiveDataCache;
use Drupal\commerce_live_data\LivePriceManager;
use Drupal\commerce_live_data\LookupPurpose;
use Drupal\commerce_live_data\OrganizationResolver;
use Drupal\commerce_live_data\PriceCurrencyResolver;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\ProviderRepository;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\CurrentStoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations for Commerce Live Data.
 */
final class CommerceLiveDataHooks {

  use StringTranslationTrait;

  /**
   * Constructs a new CommerceLiveDataHooks.
   */
  public function __construct(
    #[Autowire(service: 'commerce_live_data.provider_repository')]
    protected ProviderRepository $providers,
    #[Autowire(service: 'commerce_live_data.customer_key_resolver')]
    protected CustomerKeyResolverInterface $customerKeys,
    #[Autowire(service: 'commerce_store.current_store')]
    protected CurrentStoreInterface $currentStore,
    #[Autowire(service: 'current_user')]
    protected AccountInterface $currentUser,
    #[Autowire(service: 'commerce_live_data.currency_resolver')]
    protected PriceCurrencyResolver $currencies,
    #[Autowire(service: 'commerce_live_data.organization_resolver')]
    protected OrganizationResolver $organizations,
    #[Autowire(service: 'commerce_live_data.price_manager')]
    protected LivePriceManager $prices,
    protected TimeInterface $time,
    protected EntityTypeBundleInfoInterface $bundleInfo,
    protected CheckoutGuard $checkoutGuard,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name !== 'help.page.commerce_live_data') {
      return NULL;
    }
    $links = [
      ':status' => Url::fromRoute('commerce_live_data.status')->toString(),
      ':price' => Url::fromRoute('entity.commerce_live_price_provider.collection')->toString(),
      ':availability' => Url::fromRoute('entity.commerce_live_stock_provider.collection')->toString(),
      ':locations' => Url::fromRoute('entity.commerce_live_data_location.collection')->toString(),
      ':settings' => Url::fromRoute('commerce_live_data.settings')->toString(),
    ];
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('Commerce Live Data shows each customer the price and per-location stock that your ERP (or another backend) holds for them, without making product pages uncacheable. Pages contain only placeholders; the customer-specific values load in one batched request after the page, or in the page itself for signed-in visitors.') . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Pricing carts and orders') . '</dt>';
    $output .= '<dd>' . $this->t('The price charged is always the one the provider returned when the item was added or the order was recalculated, never a cached display price. Prices older than a few minutes are checked with the provider again before payment and at placement. Each order item records where its price came from, and the order page shows any line that was not priced live.') . '</dd>';
    $output .= '<dt>' . $this->t('Surviving outages') . '</dt>';
    $output .= '<dd>' . $this->t('Calls have short hard timeouts. After repeated failures, or repeated slow answers, a circuit breaker skips the provider for a while. Customers then see their last known price, or the catalog price, with a notice; every price in a cart or order that is not the current answer from the provider is logged, and a provider can refuse checkout instead. On PHP-FPM and LiteSpeed, a displayed price past its lifetime can be shown once more while it is refreshed after the page is sent, so nobody waits for the provider.') . '</dd>';
    $output .= '<dt>' . $this->t('Setting up') . '</dt>';
    $output .= '<dd>' . $this->t('Add a <a href=":price">price provider</a> and an <a href=":availability">availability provider</a>, define <a href=":locations">locations</a> with the codes your provider uses (or choose the Commerce Stock field that holds them), and review the <a href=":settings">settings</a>. Then set the variation price field to the "Live price" formatter and place the "Live availability" field in the variation display.', $links) . '</dd>';
    $output .= '<dt>' . $this->t('Monitoring') . '</dt>';
    $output .= '<dd>' . $this->t('The <a href=":status">status page</a> shows each provider\'s health, circuit breaker state, hit rate and latency, and lets you test a lookup or reset a circuit.', $links) . '</dd>';
    $output .= '</dl>';
    return $output;
  }

  /**
   * Implements hook_theme().
   *
   * @return array<string, array<string, mixed>>
   *   The theme hooks.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'commerce_live_data_slot' => [
        'variables' => [
          'kind' => 'price',
          'loading_text' => '',
          'noscript_text' => '',
          'attributes' => [],
        ],
      ],
      'commerce_live_data_price' => [
        'variables' => [
          'status' => 'catalog',
          'price' => NULL,
          'catalog_price' => NULL,
          'notice' => NULL,
          'login_link' => NULL,
          'attributes' => [],
        ],
      ],
      'commerce_live_data_availability' => [
        'variables' => [
          'status' => 'none',
          'rows' => [],
          'more' => NULL,
          'total' => NULL,
          'message' => NULL,
          'notice' => NULL,
          'login_link' => NULL,
          'attributes' => [],
        ],
      ],
    ];
  }

  /**
   * Implements hook_entity_base_field_info().
   *
   * @return array<string, \Drupal\Core\Field\BaseFieldDefinition>
   *   The base fields.
   */
  #[Hook('entity_base_field_info')]
  public function entityBaseFieldInfo(EntityTypeInterface $entity_type): array {
    if ($entity_type->id() !== 'commerce_product_variation') {
      return [];
    }
    return [
      'live_availability' => BaseFieldDefinition::create('string')
        ->setLabel($this->t('Live availability'))
        ->setDescription($this->t('Per-location availability from the live availability provider, loaded for each customer.'))
        ->setComputed(TRUE)
        ->setReadOnly(TRUE)
        ->setClass(LiveAvailabilityItemList::class)
        ->setDisplayConfigurable('view', TRUE)
        ->setDisplayOptions('view', ['region' => 'hidden']),
    ];
  }

  /**
   * Implements hook_entity_display_build_alter().
   *
   * Commerce's calculated price formatter renders the resolved price into
   * the page but caches it without any customer cache context. With a live
   * provider that varies by customer, one customer's price would be served
   * to the next. This adds the contexts and the display lifetime so that
   * cannot happen. When the visitor is priced live it also adds the kind
   * tag, which keeps an anonymous page out of the internal page cache (see
   * LiveDataResponsePolicy). The status report recommends the Live price
   * formatter, which keeps pages cacheable instead.
   *
   * @param array<string, mixed> $build
   *   The renderable fields.
   * @param array<string, mixed> $context
   *   The entity, view mode and display.
   */
  #[Hook('entity_display_build_alter')]
  public function entityDisplayBuildAlter(array &$build, array $context): void {
    $entity = $context['entity'] ?? NULL;
    $display = $context['display'] ?? NULL;
    if (!$entity instanceof ProductVariationInterface || !$display instanceof EntityViewDisplayInterface || !isset($build['price'])) {
      return;
    }
    $component = $display->getComponent('price');
    if (($component['type'] ?? NULL) !== 'commerce_price_calculated') {
      return;
    }
    $cache = CacheableMetadata::createFromRenderArray($build['price']);
    $cache->addCacheTags($this->providers->getListCacheTags(ProviderKind::Price));
    $provider = $this->providers->getPriceProvider($entity);
    if ($provider !== NULL) {
      $cache->addCacheTags($provider->getCacheTags());
      $cache->addCacheContexts(['store', 'user.roles:anonymous']);
      if ($provider->variesByCustomer()) {
        $cache->addCacheContexts(['commerce_live_data_customer']);
      }
      $store = $this->currentStore->getStore();
      if ($store !== NULL) {
        $cache->addCacheContexts($this->currencies->getCacheContexts($this->currentUser, $store));
      }
      $organization = $this->organizations->current();
      // The customer context above captures this decision.
      if (!$provider->variesByCustomer() || $this->customerKeys->getCustomerKey($this->currentUser, $store, $organization) !== NULL) {
        $cache->addCacheTags([LiveDataCache::kindTag(ProviderKind::Price)]);
      }
      // The lifetime of what the formatter just showed (0 for a fallback or
      // a stale answer), not the provider's longest one.
      $max_age = $provider->getPositiveTtl();
      if ($store !== NULL) {
        $lookup = $this->prices->lookup($entity, '1', $this->currentUser, $store, LookupPurpose::Display, $organization);
        $cache->addCacheTags($lookup->cacheTags);
        $max_age = $lookup->maxAge($this->time->getCurrentTime());
      }
      $cache->setCacheMaxAge(Cache::mergeMaxAges($cache->getCacheMaxAge(), $max_age));
    }
    $cache->applyTo($build['price']);
  }

  /**
   * Implements hook_form_alter().
   *
   * Checkout steps re-price old live prices and can refuse lines that are
   * not priced live; see CheckoutGuard.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $form_id
   *   The form ID.
   */
  #[Hook('form_alter')]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    $form_object = $form_state->getFormObject();
    if ($form_object instanceof CheckoutFlowInterface && $this->providers->getEnabledProviders(ProviderKind::Price) !== []) {
      $form['#validate'][] = [CheckoutGuard::class, 'validateForm'];
      $order = $form_object->getOrder();
      $notice = $order->getState()->getId() === 'draft' ? $this->checkoutGuard->catalogPriceNotice($order) : NULL;
      if ($notice !== NULL) {
        $form['commerce_live_data_catalog_price'] = [
          '#theme' => 'status_messages',
          '#message_list' => ['warning' => [$notice]],
          '#status_headings' => ['warning' => $this->t('Warning message')],
          '#weight' => -100,
        ];
      }
    }
  }

  /**
   * Implements hook_entity_extra_field_info().
   *
   * @return array<string, array<string, array<string, array<string, mixed>>>>
   *   The extra fields.
   */
  #[Hook('entity_extra_field_info')]
  public function entityExtraFieldInfo(): array {
    $info = [];
    foreach (array_keys($this->bundleInfo->getBundleInfo('commerce_order')) as $bundle) {
      $info['commerce_order'][$bundle]['display']['commerce_live_data_prices'] = [
        'label' => $this->t('Live prices'),
        'description' => $this->t('How the order was priced: live, or not (catalog price, held or kept price), and what the placement check found.'),
        'weight' => 50,
        'visible' => TRUE,
      ];
    }
    return $info;
  }

  /**
   * Implements hook_ENTITY_TYPE_view() for commerce_order.
   *
   * @param array<string, mixed> $build
   *   The render array.
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The order.
   * @param \Drupal\Core\Entity\Display\EntityViewDisplayInterface $display
   *   The display.
   * @param string $view_mode
   *   The view mode.
   */
  #[Hook('commerce_order_view')]
  public function orderView(array &$build, EntityInterface $entity, EntityViewDisplayInterface $display, string $view_mode): void {
    if (!$entity instanceof OrderInterface || !$display->getComponent('commerce_live_data_prices')) {
      return;
    }
    $data = $entity->getData(OrderPlacementSubscriber::ORDER_DATA_KEY);
    $sources = is_array($data) && is_array($data['price_sources'] ?? NULL) ? $data['price_sources'] : NULL;
    if ($sources === NULL) {
      // Not placed yet: count the lines' own records.
      $sources = [];
      foreach ($entity->getItems() as $order_item) {
        $record = $order_item->getData(LivePriceManager::ORDER_ITEM_DATA_KEY);
        if (is_array($record) && isset($record['source'])) {
          $sources[(string) $record['source']] = ($sources[(string) $record['source']] ?? 0) + 1;
        }
      }
    }
    if (array_sum(array_map('intval', $sources)) === 0) {
      return;
    }
    $live = (int) ($sources['live'] ?? 0) + (int) ($sources['overridden'] ?? 0);
    $not_live = 0;
    foreach (OrderPlacementSubscriber::NOT_LIVE as $source) {
      $not_live += (int) ($sources[$source] ?? 0);
    }
    $items = [$this->formatPlural($live, '1 line priced live', '@count lines priced live')];
    if ($not_live > 0) {
      $items[] = $this->t('@count not priced live: @catalog on the catalog price (@failed provider failed, @not_found no price), @kept at an earlier live price, @held held at an earlier price to keep one currency', [
        '@count' => $not_live,
        '@catalog' => (int) ($sources['fallback'] ?? 0) + (int) ($sources['not_found'] ?? 0),
        '@failed' => (int) ($sources['fallback'] ?? 0),
        '@not_found' => (int) ($sources['not_found'] ?? 0),
        '@kept' => (int) ($sources['kept'] ?? 0),
        '@held' => (int) ($sources['held'] ?? 0),
      ]);
    }
    $validation = is_array($data) && is_array($data['price_validation'] ?? NULL) ? $data['price_validation'] : NULL;
    if ($validation !== NULL && ((int) ($validation['changed'] ?? 0) > 0 || (int) ($validation['unchecked'] ?? 0) > 0)) {
      $items[] = $this->t('Checked at placement: @changed price(s) had changed at the provider, @unchecked could not be checked', [
        '@changed' => (int) ($validation['changed'] ?? 0),
        '@unchecked' => (int) ($validation['unchecked'] ?? 0),
      ]);
    }
    $build['commerce_live_data_prices'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Live prices'),
      '#items' => $items,
      '#attributes' => ['class' => [$not_live > 0 ? 'commerce-live-data-order--not-live' : 'commerce-live-data-order--live']],
    ];
  }

}
