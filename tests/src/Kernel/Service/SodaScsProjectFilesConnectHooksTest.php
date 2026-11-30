<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Kernel\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\soda_scs_manager\Entity\SodaScsProjectInterface;
use Drupal\soda_scs_manager\Helpers\SodaScsNextcloudHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsServiceHelpers;
use Drupal\soda_scs_manager\RequestActions\SodaScsNextcloudServiceActions;
use Drupal\soda_scs_manager\Service\SodaScsNextcloudPreview;
use Drupal\Tests\soda_scs_manager\Kernel\SodaScsKernelTestBase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the "Connect Drive" block of the Files section is wired to JS.
 *
 * The script js/nextcloudConnect.js finds its container, button and status
 * line only by the scs-manager--nextcloud-connect-* classes. The project files
 * template had lost them for the theme's BEM classes, so "Connect Drive" did
 * nothing and the status stayed at "Checking connection…".
 */
#[CoversMethod(SodaScsNextcloudPreview::class, 'buildProjectFilesSection')]
#[Group('soda_scs_manager')]
class SodaScsProjectFilesConnectHooksTest extends SodaScsKernelTestBase {

  /**
   * The JS hook classes and the element of the block each one must be on.
   */
  private const HOOKS = [
    'wrapper' => ['div', 'scs-manager--nextcloud-connect-wrapper'],
    'inline' => ['div', 'scs-manager--nextcloud-connect-inline'],
    'button' => ['button', 'scs-manager--nextcloud-connect-btn'],
    'status' => ['p', 'scs-manager--nextcloud-connect-status-inline'],
  ];

  /**
   * {@inheritdoc}
   */
  protected function installSchemas(): void {
    $this->installSchema('system', ['sequences']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('soda_scs_manager', ['keycloak_user_registration']);
    $this->installEntitySchema('user');
  }

  /**
   * The needs-connect block carries every hook class of nextcloudConnect.js.
   */
  public function testNeedsConnectBlockCarriesConnectScriptHooks(): void {
    $build = $this->buildNeedsConnectSection();
    $this->assertSame('needs_connect', $build['#status']);
    $this->assertContains('soda_scs_manager/nextcloudConnect', $build['#attached']['library']);

    $xpath = $this->renderToXpath($build);

    $wrappers = $xpath->query('//div[' . $this->classCondition(self::HOOKS['wrapper'][1]) . ' and ' . $this->classCondition(self::HOOKS['inline'][1]) . ']');
    $this->assertSame(1, $wrappers->length, 'One inline connect wrapper.');
    $wrapper = $wrappers->item(0);
    $this->assertSame('1', $wrapper->getAttribute('data-reload-on-connect'));

    foreach (['button', 'status'] as $hook) {
      [$tag, $class] = self::HOOKS[$hook];
      $this->assertSame(
        1,
        $xpath->query('.//' . $tag . '[' . $this->classCondition($class) . ']', $wrapper)->length,
        "The $hook hook .$class is on a <$tag> inside the wrapper.",
      );
    }
    $this->assertSame('unknown', $xpath->query('.//p[' . $this->classCondition(self::HOOKS['status'][1]) . ']', $wrapper)->item(0)->getAttribute('data-status'));
  }

  /**
   * The needs-connect block renders no "Nextcloud connection" box.
   */
  public function testNeedsConnectBlockRendersNoConnectionBox(): void {
    $html = $this->renderToHtml($this->buildNeedsConnectSection());

    $this->assertStringNotContainsString('Nextcloud connection', $html);
    $this->assertStringNotContainsString('project__files__feed__connect-modal', $html);
  }

  /**
   * The hook classes the template sets are the ones the script looks up.
   */
  public function testConnectScriptLooksUpTheTemplateHooks(): void {
    $script = file_get_contents($this->moduleRoot() . '/js/nextcloudConnect.js');
    $this->assertIsString($script);

    foreach (self::HOOKS as $hook => [, $class]) {
      // A selector ('.class') or a classList check ('class').
      $this->assertMatchesRegularExpression("/'\\.?" . preg_quote($class, '/') . "'/", $script, "nextcloudConnect.js looks up the $hook hook.");
    }
  }

  /**
   * Builds the Files section for a user without Drive credentials.
   *
   * @return array<string, mixed>
   *   The render array of soda_scs_manager__project_files.
   */
  private function buildNeedsConnectSection(): array {
    $nextcloudHelpers = $this->createMock(SodaScsNextcloudHelpers::class);
    $nextcloudHelpers->method('ensureCredentials')->willReturn(NULL);
    $nextcloudActions = $this->createMock(SodaScsNextcloudServiceActions::class);
    $nextcloudActions->expects($this->never())->method('makeRequest');
    $serviceHelpers = $this->createMock(SodaScsServiceHelpers::class);
    $serviceHelpers->method('initNextcloudSettings')->willReturn(['baseUrl' => 'https://drive.example.invalid/']);

    $preview = new SodaScsNextcloudPreview(
      $nextcloudHelpers,
      $nextcloudActions,
      $serviceHelpers,
      $this->createMock(LoggerChannelFactoryInterface::class),
      $this->container->get('string_translation'),
    );

    $project = $this->createMock(SodaScsProjectInterface::class);
    $project->method('id')->willReturn('7');
    $project->method('label')->willReturn('Test project');
    $project->method('getCacheTags')->willReturn(['soda_scs_project:7']);

    return $preview->buildProjectFilesSection($this->testUser, $project);
  }

  /**
   * XPath condition: the element's class attribute holds the class.
   */
  private function classCondition(string $class): string {
    return "contains(concat(' ', normalize-space(@class), ' '), ' $class ')";
  }

  /**
   * The module's root directory.
   */
  private function moduleRoot(): string {
    return $this->container->get('extension.list.module')->getPath('soda_scs_manager');
  }

  /**
   * Renders a render array in isolation.
   */
  private function renderToHtml(array $element): string {
    return (string) $this->container->get('renderer')->renderInIsolation($element);
  }

  /**
   * Renders a render array and returns an XPath over the markup.
   */
  private function renderToXpath(array $element): \DOMXPath {
    $document = new \DOMDocument();
    $this->assertTrue(@$document->loadHTML('<?xml encoding="UTF-8">' . $this->renderToHtml($element)));
    return new \DOMXPath($document);
  }

}
