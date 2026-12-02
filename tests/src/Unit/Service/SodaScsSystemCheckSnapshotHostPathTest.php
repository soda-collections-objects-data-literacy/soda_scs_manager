<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\Service;

use Drupal\soda_scs_manager\Service\SodaScsSystemCheck;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * The host path of the snapshot root, read from the container's mounts.
 *
 * Issue 3643133: scs:check compares it with what helper containers bind.
 */
#[CoversMethod(SodaScsSystemCheck::class, 'hostPathOfMountedPath')]
#[Group('soda_scs_manager')]
class SodaScsSystemCheckSnapshotHostPathTest extends UnitTestCase {

  /**
   * Mounts of a manager container: a volume over the parent, a bind below.
   */
  private const MOUNTS = [
    ['Type' => 'volume', 'Source' => '/var/lib/docker/volumes/private/_data', 'Destination' => '/var/scs-manager'],
    ['Type' => 'bind', 'Source' => '/srv/backups/scs-manager/snapshots', 'Destination' => '/var/scs-manager/snapshots'],
  ];

  /**
   * The deepest mount decides, as inside the container.
   */
  public function testDeepestMountWins(): void {
    $this->assertSame('/srv/backups/scs-manager/snapshots', SodaScsSystemCheck::hostPathOfMountedPath(self::MOUNTS, '/var/scs-manager/snapshots'));
    $this->assertSame('/srv/backups/scs-manager/snapshots/user/a', SodaScsSystemCheck::hostPathOfMountedPath(self::MOUNTS, '/var/scs-manager/snapshots/user/a'));
  }

  /**
   * A path under a parent mount gets the parent's source.
   */
  public function testParentMount(): void {
    $this->assertSame('/var/lib/docker/volumes/private/_data/files', SodaScsSystemCheck::hostPathOfMountedPath(self::MOUNTS, '/var/scs-manager/files'));
  }

  /**
   * A path outside every mount and a similar prefix have no host path.
   */
  public function testNoMount(): void {
    $this->assertNull(SodaScsSystemCheck::hostPathOfMountedPath(self::MOUNTS, '/opt/drupal'));
    $this->assertNull(SodaScsSystemCheck::hostPathOfMountedPath(self::MOUNTS, '/var/scs-manager-other'));
  }

}
