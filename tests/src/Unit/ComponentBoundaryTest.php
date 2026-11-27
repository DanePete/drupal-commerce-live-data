<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_live_data\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Keeps the remote data component ready to move into its own project.
 *
 * Nothing in the remote_data_cache submodule may know about Commerce or
 * about this module, and its services must keep the names the future
 * remote_data_cache project will use.
 */
#[Group('commerce_live_data')]
final class ComponentBoundaryTest extends UnitTestCase {

  /**
   * The component's source directory.
   */
  protected const string COMPONENT = __DIR__ . '/../../../modules/remote_data_cache/src';

  /**
   * Tests that the component references only itself, core and libraries.
   *
   * The submodule's info file declares no dependencies; this keeps its code
   * honest about that.
   */
  public function testNoCommerceReferences(): void {
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::COMPONENT, \FilesystemIterator::SKIP_DOTS));
    $checked = 0;
    foreach ($files as $file) {
      if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
        continue;
      }
      $code = (string) file_get_contents($file->getPathname());
      preg_match_all('/Drupal\\\\(\w+)\\\\(\w+)?/', $code, $matches, PREG_SET_ORDER);
      foreach ($matches as $match) {
        $extension = $match[1];
        $this->assertContains($extension, ['Core', 'Component', 'remote_data_cache'], sprintf('%s depends on the %s extension.', $file->getFilename(), $extension));
      }
      $this->assertStringNotContainsString('commerce', strtolower($code), $file->getFilename() . ' mentions Commerce.');
      $checked++;
    }
    $this->assertGreaterThan(15, $checked);
  }

  /**
   * Tests that the component's services carry the future project's names.
   */
  public function testServiceNames(): void {
    $services = Yaml::decode((string) file_get_contents(__DIR__ . '/../../../modules/remote_data_cache/remote_data_cache.services.yml'))['services'];
    $component = [];
    foreach ($services as $id => $definition) {
      $class = is_array($definition) ? (string) ($definition['class'] ?? '') : '';
      if (str_starts_with($class, 'Drupal\\remote_data_cache\\')) {
        $component[] = $id;
        $this->assertStringStartsWith('remote_data_cache.', (string) $id);
      }
    }
    $this->assertContains('remote_data_cache.fetcher', $component);
    $this->assertArrayHasKey('cache.remote_data_cache', $services);
    $this->assertArrayHasKey('logger.channel.remote_data_cache', $services);
  }

}
