<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Entity;

use Drupal\commerce_live_data\Form\CircuitResetForm;
use Drupal\commerce_live_data\Form\ProviderForm;
use Drupal\commerce_live_data\Form\ProviderTestForm;
use Drupal\commerce_live_data\Plugin\Commerce\LiveAvailabilityProvider\LiveAvailabilityProviderInterface;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\ProviderListBuilder;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Config\Entity\ConfigEntityStorage;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Entity\EntityDeleteForm;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines the live availability provider config entity.
 */
#[ConfigEntityType(
  id: 'commerce_live_stock_provider',
  label: new TranslatableMarkup('Live availability provider'),
  label_collection: new TranslatableMarkup('Live availability providers'),
  label_singular: new TranslatableMarkup('live availability provider'),
  label_plural: new TranslatableMarkup('live availability providers'),
  config_prefix: 'availability_provider',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'status' => 'status',
    'weight' => 'weight',
  ],
  handlers: [
    'storage' => ConfigEntityStorage::class,
    'list_builder' => ProviderListBuilder::class,
    'form' => [
      'add' => ProviderForm::class,
      'edit' => ProviderForm::class,
      'delete' => EntityDeleteForm::class,
      'reset-circuit' => CircuitResetForm::class,
      'test' => ProviderTestForm::class,
    ],
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/commerce/config/live-data/availability-providers',
    'add-form' => '/admin/commerce/config/live-data/availability-providers/add',
    'edit-form' => '/admin/commerce/config/live-data/availability-providers/{commerce_live_stock_provider}',
    'delete-form' => '/admin/commerce/config/live-data/availability-providers/{commerce_live_stock_provider}/delete',
    'reset-circuit-form' => '/admin/commerce/config/live-data/availability-providers/{commerce_live_stock_provider}/reset-circuit',
    'test-form' => '/admin/commerce/config/live-data/availability-providers/{commerce_live_stock_provider}/test',
  ],
  admin_permission: 'administer commerce live data',
  label_count: [
    'singular' => '@count live availability provider',
    'plural' => '@count live availability providers',
  ],
  config_export: [
    'id',
    'label',
    'weight',
    'plugin',
    'configuration',
    'variation_types',
    'varies_by_customer',
    'ttl',
    'stale',
    'circuit',
    'enforce',
  ],
)]
class AvailabilityProvider extends ProviderBase implements AvailabilityProviderInterface {

  /**
   * Whether add to cart is refused above the live available quantity.
   */
  protected bool $enforce = FALSE;

  /**
   * Constructs a new AvailabilityProvider.
   *
   * Stock levels rarely differ by customer, so availability is shared by
   * default: one cached answer serves everyone.
   *
   * @param array<string, mixed> $values
   *   The entity values.
   * @param string $entity_type
   *   The entity type ID.
   */
  public function __construct(array $values, $entity_type) {
    $values += ['varies_by_customer' => FALSE];
    parent::__construct($values, $entity_type);
  }

  /**
   * {@inheritdoc}
   */
  public function getKind(): ProviderKind {
    return ProviderKind::Availability;
  }

  /**
   * {@inheritdoc}
   */
  public function getPlugin(): LiveAvailabilityProviderInterface {
    $plugin = parent::getPlugin();
    assert($plugin instanceof LiveAvailabilityProviderInterface);
    return $plugin;
  }

  /**
   * {@inheritdoc}
   */
  protected function getPluginManager(): PluginManagerInterface {
    $manager = \Drupal::service('plugin.manager.commerce_live_availability_provider');
    assert($manager instanceof PluginManagerInterface);
    return $manager;
  }

  /**
   * {@inheritdoc}
   *
   * An in-stock answer expires quickly so it cannot outlive a real drop to
   * zero; an out-of-stock answer may be kept longer, since showing an item
   * as unavailable a little too long costs a sale, not a broken promise.
   */
  protected function defaultTtl(): array {
    return ['positive' => 60, 'negative' => 300];
  }

  /**
   * {@inheritdoc}
   *
   * Off for availability: a stale "in stock" is the promise this module
   * exists not to break. Sites that prefer a stale figure to none can turn
   * the windows on per provider.
   */
  protected function defaultStale(): array {
    return ['while_revalidate' => 0, 'if_error' => 0];
  }

  /**
   * {@inheritdoc}
   */
  public function enforcesAvailability(): bool {
    return $this->enforce;
  }

  /**
   * {@inheritdoc}
   */
  public function setEnforcesAvailability(bool $enforce): static {
    $this->enforce = $enforce;
    return $this;
  }

}
