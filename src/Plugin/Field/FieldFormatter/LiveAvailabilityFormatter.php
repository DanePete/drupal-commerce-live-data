<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Field\FieldFormatter;

use Drupal\commerce_live_data\CustomerKeyResolverInterface;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\ProviderRepository;
use Drupal\commerce_live_data\Render\FragmentToken;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\CurrentStoreInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Shows live availability per location, loaded per customer.
 *
 * Applies to the computed "Live availability" field this module adds to
 * product variations; place that field in the variation's display.
 *
 * @extends \Drupal\Core\Field\FormatterBase<\Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface>>
 */
#[FieldFormatter(
  id: 'commerce_live_data_availability',
  label: new TranslatableMarkup('Live availability by location'),
  field_types: ['string'],
)]
class LiveAvailabilityFormatter extends FormatterBase {

  use LiveFragmentFormatterTrait;

  /**
   * The computed field this formatter renders.
   */
  public const string FIELD_NAME = 'live_availability';

  /**
   * Constructs a new LiveAvailabilityFormatter.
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
    #[Autowire(service: 'commerce_live_data.provider_repository')]
    protected ProviderRepository $providers,
    protected CustomerKeyResolverInterface $customerKeys,
    protected CurrentStoreInterface $currentStore,
    protected AccountInterface $currentUser,
    protected ConfigFactoryInterface $configFactory,
  ) {
    parent::__construct($plugin_id, $plugin_definition, $field_definition, $settings, $label, $view_mode, $third_party_settings);
  }

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition): bool {
    return $field_definition->getTargetEntityTypeId() === 'commerce_product_variation' && $field_definition->getName() === self::FIELD_NAME;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default settings.
   */
  public static function defaultSettings(): array {
    return [
      'display' => 'quantity',
      'show_zero' => TRUE,
      'show_total' => FALSE,
      'low_threshold' => 0,
      'max_locations' => 0,
    ] + self::fragmentDefaultSettings() + parent::defaultSettings();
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
    $elements = [];
    $elements['display'] = [
      '#type' => 'radios',
      '#title' => $this->t('Show'),
      '#options' => [
        'quantity' => $this->t('Quantities ("12 available")'),
        'status' => $this->t('Stock status only ("In stock", "Low stock", "Out of stock")'),
      ],
      '#default_value' => $this->getSetting('display'),
    ];
    $elements['low_threshold'] = [
      '#type' => 'number',
      '#title' => $this->t('Low stock at or below'),
      '#description' => $this->t('Locations with this many or fewer are shown as low stock. 0 turns this off.'),
      '#default_value' => $this->getSetting('low_threshold'),
      '#min' => 0,
      '#max' => 999,
    ];
    $elements['show_zero'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('List locations that have none'),
      '#default_value' => $this->getSetting('show_zero'),
    ];
    $elements['show_total'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show the total across locations'),
      '#default_value' => $this->getSetting('show_total'),
    ];
    $elements['max_locations'] = [
      '#type' => 'number',
      '#title' => $this->t('Most locations listed'),
      '#description' => $this->t('0 lists them all. The total always counts every location.'),
      '#default_value' => $this->getSetting('max_locations'),
      '#min' => 0,
      '#max' => 99,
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
    $summary = [];
    $summary[] = $this->getSetting('display') === 'status' ? $this->t('Stock status per location') : $this->t('Quantity per location');
    if ((int) $this->getSetting('low_threshold') > 0) {
      $summary[] = $this->t('Low stock at @count or fewer', ['@count' => (int) $this->getSetting('low_threshold')]);
    }
    if ((int) $this->getSetting('max_locations') > 0) {
      $summary[] = $this->formatPlural((int) $this->getSetting('max_locations'), 'At most 1 location', 'At most @count locations');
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
   * @return array<int, array<int|string, mixed>>
   *   The render array.
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $variation = $items->getEntity();
    $cache = new CacheableMetadata();
    $cache->addCacheTags($this->providers->getListCacheTags(ProviderKind::Availability));
    $cache->addCacheTags(['config:commerce_live_data.settings']);
    $provider = $variation instanceof ProductVariationInterface && !$variation->isNew()
      ? $this->providers->getAvailabilityProvider($variation)
      : NULL;
    $elements = [];
    if (!$variation instanceof ProductVariationInterface || $provider === NULL) {
      $cache->applyTo($elements);
      return $elements;
    }

    $cache->addCacheContexts(['user.roles:anonymous']);
    if ($this->currentUser->isAnonymous() && $provider->variesByCustomer()) {
      $cache->addCacheContexts(['store']);
      if ($this->customerKeys->getCustomerKey($this->currentUser, $this->currentStore->getStore()) === NULL) {
        if ($this->configFactory->get('commerce_live_data.settings')->get('anonymous.price_display') === 'login') {
          $elements[0] = [
            '#theme' => 'commerce_live_data_availability',
            '#status' => 'login',
            '#rows' => [],
            '#login_link' => [
              '#type' => 'link',
              '#title' => $this->t('Log in to see availability'),
              '#url' => Url::fromRoute('user.login'),
            ],
          ];
          $cache->applyTo($elements[0]);
        }
        else {
          $cache->applyTo($elements);
        }
        return $elements;
      }
    }

    $token = FragmentToken::availability(
      (int) $variation->id(),
      (string) $this->getSetting('display'),
      (bool) $this->getSetting('show_zero'),
      (bool) $this->getSetting('show_total'),
      (int) $this->getSetting('low_threshold'),
      (int) $this->getSetting('max_locations'),
    );
    $elements[0] = $this->deferredElement($token);
    CacheableMetadata::createFromRenderArray($elements[0])->merge($cache)->applyTo($elements[0]);
    return $elements;
  }

}
