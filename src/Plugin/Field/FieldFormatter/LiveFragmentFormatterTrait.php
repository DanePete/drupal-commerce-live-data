<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Plugin\Field\FieldFormatter;

use Drupal\commerce_live_data\ProviderKind;
use Drupal\commerce_live_data\Render\FragmentToken;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Url;

/**
 * Deferred rendering shared by the live price and availability formatters.
 *
 * The page itself only ever contains a placeholder that is the same for
 * every visitor, so it stays cacheable by the internal page cache and the
 * dynamic page cache. The per-customer content arrives in one of two ways:
 *
 * - "htmx": the placeholder is filled after the page loads, by one batched
 *   request to the fragment endpoint for every placeholder on the page.
 * - "placeholder": for signed-in visitors, a lazy builder fills it in the
 *   same response (streamed by BigPipe when installed). Anonymous visitors
 *   still get HTMX, because the internal page cache would keep the filled
 *   page for everyone regardless of max-age.
 *
 * Classes using this trait need $currentUser (AccountInterface) and
 * $configFactory (ConfigFactoryInterface) properties.
 */
trait LiveFragmentFormatterTrait {

  /**
   * Returns the settings this trait adds.
   *
   * @return array<string, mixed>
   *   The default settings.
   */
  protected static function fragmentDefaultSettings(): array {
    return [
      'strategy' => 'htmx',
      'announce' => TRUE,
    ];
  }

  /**
   * Builds the settings form elements this trait adds.
   *
   * @return array<string, mixed>
   *   The elements.
   */
  protected function fragmentSettingsForm(): array {
    return [
      'strategy' => [
        '#type' => 'radios',
        '#title' => $this->t('Loading'),
        '#options' => [
          'htmx' => $this->t('After the page loads (HTMX; works with every page cache)'),
          'placeholder' => $this->t('In the page for signed-in visitors (streamed by BigPipe when enabled); after the page loads for anonymous visitors'),
        ],
        '#default_value' => $this->getSetting('strategy'),
      ],
      'announce' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Announce to screen readers when loaded'),
        '#description' => $this->t('Recommended on product pages. Turn it off for listings, where many announcements in a row would be noise.'),
        '#default_value' => $this->getSetting('announce'),
      ],
    ];
  }

  /**
   * Returns the summary lines this trait adds.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   The summary lines.
   */
  protected function fragmentSettingsSummary(): array {
    $summary = [];
    $summary[] = $this->getSetting('strategy') === 'placeholder'
      ? $this->t('Loads in the page for signed-in visitors')
      : $this->t('Loads after the page');
    if ($this->getSetting('announce')) {
      $summary[] = $this->t('Announced to screen readers');
    }
    return $summary;
  }

  /**
   * Builds the deferred element for a token.
   *
   * @return array<string, mixed>
   *   A slot (filled by HTMX) or a lazy builder placeholder.
   */
  protected function deferredElement(FragmentToken $token): array {
    if ($this->getSetting('strategy') === 'placeholder' && $this->currentUser->isAuthenticated()) {
      return [
        '#lazy_builder' => ['commerce_live_data.lazy_builder:build', [$token->toString()]],
        '#create_placeholder' => TRUE,
        '#cache' => ['contexts' => ['user.roles:anonymous']],
      ];
    }

    $settings = $this->configFactory->get('commerce_live_data.settings');
    $timeout = min(60, max(1, (int) ($settings->get('fragments.client_timeout') ?? 10)));
    $endpoint = Url::fromRoute('commerce_live_data.fragments')->toString(TRUE);
    $is_price = $token->kind === ProviderKind::Price;
    $attributes = [
      'class' => ['commerce-live-data', 'commerce-live-data--' . $token->kind->value, 'commerce-live-data--loading'],
      'data-commerce-live-data-slot' => $token->toString(),
      'data-commerce-live-data-failed' => (string) ($is_price
        ? $this->t('Your price could not be loaded. It is checked again in your cart.')
        : $this->t('Availability could not be loaded.')),
      // HTMX reads the request timeout from the element that sends it.
      'data-hx-request' => json_encode(['timeout' => $timeout * 1000]),
      'aria-busy' => 'true',
    ];
    if ($this->getSetting('announce')) {
      $attributes['aria-live'] = 'polite';
    }
    $element = [
      '#theme' => 'commerce_live_data_slot',
      '#kind' => $token->kind->value,
      '#attributes' => $attributes,
      '#loading_text' => $is_price ? $this->t('Loading your price…') : $this->t('Checking availability…'),
      '#noscript_text' => $is_price ? $this->t('Turn on JavaScript to see your price, or add the item to your cart.') : $this->t('Turn on JavaScript to see availability.'),
      '#attached' => [
        'library' => ['commerce_live_data/fragments'],
        'drupalSettings' => [
          'commerceLiveData' => [
            'endpoint' => $endpoint->getGeneratedUrl(),
            'batchSize' => min(100, max(1, (int) ($settings->get('fragments.batch_size') ?? 50))),
          ],
        ],
      ],
      '#cache' => ['contexts' => ['user.roles:anonymous']],
    ];
    CacheableMetadata::createFromRenderArray($element)
      ->addCacheableDependency($endpoint)
      ->addCacheTags(['config:commerce_live_data.settings'])
      ->applyTo($element);
    return $element;
  }

}
