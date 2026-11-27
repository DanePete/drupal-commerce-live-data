<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Controller;

use Drupal\commerce_live_data\Entity\ProviderInterface;
use Drupal\commerce_live_data\LocationRepository;
use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\ProviderRepository;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Datetime\FormattedDateDiff;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\remote_data_cache\CircuitBreaker;
use Drupal\remote_data_cache\CircuitState;
use Drupal\remote_data_cache\FailureReason;
use Drupal\remote_data_cache\HealthStore;
use Drupal\remote_data_cache\Statistics;

/**
 * The live data status page: provider health, circuits and hit rates.
 *
 * Shows no customer data: statistics are counts, and failure details are
 * the log-safe messages the module writes.
 */
final class StatusController extends ControllerBase {

  /**
   * The window the statistics columns cover, in seconds.
   */
  protected const int WINDOW = 86400;

  /**
   * Constructs a new StatusController.
   */
  public function __construct(
    protected ProviderRepository $providers,
    protected CircuitBreaker $circuitBreaker,
    protected HealthStore $health,
    protected Statistics $statistics,
    protected LocationRepository $locations,
    protected DateFormatterInterface $dateFormatter,
    protected TimeInterface $time,
  ) {}

  /**
   * Builds the status page.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function overview(): array {
    $build = [
      '#attached' => ['library' => ['commerce_live_data/admin']],
      // Circuit states and counters change by the second.
      '#cache' => ['max-age' => 0],
    ];
    $build['intro'] = [
      '#markup' => '<p>' . $this->t('Counters cover the last 24 hours. "From cache" is the share of lookups answered without calling the provider, including stale answers shown while they were refreshed or while the provider failed. Fallbacks are lookups that showed or charged catalog data because the provider failed or was skipped.') . '</p>',
    ];
    $build['statistics_off'] = [
      '#access' => !$this->config('remote_data_cache.settings')->get('statistics.enabled'),
      '#markup' => '<p>' . $this->t('Statistics collection is off in the settings, so the counters stay at zero.') . '</p>',
    ];
    foreach ([ProviderKind::Price, ProviderKind::Availability] as $kind) {
      $build[$kind->value] = $this->kindSection($kind);
    }
    $build['locations'] = $this->locationMismatches();
    $build['settings'] = $this->settingsSummary();
    return $build;
  }

  /**
   * Lists location codes providers reported that match no location.
   *
   * Those items show availability as unknown rather than zero, which is safe
   * but invisible to customers and staff unless it is shown here.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function locationMismatches(): array {
    $mismatches = $this->locations->getMismatches();
    $stock_ids = $this->locations->usesStockIdsAsCodes();
    if ($mismatches === [] && !$stock_ids) {
      return [];
    }
    $providers = $this->providers->getAllProviders(ProviderKind::Availability);
    $rows = [];
    foreach ($mismatches as $provider_id => $mismatch) {
      $rows[] = [
        isset($providers[$provider_id]) ? (string) $providers[$provider_id]->label() : $provider_id,
        implode(', ', $mismatch['codes']),
        $this->timeAgo($mismatch['time']),
      ];
    }
    $known = array_keys($this->locations->getLocations());
    return [
      '#type' => 'container',
      'title' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Location codes')],
      'stock_ids' => [
        '#access' => $stock_ids,
        '#markup' => '<p>' . $this->t("Commerce Stock locations are matched by their Drupal ID, which an ERP does not know. Choose the field that holds each location's ERP code in the settings.") . '</p>',
      ],
      'intro' => [
        '#access' => $rows !== [],
        '#markup' => '<p>' . $this->t('These codes came back from a provider but match none of your locations (@known), so the items concerned show availability as unknown. Give each location the code the provider uses.', ['@known' => $known === [] ? $this->t('none defined') : implode(', ', $known)]) . '</p>',
      ],
      'table' => [
        '#access' => $rows !== [],
        '#type' => 'table',
        '#header' => [$this->t('Provider'), $this->t('Unmatched codes'), $this->t('Last seen')],
        '#rows' => $rows,
      ],
    ];
  }

  /**
   * Builds the section for one kind of provider.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function kindSection(ProviderKind $kind): array {
    $providers = $this->providers->getAllProviders($kind);
    $title = $kind === ProviderKind::Price ? $this->t('Price providers') : $this->t('Availability providers');
    $section = [
      '#type' => 'container',
      'title' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $title],
    ];
    if ($providers === []) {
      $section['empty'] = [
        '#markup' => '<p>' . $this->t('None yet. <a href=":url">Add one</a>; until then catalog data is used.', [
          ':url' => Url::fromRoute('entity.' . $kind->entityTypeId() . '.add_form')->toString(),
        ]) . '</p>',
      ];
      return $section;
    }
    $rows = [];
    $recent = [];
    $since = $this->time->getCurrentTime() - self::WINDOW;
    foreach ($providers as $provider) {
      $summary = $this->statistics->getSummary($provider->getSourceKey(), $since);
      $health = $this->health->get($provider->getSourceKey());
      $rows[] = [
        'provider' => ['data' => $this->providerCell($provider)],
        'circuit' => ['data' => $this->circuitCell($provider)],
        'success' => $this->timeAgo($health['last_success']),
        'failure' => $health['last_failure'] === NULL
          ? $this->t('Never')
          : $this->t('@ago: @reason', [
            '@ago' => $this->timeAgo($health['last_failure']),
            '@reason' => FailureReason::tryFrom((string) $health['last_reason'])?->label() ?? $this->t('Unknown'),
          ]),
        'lookups' => (string) $summary['lookups'],
        'hit_rate' => $this->hitRateCell($summary),
        'calls' => (string) $summary['calls'],
        'failures' => $this->t('@failures (@timeouts timed out)', [
          '@failures' => (string) $summary['failures'],
          '@timeouts' => (string) $summary['timeouts'],
        ]),
        'skipped' => (string) $summary['skipped'],
        'fallbacks' => (string) $summary['fallbacks'],
        'latency' => $summary['latency_p50'] === NULL
          ? $this->t('n/a')
          : $this->t('@p50 / @p95 / @max ms', [
            '@p50' => (string) $summary['latency_p50'],
            '@p95' => (string) $summary['latency_p95'],
            '@max' => (string) $summary['latency_max'],
          ]),
        'operations' => ['data' => $this->operations($provider)],
      ];
      if ($health['recent'] !== []) {
        $recent[] = $this->recentFailures($provider, $health['recent']);
      }
    }
    $section['table_wrapper'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['commerce-live-data-status__table-wrapper']],
      'table' => [
        '#type' => 'table',
        '#caption' => $this->t('@kind providers, last 24 hours', ['@kind' => $kind->label()]),
        '#header' => [
          $this->t('Provider'),
          $this->t('Circuit'),
          $this->t('Last success'),
          $this->t('Last failure'),
          $this->t('Lookups'),
          $this->t('From cache'),
          $this->t('Calls'),
          $this->t('Failed'),
          $this->t('Skipped'),
          $this->t('Fallbacks'),
          $this->t('Latency p50 / p95 / max'),
          $this->t('Operations'),
        ],
        '#rows' => $rows,
      ],
    ];
    if ($recent !== []) {
      $section['recent'] = $recent;
    }
    return $section;
  }

  /**
   * Builds the "From cache" cell: the hit rate, and how much of it was stale.
   *
   * @param array<string, int|float|null> $summary
   *   The statistics summary.
   */
  protected function hitRateCell(array $summary): TranslatableMarkup {
    if ($summary['hit_rate'] === NULL) {
      return $this->t('n/a');
    }
    $percent = round((float) $summary['hit_rate'] * 100, 1);
    if ((int) $summary['stale'] === 0) {
      return $this->t('@percent%', ['@percent' => $percent]);
    }
    return $this->t('@percent% (@stale stale)', ['@percent' => $percent, '@stale' => (string) $summary['stale']]);
  }

  /**
   * Builds the provider name cell.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function providerCell(ProviderInterface $provider): array {
    $plugin = $provider->hasValidPlugin() ? $provider->getPlugin()->label() : $this->t('missing plugin');
    return [
      'link' => $provider->toLink(NULL, 'edit-form')->toRenderable(),
      'details' => [
        '#markup' => '<br>' . $this->t('@plugin, @status', [
          '@plugin' => $plugin,
          '@status' => $provider->status() ? $this->t('enabled') : $this->t('disabled'),
        ]),
      ],
    ];
  }

  /**
   * Builds the circuit cell.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function circuitCell(ProviderInterface $provider): array {
    $record = $this->circuitBreaker->getRecord($provider);
    $state = $record['state'];
    $cell = [
      'state' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#attributes' => [
          'class' => [
            'commerce-live-data-status__state',
            'commerce-live-data-status__state--' . str_replace('_', '-', $state->value),
          ],
        ],
        '#value' => $state->label(),
      ],
    ];
    if ($state === CircuitState::Open) {
      $retry = $this->circuitBreaker->getRetryAfter($provider);
      $cell['retry'] = [
        '#markup' => '<br>' . ($retry > 0
          ? $this->t('Next probe in @interval.', ['@interval' => $this->dateFormatter->formatInterval($retry)])
          : $this->t('The next lookup probes it.')),
      ];
    }
    if ($record['failures'] > 0) {
      $cell['failures'] = [
        '#markup' => '<br>' . $this->formatPlural($record['failures'], '1 failure in a row.', '@count failures in a row.'),
      ];
    }
    return $cell;
  }

  /**
   * Builds the operations cell.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function operations(ProviderInterface $provider): array {
    $links = [];
    if ($this->currentUser()->hasPermission('administer commerce live data')) {
      $links['edit'] = ['title' => $this->t('Edit'), 'url' => $provider->toUrl('edit-form')];
      $links['test'] = ['title' => $this->t('Test lookup'), 'url' => $provider->toUrl('test-form')];
      $links['reset'] = ['title' => $this->t('Reset circuit'), 'url' => $provider->toUrl('reset-circuit-form')];
    }
    return $links === [] ? [] : ['#type' => 'operations', '#links' => $links];
  }

  /**
   * Builds the recent failures list of one provider.
   *
   * @param \Drupal\commerce_live_data\Entity\ProviderInterface $provider
   *   The provider.
   * @param list<array{time: int, reason: string, detail: string, latency_ms: int}> $recent
   *   The recent failures, newest first.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function recentFailures(ProviderInterface $provider, array $recent): array {
    $rows = [];
    foreach ($recent as $entry) {
      $rows[] = [
        $this->dateFormatter->format((int) $entry['time'], 'short'),
        FailureReason::tryFrom((string) $entry['reason'])?->label() ?? $this->t('Unknown'),
        (string) $entry['detail'],
        $this->t('@ms ms', ['@ms' => (int) $entry['latency_ms']]),
      ];
    }
    return [
      '#type' => 'details',
      '#title' => $this->t('Recent failures of %provider', ['%provider' => (string) $provider->label()]),
      '#attributes' => ['class' => ['commerce-live-data-status__recent']],
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('When'), $this->t('Reason'), $this->t('Detail'), $this->t('Time taken')],
        '#rows' => $rows,
      ],
    ];
  }

  /**
   * Builds the settings summary.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function settingsSummary(): array {
    $settings = $this->config('commerce_live_data.settings');
    $source = $this->locations->getSource() === LocationRepository::SOURCE_COMMERCE_STOCK ? $this->t('Commerce Stock locations') : $this->t('Live data locations');
    $count = count($this->locations->getLocations());
    $items = [
      $settings->get('customer_key.source') === 'field'
        ? $this->t('Customer key: the user field %field.', ['%field' => (string) $settings->get('customer_key.field')])
        : $this->t('Customer key: the user ID.'),
      (string) $settings->get('anonymous.customer_key') !== ''
        ? $this->t('Anonymous visitors are priced with the anonymous customer key.')
        : ($settings->get('anonymous.price_display') === 'login'
          ? $this->t('Anonymous visitors are asked to log in where prices vary by customer.')
          : $this->t('Anonymous visitors see catalog prices where prices vary by customer.')),
      $count === 0
        ? $this->t('Locations: @source; none defined, so every code the provider reports is shown.', ['@source' => $source])
        : $this->formatPlural($count, 'Locations: @source; 1 location.', 'Locations: @source; @count locations.', ['@source' => $source]),
    ];
    return [
      '#type' => 'container',
      'title' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Settings in effect')],
      'list' => ['#theme' => 'item_list', '#items' => $items],
      'link' => [
        '#type' => 'link',
        '#title' => $this->t('Change the settings'),
        '#url' => Url::fromRoute('commerce_live_data.settings'),
        '#access' => $this->currentUser()->hasPermission('administer commerce live data'),
      ],
    ];
  }

  /**
   * Formats a timestamp as "5 min ago", or "Never".
   */
  protected function timeAgo(?int $timestamp): string {
    if ($timestamp === NULL) {
      return (string) $this->t('Never');
    }
    $diff = $this->dateFormatter->formatTimeDiffSince($timestamp);
    // Core documents a string but returns translatable markup for most
    // intervals; FormattedDateDiff only comes back when asked for.
    return (string) $this->t('@time ago', ['@time' => $diff instanceof FormattedDateDiff ? $diff->getString() : (string) $diff]);
  }

}
