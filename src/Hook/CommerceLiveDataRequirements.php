<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Hook;

use Drupal\commerce_live_data\Entity\PriceProviderInterface;
use Drupal\commerce_live_data\LocationRepository;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\ProviderRepository;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\remote_data_cache\CircuitBreaker;
use Drupal\remote_data_cache\CircuitState;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Status report entries for Commerce Live Data.
 */
final class CommerceLiveDataRequirements {

  use StringTranslationTrait;

  /**
   * Constructs a new CommerceLiveDataRequirements.
   */
  public function __construct(
    #[Autowire(service: 'commerce_live_data.provider_repository')]
    protected ProviderRepository $providers,
    #[Autowire(service: 'remote_data_cache.circuit_breaker')]
    protected CircuitBreaker $circuitBreaker,
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'commerce_live_data.location_repository')]
    protected LocationRepository $locations,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $requirements = [];
    $status_url = Url::fromRoute('commerce_live_data.status')->toString();

    $problems = [];
    $open = [];
    $count = 0;
    foreach ([ProviderKind::Price, ProviderKind::Availability] as $kind) {
      foreach ($this->providers->getEnabledProviders($kind) as $provider) {
        $count++;
        $plugin_problems = $provider->hasValidPlugin()
          ? $provider->getPlugin()->checkConfiguration()
          : ['The provider plugin is missing.'];
        foreach ($plugin_problems as $problem) {
          $problems[] = $this->t('@kind provider %provider: @problem', [
            '@kind' => $kind->label(),
            '%provider' => (string) $provider->label(),
            '@problem' => $problem,
          ]);
        }
        $state = $this->circuitBreaker->getRecord($provider)['state'];
        if ($state !== CircuitState::Closed) {
          $open[] = $this->t('@kind provider %provider: @state', [
            '@kind' => $kind->label(),
            '%provider' => (string) $provider->label(),
            '@state' => $state->label(),
          ]);
        }
      }
    }

    if ($count === 0) {
      $requirements['commerce_live_data_providers'] = [
        'title' => $this->t('Commerce Live Data'),
        'value' => $this->t('No provider enabled'),
        'description' => $this->t('No live price or availability provider is enabled, so catalog prices are used. <a href=":url">Configure providers</a>.', [':url' => $status_url]),
        'severity' => RequirementSeverity::Info,
      ];
      return $requirements;
    }

    $requirements['commerce_live_data_configuration'] = [
      'title' => $this->t('Commerce Live Data configuration'),
      'value' => $problems === [] ? $this->t('@count provider(s) configured', ['@count' => $count]) : $this->t('Misconfigured'),
      'severity' => $problems === [] ? RequirementSeverity::OK : RequirementSeverity::Error,
    ];
    if ($problems !== []) {
      $requirements['commerce_live_data_configuration']['description'] = [
        '#theme' => 'item_list',
        '#items' => $problems,
      ];
    }

    $requirements['commerce_live_data_circuits'] = [
      'title' => $this->t('Commerce Live Data circuit breakers'),
      'value' => $open === [] ? $this->t('All closed') : $this->t('Providers are being skipped'),
      'severity' => $open === [] ? RequirementSeverity::OK : RequirementSeverity::Warning,
    ];
    if ($open !== []) {
      $requirements['commerce_live_data_circuits']['description'] = [
        'list' => ['#theme' => 'item_list', '#items' => $open],
        'link' => ['#markup' => $this->t('Customers see catalog prices while a circuit is open. See the <a href=":url">live data status page</a>.', [':url' => $status_url])],
      ];
    }

    if ($this->providers->getEnabledProviders(ProviderKind::Availability) !== [] && $this->locations->usesStockIdsAsCodes()) {
      $requirements['commerce_live_data_location_codes'] = [
        'title' => $this->t('Commerce Live Data location codes'),
        'value' => $this->t('Commerce Stock location IDs used as codes'),
        'severity' => RequirementSeverity::Warning,
        'description' => $this->t('Live availability uses Commerce Stock locations, matched to the provider by their Drupal ID, which no ERP knows: stock is then shown as unknown. Choose the field that holds each location\'s ERP code in the <a href=":url">settings</a>, or define this module\'s own locations.', [':url' => Url::fromRoute('commerce_live_data.settings')->toString()]),
      ];
    }
    $mismatches = $this->locations->getMismatches();
    if ($mismatches !== []) {
      $requirements['commerce_live_data_location_mismatch'] = [
        'title' => $this->t('Commerce Live Data location codes'),
        'value' => $this->t('Provider codes match no location'),
        'severity' => RequirementSeverity::Warning,
        'description' => $this->t('A provider reported location codes that match none of your locations, so those items show availability as unknown. See the <a href=":url">live data status page</a>.', [':url' => $status_url]),
      ];
    }
    $editable = $this->editableCustomerKeyField();
    if ($editable !== NULL) {
      $requirements['commerce_live_data_customer_key_field'] = [
        'title' => $this->t('Commerce Live Data customer key'),
        'value' => $this->t('Customers can edit their own customer key'),
        'severity' => RequirementSeverity::Warning,
        'description' => $this->t("The customer key comes from the user field %field, which is on the user account form: a customer could enter another account's number and see its prices. Remove it from the form display, or restrict who may edit it.", ['%field' => $editable]),
      ];
    }

    $leaky = $this->calculatedFormatterDisplays();
    if ($leaky !== []) {
      $requirements['commerce_live_data_formatter'] = [
        'title' => $this->t('Commerce Live Data price display'),
        'value' => $this->t('Live prices rendered into pages'),
        'severity' => RequirementSeverity::Warning,
        'description' => $this->t('These product variation displays use the "Calculated" price formatter, which renders each customer\'s live price into the page, so those pages are cached per customer and anonymous pages can show an outdated price: @displays. Use the "Live price" formatter instead.', ['@displays' => implode(', ', $leaky)]),
      ];
    }
    return $requirements;
  }

  /**
   * Returns the customer key field when it is on the user account form.
   */
  protected function editableCustomerKeyField(): ?string {
    $settings = $this->configFactory->get('commerce_live_data.settings');
    $field = (string) ($settings->get('customer_key.field') ?? '');
    if ($settings->get('customer_key.source') !== 'field' || $field === '') {
      return NULL;
    }
    $display = $this->entityTypeManager->getStorage('entity_form_display')->load('user.user.default');
    return $display instanceof EntityFormDisplayInterface && $display->getComponent($field) !== NULL ? $field : NULL;
  }

  /**
   * Lists live-priced variation displays using the calculated formatter.
   *
   * @return string[]
   *   Display IDs.
   */
  protected function calculatedFormatterDisplays(): array {
    $price_providers = array_filter($this->providers->getEnabledProviders(ProviderKind::Price), static fn ($provider): bool => $provider instanceof PriceProviderInterface);
    if ($price_providers === []) {
      return [];
    }
    $displays = $this->entityTypeManager->getStorage('entity_view_display')->loadByProperties([
      'targetEntityType' => 'commerce_product_variation',
      'status' => TRUE,
    ]);
    $found = [];
    foreach ($displays as $display) {
      if (!$display instanceof EntityViewDisplayInterface || ($display->getComponent('price')['type'] ?? NULL) !== 'commerce_price_calculated') {
        continue;
      }
      foreach ($price_providers as $provider) {
        $types = $provider->getVariationTypes();
        if ($types === [] || in_array($display->getTargetBundle(), $types, TRUE)) {
          $found[] = (string) $display->id();
          break;
        }
      }
    }
    return $found;
  }

}
