<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Entity;

use Drupal\commerce_live_data\Form\LocationForm;
use Drupal\commerce_live_data\LocationListBuilder;
use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Entity\EntityDeleteForm;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines the live data location config entity.
 */
#[ConfigEntityType(
  id: 'commerce_live_data_location',
  label: new TranslatableMarkup('Live data location'),
  label_collection: new TranslatableMarkup('Locations'),
  label_singular: new TranslatableMarkup('location'),
  label_plural: new TranslatableMarkup('locations'),
  config_prefix: 'location',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'status' => 'status',
    'weight' => 'weight',
  ],
  handlers: [
    'list_builder' => LocationListBuilder::class,
    'form' => [
      'add' => LocationForm::class,
      'edit' => LocationForm::class,
      'delete' => EntityDeleteForm::class,
    ],
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/commerce/config/live-data/locations',
    'add-form' => '/admin/commerce/config/live-data/locations/add',
    'edit-form' => '/admin/commerce/config/live-data/locations/{commerce_live_data_location}',
    'delete-form' => '/admin/commerce/config/live-data/locations/{commerce_live_data_location}/delete',
  ],
  admin_permission: 'administer commerce live data',
  label_count: [
    'singular' => '@count location',
    'plural' => '@count locations',
  ],
  config_export: [
    'id',
    'label',
    'code',
    'weight',
  ],
)]
class Location extends ConfigEntityBase implements LocationInterface {

  /**
   * The machine name.
   */
  protected ?string $id = NULL;

  /**
   * The label shown to customers.
   */
  protected ?string $label = NULL;

  /**
   * The provider's code for this location.
   */
  protected string $code = '';

  /**
   * The weight.
   */
  protected int $weight = 0;

  /**
   * {@inheritdoc}
   */
  public function id(): ?string {
    return $this->id;
  }

  /**
   * {@inheritdoc}
   */
  public function getCode(): string {
    return $this->code;
  }

  /**
   * {@inheritdoc}
   */
  public function setCode(string $code): static {
    $this->code = $code;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getWeight(): int {
    return $this->weight;
  }

  /**
   * {@inheritdoc}
   */
  public function setWeight(int $weight): static {
    $this->weight = $weight;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public static function sort(ConfigEntityInterface $a, ConfigEntityInterface $b): int {
    $a_weight = $a instanceof LocationInterface ? $a->getWeight() : 0;
    $b_weight = $b instanceof LocationInterface ? $b->getWeight() : 0;
    return [$a_weight, (string) $a->label()] <=> [$b_weight, (string) $b->label()];
  }

}
