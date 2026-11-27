<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data;

use Drupal\commerce_live_data\Entity\ProviderInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\remote_data_cache\CircuitBreaker;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists live price or availability providers.
 */
final class ProviderListBuilder extends ConfigEntityListBuilder {

  /**
   * The circuit breaker.
   */
  protected CircuitBreaker $circuitBreaker;

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = new static($entity_type, $container->get('entity_type.manager')->getStorage($entity_type->id()));
    $circuit_breaker = $container->get('remote_data_cache.circuit_breaker');
    assert($circuit_breaker instanceof CircuitBreaker);
    $instance->circuitBreaker = $circuit_breaker;
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The header.
   */
  public function buildHeader(): array {
    return [
      'label' => $this->t('Name'),
      'plugin' => $this->t('Provider type'),
      'covers' => $this->t('Variation types'),
      'status' => $this->t('Status'),
      'circuit' => $this->t('Circuit'),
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
    assert($entity instanceof ProviderInterface);
    $plugin_label = $entity->hasValidPlugin() ? $entity->getPlugin()->label() : $this->t('Missing plugin @id', ['@id' => (string) $entity->getPluginId()]);
    $types = $entity->getVariationTypes();
    return [
      'label' => $entity->label(),
      'plugin' => $plugin_label,
      'covers' => $types === [] ? $this->t('All') : implode(', ', $types),
      'status' => $entity->status() ? $this->t('Enabled') : $this->t('Disabled'),
      'circuit' => $this->circuitBreaker->getRecord($entity)['state']->label(),
      'weight' => $entity->getWeight(),
    ] + parent::buildRow($entity);
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, array<string, mixed>>
   *   The operations.
   */
  protected function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {
    $operations = parent::getDefaultOperations($entity, $cacheability ?? new CacheableMetadata());
    if ($entity->access('update') && $entity->hasLinkTemplate('test-form')) {
      $operations['test'] = [
        'title' => $this->t('Test lookup'),
        'weight' => 20,
        'url' => $this->ensureDestination($entity->toUrl('test-form')),
      ];
      $operations['reset_circuit'] = [
        'title' => $this->t('Reset circuit'),
        'weight' => 30,
        'url' => $this->ensureDestination($entity->toUrl('reset-circuit-form')),
      ];
    }
    return $operations;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function render(): array {
    $build = parent::render();
    $build['table']['#empty'] = $this->t('No providers yet. Until one is added and enabled, catalog data is used.');
    $build['#cache']['max-age'] = 0;
    return $build;
  }

}
