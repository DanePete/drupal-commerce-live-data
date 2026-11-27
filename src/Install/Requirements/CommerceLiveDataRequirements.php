<?php

declare(strict_types=1);

namespace Drupal\commerce_live_data\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Install-time requirements for Commerce Live Data.
 */
class CommerceLiveDataRequirements implements InstallRequirementsInterface {

  /**
   * {@inheritdoc}
   *
   * The HTTP providers pin each connection to the address the SSRF guard
   * checked, which needs Guzzle's curl handler.
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  public static function getRequirements(): array {
    $requirements = [];
    if (!extension_loaded('curl')) {
      $requirements['commerce_live_data_curl'] = [
        'title' => new TranslatableMarkup('PHP curl extension'),
        'description' => new TranslatableMarkup('Commerce Live Data needs the PHP curl extension to make safe, time-limited provider calls.'),
        'severity' => RequirementSeverity::Error,
      ];
    }
    return $requirements;
  }

}
