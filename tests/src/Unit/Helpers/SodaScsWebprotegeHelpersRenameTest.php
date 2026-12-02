<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\Helpers;

use Drupal\soda_scs_manager\Helpers\SodaScsWebprotegeHelpers;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Passing a project rename on to WebProtégé.
 *
 * Issue 3643135: WebProtégé got the name only at creation.
 */
#[CoversMethod(SodaScsWebprotegeHelpers::class, 'renameOntologyProject')]
#[Group('soda_scs_manager')]
class SodaScsWebprotegeHelpersRenameTest extends SodaScsWebprotegeHelpersTestBase {

  /**
   * Settings JSON as WebProtégé returns it, with an empty object inside.
   */
  private const SETTINGS = '{"projectSettings":{"projectId":"00000000-0000-0000-0000-000000000000","displayName":"old name","slackIntegrationSettings":{}},"entityCreationSettings":{},"prefixDeclarations":[],"projectTags":[]}';

  /**
   * The settings body the helper sent, if any.
   */
  private ?string $sentSettings = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->sentSettings = NULL;
    $this->actions->method('buildGetSettingsRequest')->willReturn(['kind' => 'get-settings']);
    $this->actions->method('buildSetSettingsRequest')->willReturnCallback(function (string $projectId, string $json): array {
      $this->sentSettings = $json;
      return ['kind' => 'set-settings'];
    });
    $this->answers['set-settings'] = ['success' => TRUE, 'data' => ['webprotegeResponse' => new Response(200)]];
  }

  /**
   * The label goes into displayName; the rest of the settings stays as read.
   */
  public function testRenameWritesTheLabelBack(): void {
    $this->answerSettings(self::SETTINGS);
    $values = ['webprotegeProjectId' => self::PROJECT_UUID];

    $result = $this->createHelper()->renameOntologyProject($this->createProject($values));

    $this->assertTrue($result->success);
    $this->assertSame(['get-settings', 'set-settings'], $this->sentRequests);
    $sent = json_decode((string) $this->sentSettings);
    $this->assertSame('demo project', $sent->projectSettings->displayName);
    $this->assertStringContainsString('"slackIntegrationSettings":{}', (string) $this->sentSettings);
    $this->assertStringContainsString('"entityCreationSettings":{}', (string) $this->sentSettings);
  }

  /**
   * A project that already has the name is not written.
   */
  public function testSameNameWritesNothing(): void {
    $this->answerSettings(str_replace('old name', 'demo project', self::SETTINGS));
    $values = ['webprotegeProjectId' => self::PROJECT_UUID];

    $this->assertTrue($this->createHelper()->renameOntologyProject($this->createProject($values))->success);
    $this->assertSame(['get-settings'], $this->sentRequests);
  }

  /**
   * Without a linked project nothing is asked.
   */
  public function testNoLinkedProjectAsksNothing(): void {
    $values = [];

    $this->assertTrue($this->createHelper()->renameOntologyProject($this->createProject($values))->success);
    $this->assertSame([], $this->sentRequests);
  }

  /**
   * Unreadable settings fail without a write.
   */
  public function testUnreadableSettingsFail(): void {
    $values = ['webprotegeProjectId' => self::PROJECT_UUID];

    $this->assertFalse($this->createHelper()->renameOntologyProject($this->createProject($values))->success);
    $this->assertSame(['get-settings'], $this->sentRequests);
  }

  /**
   * Canned answer of the settings endpoint.
   */
  private function answerSettings(string $body): void {
    $this->answers['get-settings'] = [
      'success' => TRUE,
      'data' => ['webprotegeResponse' => new Response(200, [], $body)],
    ];
  }

}
