<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\RequestActions;

use Drupal\soda_scs_manager\RequestActions\SodaScsDockerRunServiceActions;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pulling the helper image when Docker does not have it.
 *
 * Issue 3643130: containers/create never pulls, so snapshots failed on a
 * host without alpine:latest.
 */
#[CoversMethod(SodaScsDockerRunServiceActions::class, 'splitImageReference')]
#[CoversMethod(SodaScsDockerRunServiceActions::class, 'isMissingImageError')]
#[CoversMethod(SodaScsDockerRunServiceActions::class, 'pullStreamError')]
#[Group('soda_scs_manager')]
class SodaScsDockerRunImagePullTest extends UnitTestCase {

  /**
   * Image references split into the fromImage and tag query values.
   */
  #[DataProvider('provideReferences')]
  public function testSplitImageReference(string $image, array $expected): void {
    $this->assertSame($expected, SodaScsDockerRunServiceActions::splitImageReference($image));
  }

  /**
   * References and their name and tag.
   *
   * @return array<string, array{0: string, 1: array{0: string, 1: string}}>
   *   The cases.
   */
  public static function provideReferences(): array {
    return [
      'name and tag' => ['alpine:latest', ['alpine', 'latest']],
      'no tag' => ['alpine', ['alpine', 'latest']],
      'registry port, no tag' => ['registry.test:5000/tools/alpine', ['registry.test:5000/tools/alpine', 'latest']],
      'registry port and tag' => ['registry.test:5000/tools/alpine:3', ['registry.test:5000/tools/alpine', '3']],
      'digest dropped' => ['alpine:3@sha256:abc', ['alpine', '3']],
    ];
  }

  /**
   * Only a 404 "No such image" asks for a pull.
   */
  public function testMissingImageError(): void {
    $this->assertTrue(SodaScsDockerRunServiceActions::isMissingImageError([
      'statusCode' => 404,
      'error' => 'POST …/containers/create failed: 404 Not Found | body: {"message":"No such image: alpine:latest"}',
    ]));
    $this->assertFalse(SodaScsDockerRunServiceActions::isMissingImageError([
      'statusCode' => 404,
      'error' => 'No such container',
    ]));
    $this->assertFalse(SodaScsDockerRunServiceActions::isMissingImageError([
      'statusCode' => 500,
      'error' => 'No such image',
    ]));
  }

  /**
   * A 200 pull can still fail inside its progress stream.
   */
  public function testPullStreamError(): void {
    $finished = new Response(200, [], "{\"status\":\"Pulling from library/alpine\"}\n{\"status\":\"Status: Downloaded newer image for alpine:latest\"}\n");
    $failed = new Response(200, [], "{\"status\":\"Pulling fs layer\"}\n{\"errorDetail\":{\"message\":\"no space left on device\"},\"error\":\"no space left on device\"}\n");

    $this->assertNull(SodaScsDockerRunServiceActions::pullStreamError(['data' => ['portainerResponse' => $finished]]));
    $this->assertSame('no space left on device', SodaScsDockerRunServiceActions::pullStreamError(['data' => ['portainerResponse' => $failed]]));
  }

}
