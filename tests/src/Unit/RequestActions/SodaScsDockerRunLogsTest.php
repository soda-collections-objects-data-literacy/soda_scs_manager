<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\RequestActions;

use Drupal\soda_scs_manager\RequestActions\SodaScsDockerRunServiceActions;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Reading the output of a helper container from the Docker logs API.
 *
 * Issue 3643131: the error of a failed helper container must carry what the
 * container printed.
 */
#[CoversMethod(SodaScsDockerRunServiceActions::class, 'demultiplexLogs')]
#[Group('soda_scs_manager')]
class SodaScsDockerRunLogsTest extends UnitTestCase {

  /**
   * Stdout and stderr frames are joined in order, headers removed.
   */
  public function testFramesAreJoined(): void {
    $raw = self::frame(1, "first line\n") . self::frame(2, "cannot read /source\n");

    $this->assertSame("first line\ncannot read /source\n", SodaScsDockerRunServiceActions::demultiplexLogs($raw));
  }

  /**
   * Output of a container with a TTY has no headers and stays as it is.
   */
  public function testTtyOutputStaysAsItIs(): void {
    $this->assertSame("plain output\n", SodaScsDockerRunServiceActions::demultiplexLogs("plain output\n"));
  }

  /**
   * No output, no text.
   */
  public function testEmptyOutput(): void {
    $this->assertSame('', SodaScsDockerRunServiceActions::demultiplexLogs(''));
  }

  /**
   * One frame of the multiplexed stream.
   */
  private static function frame(int $stream, string $payload): string {
    return pack('Cx3N', $stream, strlen($payload)) . $payload;
  }

}
