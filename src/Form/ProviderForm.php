<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Form;

use Drupal\commerce_live_data\Entity\AvailabilityProviderInterface;
use Drupal\commerce_live_data\Entity\PriceProviderInterface;
use Drupal\commerce_live_data\Entity\ProviderInterface;
use Drupal\commerce_live_data\Plugin\Commerce\LiveAvailabilityProvider\LiveAvailabilityProviderManager;
use Drupal\commerce_live_data\Plugin\Commerce\LivePriceProvider\LivePriceProviderManager;
use Drupal\commerce_live_data\Plugin\Commerce\LiveProviderPluginInterface;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\SubformState;

/**
 * Adds and edits live price and availability providers.
 *
 * Changing the provider type uses a button that rebuilds the form, which
 * works without JavaScript and keeps a half-typed configuration from being
 * saved against the wrong plugin.
 */
class ProviderForm extends EntityForm {

  /**
   * Constructs a new ProviderForm.
   *
   * Services are protected, not readonly: the form can be serialized.
   */
  public function __construct(
    protected LivePriceProviderManager $priceProviderManager,
    protected LiveAvailabilityProviderManager $availabilityProviderManager,
    protected EntityTypeBundleInfoInterface $bundleInfo,
  ) {}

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
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    $provider = $this->getProvider();
    $kind = $provider->getKind();
    $definitions = $this->pluginManager()->getDefinitions();
    $plugin_id = $this->selectedPluginId($form_state);

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Name'),
      '#default_value' => $provider->label(),
      '#required' => TRUE,
      '#maxlength' => 255,
    ];
    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $provider->id(),
      '#machine_name' => ['exists' => [$this, 'exists']],
      '#disabled' => !$provider->isNew(),
    ];
    $form['status'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enabled'),
      '#description' => $this->t('A disabled provider is never called; catalog data is used instead.'),
      '#default_value' => $provider->status(),
    ];

    $options = [];
    foreach ($definitions as $id => $definition) {
      $options[$id] = (string) ($definition['label'] ?? $id);
    }
    $form['plugin_selection'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Provider type'),
    ];
    $radios = [
      '#type' => 'radios',
      '#title' => $this->t('Provider type'),
      '#title_display' => 'invisible',
      '#options' => $options,
      '#default_value' => $plugin_id,
      '#required' => TRUE,
    ];
    foreach ($definitions as $id => $definition) {
      if (!empty($definition['description'])) {
        $radios[$id] = ['#description' => $definition['description']];
      }
    }
    $form['plugin_selection']['plugin'] = $radios;
    $form['plugin_selection']['change_plugin'] = [
      '#type' => 'submit',
      '#value' => $this->t('Use this provider type'),
      '#submit' => ['::changePlugin'],
      '#limit_validation_errors' => [['plugin']],
      '#name' => 'change_plugin',
    ];

    $form['configuration'] = [
      '#type' => 'details',
      '#title' => $this->t('@type settings', ['@type' => $options[$plugin_id] ?? $plugin_id]),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];
    if ($plugin_id !== '' && isset($definitions[$plugin_id])) {
      $form['configuration'] = $this->plugin($plugin_id)->buildConfigurationForm($form['configuration'], SubformState::createForSubform($form['configuration'], $form, $form_state));
    }

    $type_options = [];
    foreach ($this->bundleInfo->getBundleInfo('commerce_product_variation') as $bundle => $info) {
      $type_options[$bundle] = (string) ($info['label'] ?? $bundle);
    }
    $form['variation_types'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Product variation types'),
      '#description' => $this->t('Leave all unchecked to cover every type. When several providers cover a variation, the one with the lowest weight is used.'),
      '#options' => $type_options,
      '#default_value' => $provider->getVariationTypes(),
    ];
    $form['varies_by_customer'] = [
      '#type' => 'checkbox',
      '#title' => $kind === ProviderKind::Price ? $this->t('Prices differ between customers') : $this->t('Availability differs between customers'),
      '#description' => $this->t("When unchecked, no customer key is sent and one cached answer serves everyone, including anonymous visitors. Only uncheck it if that is really true: otherwise one customer would see another's data."),
      '#default_value' => $provider->variesByCustomer(),
    ];

    $form['ttl'] = [
      '#type' => 'details',
      '#title' => $this->t('Caching for display'),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#description' => $kind === ProviderKind::Price
        ? $this->t('How long a displayed price is reused. Carts and orders are never priced from this cache: they always ask the provider.')
        : $this->t('Keep "in stock" short, so a cached answer cannot outlive a real drop to zero.'),
    ];
    $form['ttl']['positive'] = [
      '#type' => 'number',
      '#title' => $kind === ProviderKind::Price ? $this->t('A price was found (seconds)') : $this->t('Something is in stock (seconds)'),
      '#default_value' => $provider->getPositiveTtl(),
      '#min' => 0,
      '#max' => 86400,
      '#required' => TRUE,
    ];
    $form['ttl']['negative'] = [
      '#type' => 'number',
      '#title' => $kind === ProviderKind::Price ? $this->t('No price exists (seconds)') : $this->t('Nothing is in stock, or the item is unknown (seconds)'),
      '#default_value' => $provider->getNegativeTtl(),
      '#min' => 0,
      '#max' => 86400,
      '#required' => TRUE,
    ];

    $form['stale'] = [
      '#type' => 'details',
      '#title' => $this->t('Stale answers for display'),
      '#open' => FALSE,
      '#tree' => TRUE,
      '#description' => $kind === ProviderKind::Price
        ? $this->t('Past its lifetime, a displayed price can still be shown while it is refreshed after the page is sent (so nobody waits for the provider), or while the provider is failing, with a notice that the cart confirms it. Carts and orders never use stale prices. 0 turns each off.')
        : $this->t('Off by default: a stale "in stock" can promise stock that is gone. A stale answer is shown, never enforced: it cannot block adding to the cart. 0 turns each off.'),
    ];
    $form['stale']['while_revalidate'] = [
      '#type' => 'number',
      '#title' => $this->t('While it is refreshed (seconds past its lifetime)'),
      '#default_value' => $provider->getStaleWhileRevalidate(),
      '#min' => 0,
      '#max' => 86400,
      '#required' => TRUE,
    ];
    $form['stale']['if_error'] = [
      '#type' => 'number',
      '#title' => $this->t('While the provider fails (seconds past its lifetime)'),
      '#default_value' => $provider->getStaleIfError(),
      '#min' => 0,
      '#max' => 86400,
      '#required' => TRUE,
    ];

    $form['circuit'] = [
      '#type' => 'details',
      '#title' => $this->t('Circuit breaker'),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#description' => $this->t('After this many failed calls in a row the provider is skipped for the cooldown; then one call tests whether it recovered.'),
    ];
    $form['circuit']['threshold'] = [
      '#type' => 'number',
      '#title' => $this->t('Failures in a row before skipping'),
      '#default_value' => $provider->getCircuitThreshold(),
      '#min' => 1,
      '#max' => 100,
      '#required' => TRUE,
    ];
    $form['circuit']['cooldown'] = [
      '#type' => 'number',
      '#title' => $this->t('Cooldown (seconds)'),
      '#default_value' => $provider->getCircuitCooldown(),
      '#min' => 1,
      '#max' => 3600,
      '#required' => TRUE,
    ];
    $form['circuit']['slow_ms'] = [
      '#type' => 'number',
      '#title' => $this->t('Count calls slower than this as failures (milliseconds)'),
      '#description' => $this->t('A provider answering just under its timeout holds PHP workers like one that times out. 0 turns this off.'),
      '#default_value' => $provider->getSlowCallThreshold(),
      '#min' => 0,
      '#max' => 10000,
    ];
    $form['circuit']['budget_ms'] = [
      '#type' => 'number',
      '#title' => $this->t('Most time one lookup spends calling the provider across its batches (milliseconds)'),
      '#description' => $this->t('A large cart is priced in batches, one after another; once this much time has gone, the rest are skipped (and fall back) rather than making the customer wait for every batch.'),
      '#default_value' => $provider->getRequestBudget(),
      '#min' => 100,
      '#max' => 60000,
    ];

    if ($provider instanceof PriceProviderInterface) {
      $form['transaction'] = [
        '#type' => 'details',
        '#title' => $this->t('Carts and orders'),
        '#open' => TRUE,
        '#tree' => TRUE,
      ];
      $form['transaction']['failure_policy'] = [
        '#type' => 'radios',
        '#title' => $this->t('If the provider fails while pricing a cart or order'),
        '#options' => [
          PriceProviderInterface::POLICY_FALLBACK => $this->t('Use the catalog price'),
          PriceProviderInterface::POLICY_KEEP_LAST => $this->t("Keep the item's last live price if it is recent enough, otherwise use the catalog price"),
        ],
        '#description' => $this->t('Either way the order item records it, the event is logged, and orders placed this way are flagged.'),
        '#default_value' => $provider->getTransactionFailurePolicy(),
      ];
      $form['transaction']['keep_last_max_age'] = [
        '#type' => 'number',
        '#title' => $this->t('Oldest live price to keep (seconds)'),
        '#default_value' => $provider->getKeepLastMaxAge(),
        '#min' => 0,
        '#max' => 604800,
        '#states' => [
          'visible' => [':input[name="transaction[failure_policy]"]' => ['value' => PriceProviderInterface::POLICY_KEEP_LAST]],
        ],
      ];
      $form['transaction']['reuse_window'] = [
        '#type' => 'number',
        '#title' => $this->t('Reuse a fresh price within one request for (seconds)'),
        '#description' => $this->t('Commerce prices an item several times while adding it to the cart. Within this window, in the same PHP process only, the first fresh answer is reused instead of calling again.'),
        '#default_value' => $provider->getTransactionReuseWindow(),
        '#min' => 0,
        '#max' => 60,
      ];
      $form['transaction']['placement_max_age'] = [
        '#type' => 'number',
        '#title' => $this->t('Check prices older than this again before payment and at placement (seconds)'),
        '#description' => $this->t('Checkout locks the order for payment, and a locked order is not repriced. Each checkout step reprices lines older than this (the customer sees any change before paying), and placement asks the provider again and flags the order if a price changed or could not be checked. 0 checks every time.'),
        '#default_value' => $provider->getPlacementMaxAge(),
        '#min' => 0,
        '#max' => 86400,
      ];
      $form['transaction']['block_checkout'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Refuse checkout while a line is on the catalog price'),
        '#description' => $this->t('A line on the catalog price (the provider failed or had no price) stops checkout with "could not be confirmed, try again shortly" instead of being sold at that price. Off: such orders are placed, logged and flagged on the order page.'),
        '#default_value' => $provider->blocksCheckoutWhenNotLive(),
      ];
      $form['answers'] = [
        '#type' => 'details',
        '#title' => $this->t('Price answers'),
        '#open' => FALSE,
        '#tree' => TRUE,
      ];
      $form['answers']['allow_zero'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('A zero price is a real price'),
        '#description' => $this->t('Off: a zero is read as "no price" (many ERPs answer 0 for "call for price"), logged, and the item gets the catalog price. On: items priced 0 are sold free, and every such charge is logged.'),
        '#default_value' => $provider->allowsZeroPrice(),
      ];
      $form['answers']['round'] = [
        '#type' => 'checkbox',
        '#title' => $this->t("Round prices to the currency's precision"),
        '#description' => $this->t('So a line total is always the shown unit price times the quantity.'),
        '#default_value' => $provider->roundsPrices(),
      ];
    }
    if ($provider instanceof AvailabilityProviderInterface) {
      $form['enforce'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Refuse quantities above what is available'),
        '#description' => $this->t("Uses Commerce's availability check when adding to the cart. A provider failure never blocks a purchase, and backorderable items are never blocked. Note that Commerce removes unavailable items from carts when it recalculates them."),
        '#default_value' => $provider->enforcesAvailability(),
      ];
    }

    $form['weight'] = [
      '#type' => 'number',
      '#title' => $this->t('Weight'),
      '#default_value' => $provider->getWeight(),
      '#description' => $this->t('Providers with lower weights are tried first.'),
    ];
    return $form;
  }

  /**
   * Switches the form to the selected plugin.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function changePlugin(array &$form, FormStateInterface $form_state): void {
    $selected = (string) $form_state->getValue('plugin');
    if ($this->pluginManager()->hasDefinition($selected)) {
      $form_state->set('plugin_id', $selected);
    }
    $form_state->setRebuild();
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
    // The form-level validator runs for every button, #limit_validation_errors
    // or not; switching the type validates nothing but the radio itself.
    if (($form_state->getTriggeringElement()['#name'] ?? NULL) === 'change_plugin') {
      return;
    }
    parent::validateForm($form, $form_state);
    $plugin_id = $this->selectedPluginId($form_state);
    if ((string) $form_state->getValue('plugin') !== $plugin_id) {
      $form_state->setErrorByName('plugin', $this->t('Press "Use this provider type" to switch the provider type before saving.'));
      return;
    }
    if (isset($form['configuration'])) {
      $this->plugin($plugin_id)->validateConfigurationForm($form['configuration'], SubformState::createForSubform($form['configuration'], $form, $form_state));
    }
    $ttl = (array) $form_state->getValue('ttl');
    foreach (['positive', 'negative'] as $key) {
      if (!is_numeric($ttl[$key] ?? NULL)) {
        $form_state->setErrorByName('ttl][' . $key, $this->t('Enter a number of seconds.'));
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $plugin_id = $this->selectedPluginId($form_state);
    $plugin = $this->plugin($plugin_id);
    $plugin->submitConfigurationForm($form['configuration'], SubformState::createForSubform($form['configuration'], $form, $form_state));
    $form_state->set('plugin_configuration', $plugin->getConfiguration());
    parent::submitForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * Values are set through the entity's typed setters rather than copied
   * raw, so the stored config always matches its schema.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The provider.
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function copyFormValuesToEntity(EntityInterface $entity, array $form, FormStateInterface $form_state): void {
    assert($entity instanceof ProviderInterface);
    $values = $form_state->getValues();
    $entity->set('label', trim((string) $values['label']));
    if ($entity->isNew()) {
      $entity->set('id', (string) $values['id']);
    }
    $entity->setStatus((bool) $values['status']);
    $plugin_id = $this->selectedPluginId($form_state);
    if ($entity->getPluginId() !== $plugin_id) {
      $entity->setPluginId($plugin_id);
    }
    $configuration = $form_state->get('plugin_configuration');
    if (is_array($configuration)) {
      $entity->setPluginConfiguration($configuration);
    }
    $entity->setVariationTypes(array_keys(array_filter((array) ($values['variation_types'] ?? []))));
    $entity->setVariesByCustomer((bool) $values['varies_by_customer']);
    $ttl = (array) $values['ttl'];
    $entity->setCacheLifetimes((int) $ttl['positive'], (int) $ttl['negative']);
    $stale = (array) ($values['stale'] ?? []);
    $entity->setStaleWindows((int) ($stale['while_revalidate'] ?? $entity->getStaleWhileRevalidate()), (int) ($stale['if_error'] ?? $entity->getStaleIfError()));
    $circuit = (array) $values['circuit'];
    $entity->setCircuitPolicy((int) $circuit['threshold'], (int) $circuit['cooldown']);
    $entity->setCallLimits((int) ($circuit['slow_ms'] ?? $entity->getSlowCallThreshold()), (int) ($circuit['budget_ms'] ?? $entity->getRequestBudget()));
    $entity->setWeight((int) ($values['weight'] ?? 0));
    if ($entity instanceof PriceProviderInterface) {
      $transaction = (array) $values['transaction'];
      $entity->setTransactionPolicy((string) $transaction['failure_policy'], (int) $transaction['keep_last_max_age'], (int) $transaction['reuse_window']);
      $entity->setPlacementMaxAge((int) ($transaction['placement_max_age'] ?? $entity->getPlacementMaxAge()));
      $entity->setBlocksCheckoutWhenNotLive((bool) ($transaction['block_checkout'] ?? FALSE));
      $answers = (array) ($values['answers'] ?? []);
      $entity->setAllowZeroPrice((bool) ($answers['allow_zero'] ?? FALSE));
      $entity->setRoundPrices((bool) ($answers['round'] ?? TRUE));
    }
    if ($entity instanceof AvailabilityProviderInterface) {
      $entity->setEnforcesAvailability((bool) $values['enforce']);
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->t('Saved the %label provider.', ['%label' => (string) $this->entity->label()]));
    $form_state->setRedirectUrl($this->entity->toUrl('collection'));
    return $result;
  }

  /**
   * Checks whether a machine name is taken.
   */
  public function exists(string $id): bool {
    return $this->entityTypeManager->getStorage($this->entity->getEntityTypeId())->load($id) !== NULL;
  }

  /**
   * Returns the provider being edited.
   */
  protected function getProvider(): ProviderInterface {
    assert($this->entity instanceof ProviderInterface);
    return $this->entity;
  }

  /**
   * Returns the plugin manager for the provider's kind.
   */
  protected function pluginManager(): PluginManagerInterface {
    return $this->getProvider()->getKind() === ProviderKind::Price ? $this->priceProviderManager : $this->availabilityProviderManager;
  }

  /**
   * Returns the plugin the form is currently configuring.
   */
  protected function selectedPluginId(FormStateInterface $form_state): string {
    $plugin_id = $form_state->get('plugin_id');
    if (!is_string($plugin_id) || !$this->pluginManager()->hasDefinition($plugin_id)) {
      $plugin_id = (string) $this->getProvider()->getPluginId();
      if (!$this->pluginManager()->hasDefinition($plugin_id)) {
        $definitions = $this->pluginManager()->getDefinitions();
        $plugin_id = isset($definitions['http_json']) ? 'http_json' : (string) array_key_first($definitions);
      }
      $form_state->set('plugin_id', $plugin_id);
    }
    return $plugin_id;
  }

  /**
   * Returns a plugin instance for the form, configured when it is saved one.
   */
  protected function plugin(string $plugin_id): LiveProviderPluginInterface {
    $provider = $this->getProvider();
    if ($provider->getPluginId() === $plugin_id && $provider->hasValidPlugin()) {
      return $provider->getPlugin();
    }
    $plugin = $this->pluginManager()->createInstance($plugin_id, []);
    assert($plugin instanceof LiveProviderPluginInterface);
    return $plugin;
  }

}
