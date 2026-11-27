<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Field\FieldFormatter;

use CommerceGuys\Intl\Formatter\CurrencyFormatterInterface;
use Drupal\commerce_live_data\CustomerKeyResolverInterface;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\ProviderRepository;
use Drupal\commerce_live_data\Render\FragmentToken;
use Drupal\commerce_price\Plugin\Field\FieldFormatter\PriceDefaultFormatter;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\CurrentStoreInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows the customer's live price without making the page uncacheable.
 *
 * Applies to the price field of product variations. When no live price
 * provider covers the variation it behaves exactly like the default price
 * formatter, so it can be set on every variation type.
 */
#[FieldFormatter(
  id: 'commerce_live_data_price',
  label: new TranslatableMarkup('Live price (loaded per customer)'),
  field_types: ['commerce_price'],
)]
class LivePriceFormatter extends PriceDefaultFormatter {

  use LiveFragmentFormatterTrait;

  /**
   * Constructs a new LivePriceFormatter.
   *
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field definition.
   * @param array<string, mixed> $settings
   *   The formatter settings.
   * @param string $label
   *   The label display setting.
   * @param string $view_mode
   *   The view mode.
   * @param array<string, mixed> $third_party_settings
   *   Third party settings.
   * @param \CommerceGuys\Intl\Formatter\CurrencyFormatterInterface $currency_formatter
   *   The currency formatter.
   * @param \Drupal\commerce_live_data\ProviderRepository $providers
   *   The provider repository.
   * @param \Drupal\commerce_live_data\CustomerKeyResolverInterface $customerKeys
   *   The customer key resolver.
   * @param \Drupal\commerce_store\CurrentStoreInterface $currentStore
   *   The current store.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(
    $plugin_id,
    $plugin_definition,
    FieldDefinitionInterface $field_definition,
    array $settings,
    $label,
    $view_mode,
    array $third_party_settings,
    CurrencyFormatterInterface $currency_formatter,
    #[Autowire(service: 'commerce_live_data.provider_repository')]
    protected ProviderRepository $providers,
    protected CustomerKeyResolverInterface $customerKeys,
    protected CurrentStoreInterface $currentStore,
    protected AccountInterface $currentUser,
    protected ConfigFactoryInterface $configFactory,
  ) {
    parent::__construct($plugin_id, $plugin_definition, $field_definition, $settings, $label, $view_mode, $third_party_settings, $currency_formatter);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The formatter configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return static::createInstanceAutowired(
      $container,
      $plugin_id,
      $plugin_definition,
      $configuration['field_definition'],
      $configuration['settings'],
      $configuration['label'],
      $configuration['view_mode'],
      $configuration['third_party_settings'],
    );
  }

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition): bool {
    return $field_definition->getTargetEntityTypeId() === 'commerce_product_variation' && $field_definition->getName() === 'price';
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default settings.
   */
  public static function defaultSettings(): array {
    return ['show_catalog_price' => FALSE] + self::fragmentDefaultSettings() + parent::defaultSettings();
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The settings elements.
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $elements = parent::settingsForm($form, $form_state);
    $elements['show_catalog_price'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Also show the catalog price, struck through, when the customer pays a different price'),
      '#default_value' => $this->getSetting('show_catalog_price'),
    ];
    return $elements + $this->fragmentSettingsForm();
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int|string, string|\Stringable>
   *   The summary lines.
   */
  public function settingsSummary(): array {
    $summary = parent::settingsSummary();
    if ($this->getSetting('show_catalog_price')) {
      $summary[] = $this->t('Shows the catalog price when it differs');
    }
    return array_merge($summary, $this->fragmentSettingsSummary());
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $items
   *   The field items.
   * @param string $langcode
   *   The language code.
   *
   * @return array<int|string, mixed>
   *   The render array.
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $variation = $items->getEntity();
    $cache = new CacheableMetadata();
    $cache->addCacheTags($this->providers->getListCacheTags(ProviderKind::Price));
    $cache->addCacheTags(['config:commerce_live_data.settings']);
    $provider = $variation instanceof ProductVariationInterface && !$variation->isNew()
      ? $this->providers->getPriceProvider($variation)
      : NULL;
    if (!$variation instanceof ProductVariationInterface || $provider === NULL) {
      return $this->withCacheability(parent::viewElements($items, $langcode), $cache);
    }

    // Anonymous visitors who cannot be priced live are answered in the page:
    // the answer is the same for all of them, so no request is needed.
    $cache->addCacheContexts(['user.roles:anonymous']);
    if ($this->currentUser->isAnonymous() && $provider->variesByCustomer()) {
      $cache->addCacheContexts(['store']);
      if ($this->customerKeys->getCustomerKey($this->currentUser, $this->currentStore->getStore()) === NULL) {
        if ($this->configFactory->get('commerce_live_data.settings')->get('anonymous.price_display') === 'login') {
          $element = [
            '#theme' => 'commerce_live_data_price',
            '#status' => 'login',
            '#login_link' => [
              '#type' => 'link',
              '#title' => $this->t('Log in to see your price'),
              '#url' => Url::fromRoute('user.login'),
            ],
          ];
          return $this->withCacheability([$element], $cache);
        }
        return $this->withCacheability(parent::viewElements($items, $langcode), $cache);
      }
    }

    $token = FragmentToken::price((int) $variation->id(), (bool) $this->getSetting('strip_trailing_zeroes'), (string) $this->getSetting('currency_display'), (bool) $this->getSetting('show_catalog_price'));
    return $this->withCacheability([$this->deferredElement($token)], $cache);
  }

  /**
   * Adds cacheability to a list of elements, keeping it when the list is empty.
   *
   * @param array<int|string, mixed> $elements
   *   The elements.
   * @param \Drupal\Core\Cache\CacheableMetadata $cache
   *   The cacheability to add.
   *
   * @return array<int|string, mixed>
   *   The elements.
   */
  protected function withCacheability(array $elements, CacheableMetadata $cache): array {
    if ($elements === []) {
      $cache->applyTo($elements);
      return $elements;
    }
    foreach ($elements as $delta => $element) {
      if (is_array($element)) {
        CacheableMetadata::createFromRenderArray($element)->merge($cache)->applyTo($element);
        $elements[$delta] = $element;
      }
    }
    return $elements;
  }

}
