<?php

declare(strict_types=1);

namespace Drupal\remote_data_cache\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\remote_data_cache\RemoteDataFetcher;

/**
 * Status report entries for Remote Data Cache.
 */
final class RemoteDataCacheRequirements {

  use StringTranslationTrait;

  /**
   * Implements hook_runtime_requirements().
   *
   * Stale-while-revalidate needs a PHP server that can send the response
   * before the refresh runs. Elsewhere (mod_php, some CGI setups) an expired
   * value is fetched while the visitor waits, which nobody would guess from
   * the cache settings alone.
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    if (RemoteDataFetcher::canRefreshAfterResponse()) {
      return [];
    }
    $consequence = $this->t('Stale-while-revalidate is off: an expired value is fetched again during the request, and served stale only if the remote system fails.');
    $cause = Settings::get('remote_data_cache_refresh_after_response') === FALSE
      ? $this->t('It is turned off by %setting in settings.php.', ['%setting' => "\$settings['remote_data_cache_refresh_after_response']"])
      : $this->t('This server runs PHP as %sapi, which cannot finish a response before running more code. PHP-FPM and LiteSpeed refresh after the response.', ['%sapi' => PHP_SAPI]);
    return [
      'remote_data_cache_refresh' => [
        'title' => $this->t('Remote Data Cache refreshes'),
        'value' => $this->t('Refreshed while the visitor waits'),
        'severity' => RequirementSeverity::Info,
        'description' => ['#markup' => $consequence . ' ' . $cause],
      ],
    ];
  }

}
