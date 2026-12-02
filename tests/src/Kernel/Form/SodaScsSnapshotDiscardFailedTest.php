<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Kernel\Form;

use Drupal\file\Entity\File;
use Drupal\soda_scs_manager\Form\SodaScsSnapshotConfirmForm;
use Drupal\soda_scs_manager\Helpers\SodaScsSnapshotHelpers;
use Drupal\Tests\soda_scs_manager\Kernel\SodaScsKernelTestBase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Issue 3643129: a failed snapshot leaves nothing behind but other snapshots.
 */
#[CoversMethod(SodaScsSnapshotConfirmForm::class, 'discardFailedSnapshot')]
#[Group('soda_scs_manager')]
class SodaScsSnapshotDiscardFailedTest extends SodaScsKernelTestBase {

  private const ATTEMPT_TIMESTAMP = 1764662400;

  /**
   * Snapshot root of the test.
   */
  private string $snapshotRoot;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->snapshotRoot = $this->siteDirectory . '/snapshots';
    $root = $this->snapshotRoot;

    $snapshotHelpers = $this->createMock(SodaScsSnapshotHelpers::class);
    $snapshotHelpers->method('constructSnapshotPaths')
      ->willReturnCallback(static fn ($component, string $machineName, string $timestamp): array => [
        'snapshotDirectory' => "$root/$machineName",
        'backupPath' => "$root/$machineName/2025-12-02/$timestamp",
      ]);
    // Deletes recursively, like the real helper.
    $deleteTree = static function (string $directory) use (&$deleteTree): void {
      if (!is_dir($directory)) {
        return;
      }
      foreach (array_diff(scandir($directory), ['.', '..']) as $entry) {
        is_dir("$directory/$entry") ? $deleteTree("$directory/$entry") : unlink("$directory/$entry");
      }
      rmdir($directory);
    };
    $snapshotHelpers->method('deleteSnapshotDirectory')->willReturnCallback($deleteTree);
    $this->container->set('soda_scs_manager.snapshot.helpers', $snapshotHelpers);
  }

  /**
   * Entity, files and the attempt's directory go; a sibling snapshot stays.
   */
  public function testRemovesOnlyThisAttempt(): void {
    $component = $this->createTestComponent('soda_scs_triplestore_component');
    $attemptDirectory = $this->snapshotRoot . '/nightly/2025-12-02/' . self::ATTEMPT_TIMESTAMP;
    $siblingDirectory = $this->snapshotRoot . '/nightly/2025-12-02/1764576000';
    mkdir($attemptDirectory, 0777, TRUE);
    mkdir($siblingDirectory, 0777, TRUE);
    file_put_contents("$attemptDirectory/dump.nq", 'partial');
    file_put_contents("$siblingDirectory/dump.nq", 'complete');

    // The archive is referenced by the snapshot, the checksum file not yet.
    $archive = $this->createManagedFile('nightly.tar.gz');
    $checksum = $this->createManagedFile('nightly.tar.gz.sha256');
    // After the bag was written, "dir" holds the label directory that the
    // earlier snapshot shares.
    $snapshot = $this->createTestSnapshot([
      'label' => 'nightly',
      'dir' => $this->snapshotRoot . '/nightly',
      'file' => $archive->id(),
    ]);

    $form = SodaScsSnapshotConfirmForm::create($this->container);
    (new \ReflectionProperty($form, 'entity'))->setValue($form, $component);
    (new \ReflectionMethod($form, 'discardFailedSnapshot'))
      ->invoke($form, $snapshot, 'nightly', self::ATTEMPT_TIMESTAMP, [$archive->id(), $checksum->id()]);

    $this->assertNull($this->entityTypeManager->getStorage('soda_scs_snapshot')->loadUnchanged($snapshot->id()));
    $this->assertSame([], $this->entityTypeManager->getStorage('file')->loadMultiple([$archive->id(), $checksum->id()]));
    $this->assertDirectoryDoesNotExist($attemptDirectory);
    $this->assertFileExists("$siblingDirectory/dump.nq");
  }

  /**
   * Creates a permanent managed file with content.
   */
  private function createManagedFile(string $name): File {
    $uri = 'public://' . $name;
    file_put_contents($uri, 'content');
    $file = File::create(['uri' => $uri, 'uid' => $this->testUser->id(), 'status' => 1]);
    $file->save();
    return $file;
  }

}
