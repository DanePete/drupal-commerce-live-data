<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

use Drupal\commerce_live_data\Entity\LocationInterface;
use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;

/**
 * Lists live data locations.
 */
class LocationListBuilder extends ConfigEntityListBuilder {

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The header.
   */
  public function buildHeader(): array {
    return [
      'label' => $this->t('Name'),
      'code' => $this->t('Provider code'),
      'status' => $this->t('Status'),
      'weight' => $this->t('Weight'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The row.
   */
  public function buildRow(EntityInterface $entity): array {
    assert($entity instanceof LocationInterface);
    return [
      'label' => $entity->label(),
      'code' => $entity->getCode(),
      'status' => $entity->status() ? $this->t('Enabled') : $this->t('Disabled'),
      'weight' => $entity->getWeight(),
    ] + parent::buildRow($entity);
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function render(): array {
    $build = parent::render();
    $build['table']['#empty'] = $this->t('No locations yet. Until one is added, availability shows every location code the provider reports. When Commerce Stock Local Storage is installed, its stock locations are used instead (see the settings).');
    return $build;
  }

}
