<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Kernel\Entity;

use Drupal\soda_scs_manager\Helpers\SodaScsWebprotegeHelpers;
use Drupal\soda_scs_manager\ValueObject\SodaScsResult;
use Drupal\Tests\soda_scs_manager\Kernel\SodaScsKernelTestBase;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\Group;

/**
 * Issue 3643135: the WebProtégé rename runs after the save's transaction.
 */
#[CoversFunction('_soda_scs_manager_rename_ontology_project_after_commit')]
#[Group('soda_scs_manager')]
class SodaScsProjectRenameOntologyAfterCommitTest extends SodaScsKernelTestBase {

  /**
   * Whether a transaction was open during each rename call.
   *
   * @var bool[]
   */
  private array $transactionOpenPerCall = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $webprotegeHelpers = $this->createMock(SodaScsWebprotegeHelpers::class);
    $webprotegeHelpers->method('renameOntologyProject')
      ->willReturnCallback(function (): SodaScsResult {
        $this->transactionOpenPerCall[] = $this->container->get('database')->transactionManager()->inTransaction();
        return SodaScsResult::success(data: [], message: 'Renamed.');
      });
    $this->container->set('soda_scs_manager.webprotege.helpers', $webprotegeHelpers);
  }

  /**
   * A new label renames once, outside the transaction; the same label not.
   */
  public function testRenameRunsOnceAfterCommit(): void {
    $project = $this->createTestProject(['label' => 'Before']);

    $project->set('label', 'After');
    $project->save();
    $this->assertSame([FALSE], $this->transactionOpenPerCall);

    $project->save();
    $this->assertSame([FALSE], $this->transactionOpenPerCall);
  }

}
