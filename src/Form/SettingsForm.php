<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Form;

use Drupal\commerce_live_data\LocationRepository;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\ConfigTarget;
use Drupal\Core\Form\FormStateInterface;

/**
 * Module-wide settings: customer keys, anonymous visitors, locations, limits.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * The settings config name.
   */
  protected const string CONFIG = 'commerce_live_data.settings';

  /**
   * Field types a customer key or location code can be read from.
   */
  protected const array KEY_FIELD_TYPES = ['string', 'integer', 'list_string', 'list_integer'];

  /**
   * Constructs a new SettingsForm.
   *
   * Services are protected, not readonly: the form can be serialized.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'commerce_live_data_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return string[]
   *   The config names.
   */
  protected function getEditableConfigNames(): array {
    return [self::CONFIG, 'remote_data_cache.settings'];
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
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['customer_key'] = [
      '#type' => 'details',
      '#title' => $this->t('Customer key'),
      '#open' => TRUE,
      '#description' => $this->t('Providers are told which customer is asking by a customer key: an account number, price group or similar. Users with the same key share cached prices, which keeps the hit rate high.'),
    ];
    $form['customer_key']['source'] = [
      '#type' => 'radios',
      '#title' => $this->t('Customer key source'),
      '#options' => [
        'uid' => $this->t('The user ID'),
        'field' => $this->t('A field on the user account'),
      ],
      '#config_target' => self::CONFIG . ':customer_key.source',
    ];
    $form['customer_key']['field'] = [
      '#type' => 'select',
      '#title' => $this->t('User field'),
      '#description' => $this->t("Users with this field empty are treated like anonymous visitors. Keep the field off the user account form, or customers could type in another account's key and see its prices. Modules can choose the key another way with the CUSTOMER_KEY event."),
      '#options' => $this->fieldOptions('user', 'user'),
      '#empty_option' => $this->t('- Select a field -'),
      '#config_target' => self::CONFIG . ':customer_key.field',
      '#states' => [
        'visible' => [':input[name="source"]' => ['value' => 'field']],
      ],
    ];

    $form['anonymous'] = [
      '#type' => 'details',
      '#title' => $this->t('Anonymous visitors'),
      '#open' => TRUE,
    ];
    $form['anonymous']['anonymous_customer_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Customer key for anonymous visitors'),
      '#description' => $this->t('A guest or default price group the provider knows. Leave empty to never send anonymous visitors to providers that vary by customer.'),
      '#maxlength' => 255,
      '#config_target' => self::CONFIG . ':anonymous.customer_key',
    ];
    $form['anonymous']['price_display'] = [
      '#type' => 'radios',
      '#title' => $this->t('Without a customer key, anonymous visitors see'),
      '#options' => [
        'catalog' => $this->t("The catalog price (Drupal's own price)"),
        'login' => $this->t('A link to log in instead of a price or availability'),
      ],
      '#config_target' => self::CONFIG . ':anonymous.price_display',
    ];

    $stock_available = $this->entityTypeManager->hasDefinition('commerce_stock_location');
    $form['locations'] = [
      '#type' => 'details',
      '#title' => $this->t('Locations'),
      '#open' => TRUE,
    ];
    $form['locations']['location_source'] = [
      '#type' => 'radios',
      '#title' => $this->t('Location source'),
      '#options' => [
        LocationRepository::SOURCE_AUTO => $this->t("Commerce Stock locations when Commerce Stock Local Storage is installed, otherwise this module's locations"),
        LocationRepository::SOURCE_COMMERCE_STOCK => $this->t('Commerce Stock locations'),
        LocationRepository::SOURCE_CONFIG => $this->t("This module's locations"),
      ],
      '#description' => $stock_available
        ? $this->t('Commerce Stock Local Storage is installed.')
        : $this->t("Commerce Stock Local Storage is not installed, so this module's locations are used."),
      '#config_target' => self::CONFIG . ':locations.source',
    ];
    if ($stock_available) {
      $form['locations']['stock_code_field'] = [
        '#type' => 'select',
        '#title' => $this->t('Stock location field holding the provider code'),
        '#description' => $this->t('Leave empty to use the stock location ID as the code.'),
        '#options' => $this->stockLocationFieldOptions(),
        '#empty_option' => $this->t('- The stock location ID -'),
        '#config_target' => self::CONFIG . ':locations.stock_code_field',
      ];
    }

    $form['limits'] = [
      '#type' => 'details',
      '#title' => $this->t('Fragments, statistics and logging'),
      '#open' => FALSE,
    ];
    $form['limits']['batch_size'] = [
      '#type' => 'number',
      '#title' => $this->t('Fragments per request'),
      '#description' => $this->t('How many prices and availability lists a page loads in one request. Listings with more placeholders send several requests.'),
      '#min' => 1,
      '#max' => 100,
      '#config_target' => self::integerTarget('fragments.batch_size'),
    ];
    $form['limits']['client_timeout'] = [
      '#type' => 'number',
      '#title' => $this->t('Browser timeout, in seconds'),
      '#description' => $this->t('After this long the browser stops waiting and shows that the price could not be loaded.'),
      '#min' => 1,
      '#max' => 60,
      '#config_target' => self::integerTarget('fragments.client_timeout'),
    ];
    $form['limits']['flood_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Requests per visitor per minute'),
      '#description' => $this->t('How many fragment and JSON requests one visitor may make per minute: per user when signed in, per IP address otherwise. A product page makes one; 0 turns the limit off.'),
      '#min' => 0,
      '#max' => 100000,
      '#config_target' => self::integerTarget('fragments.flood_limit'),
    ];
    $form['limits']['statistics_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Collect statistics'),
      '#description' => $this->t('Hourly counters for the status page, kept by Remote Data Cache. Costs one merge on one row per provider and hour at the end of each request that used a provider (a select and a write); on very busy sites that row is written by every worker, so turn this off if it shows up as contention.'),
      '#config_target' => 'remote_data_cache.settings:statistics.enabled',
    ];
    $form['limits']['retention_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Days of statistics kept'),
      '#min' => 1,
      '#max' => 90,
      '#config_target' => new ConfigTarget(
        'remote_data_cache.settings',
        'statistics.retention_days',
        toConfig: [static::class, 'toInteger'],
      ),
    ];
    $form['limits']['fallback_interval'] = [
      '#type' => 'number',
      '#title' => $this->t('Seconds between fallback log entries'),
      '#description' => $this->t('During an outage every page view falls back. Each provider logs at most one entry per this many seconds for displayed prices and availability; every fallback is still counted. Fallbacks while pricing carts and orders are always logged. 0 logs every one.'),
      '#min' => 0,
      '#max' => 3600,
      '#config_target' => self::integerTarget('logging.fallback_interval'),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getValue('source') === 'field' && (string) $form_state->getValue('field') === '') {
      $form_state->setErrorByName('field', $this->t('Select the user field that holds the customer key.'));
    }
    parent::validateForm($form, $form_state);
  }

  /**
   * Returns a config target that stores a number field as an integer.
   */
  protected static function integerTarget(string $property_path): ConfigTarget {
    return new ConfigTarget(self::CONFIG, $property_path, toConfig: [static::class, 'toInteger']);
  }

  /**
   * Casts a submitted number to an integer for the config.
   */
  public static function toInteger(mixed $value): int {
    return (int) $value;
  }

  /**
   * Lists fields of an entity bundle that can hold a key.
   *
   * @return array<string, string>
   *   Field labels keyed by field name.
   */
  protected function fieldOptions(string $entity_type_id, string $bundle): array {
    $options = [];
    foreach ($this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle) as $name => $definition) {
      if (in_array($definition->getType(), self::KEY_FIELD_TYPES, TRUE) && !$definition->isComputed()) {
        $options[$name] = $definition->getLabel() . ' (' . $name . ')';
      }
    }
    asort($options);
    return $options;
  }

  /**
   * Lists fields on any stock location type that can hold a code.
   *
   * @return array<string, string>
   *   Field labels keyed by field name.
   */
  protected function stockLocationFieldOptions(): array {
    $options = [];
    $types = $this->entityTypeManager->getStorage('commerce_stock_location_type')->loadMultiple();
    foreach (array_keys($types) as $bundle) {
      $options += $this->fieldOptions('commerce_stock_location', (string) $bundle);
    }
    unset($options['name']);
    return $options;
  }

}
