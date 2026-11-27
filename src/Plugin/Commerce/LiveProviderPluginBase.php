<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Commerce;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\PluginBase;

/**
 * Base class for live price and availability provider plugins.
 */
abstract class LiveProviderPluginBase extends PluginBase implements LiveProviderPluginInterface {

  /**
   * The provider config entity ID this plugin runs for.
   */
  protected string $providerId = '';

  /**
   * Constructs a new provider plugin.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->setConfiguration($configuration);
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    $definition = $this->getPluginDefinition();
    return is_array($definition) && isset($definition['label']) ? (string) $definition['label'] : $this->getPluginId();
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The configuration.
   */
  public function getConfiguration(): array {
    return $this->configuration;
  }

  /**
   * {@inheritdoc}
   *
   * A shallow union with the defaults: list settings replace the default
   * list rather than being merged into it.
   *
   * @param array<string, mixed> $configuration
   *   The configuration.
   */
  public function setConfiguration(array $configuration): void {
    $this->configuration = array_intersect_key($configuration, $this->defaultConfiguration()) + $this->defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default configuration.
   */
  public function defaultConfiguration(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, string[]>
   *   The dependencies.
   */
  public function calculateDependencies(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getBatchSize(): int {
    return 50;
  }

  /**
   * {@inheritdoc}
   */
  public function checkConfiguration(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function onDependencyRemoval(array $dependencies): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function setProviderId(string $provider_id): void {
    $this->providerId = $provider_id;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The subform state.
   *
   * @return array<string, mixed>
   *   The subform.
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The subform state.
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {}

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The subform state.
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {}

}
