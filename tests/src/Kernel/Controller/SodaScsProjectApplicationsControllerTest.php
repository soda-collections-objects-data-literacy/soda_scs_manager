<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Kernel\Controller;

use Drupal\soda_scs_manager\Controller\SodaScsProjectApplicationsController;
use Drupal\Tests\soda_scs_manager\Kernel\SodaScsKernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Issue 3643128: the names the wizard compares after a lost connection.
 */
#[CoversClass(SodaScsProjectApplicationsController::class)]
#[Group('soda_scs_manager')]
class SodaScsProjectApplicationsControllerTest extends SodaScsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('current_user')->setAccount($this->testUser);
  }

  /**
   * Finished applications count without their prefix; a stack in creation not.
   */
  public function testListsOnlyFinishedApplicationsWithoutPrefix(): void {
    $project = $this->createTestProject();
    $otherProject = $this->createTestProject();
    $inProject = ['partOfProjects' => [$project->id()]];

    $doneTriplestore = $this->createTestComponent('soda_scs_triplestore_component', ['machineName' => 'ts-done'] + $inProject);
    $doneWisski = $this->createTestComponent('soda_scs_wisski_component', ['machineName' => 'wisski-done'] + $inProject);
    $this->createTestStack('soda_scs_wisski_stack', [
      'machineName' => 'stack-done',
      'includedComponents' => [$doneTriplestore->id(), $doneWisski->id()],
    ] + $inProject);
    // createStack() stores the components only in its final save.
    $this->createTestStack('soda_scs_wisski_stack', ['machineName' => 'busy'] + $inProject);
    $this->createTestComponent('soda_scs_triplestore_component', ['machineName' => 'ts-busy'] + $inProject);
    // A name typed as "stack-raw" starts with the prefix while in creation.
    $this->createTestStack('soda_scs_wisski_stack', ['machineName' => 'stack-raw'] + $inProject);
    $this->createTestComponent('soda_scs_triplestore_component', ['machineName' => 'ts-stack-raw'] + $inProject);
    $this->createTestComponent('soda_scs_triplestore_component', ['machineName' => 'ts-mydb'] + $inProject);
    $this->createTestComponent('soda_scs_triplestore_component', [
      'machineName' => 'ts-elsewhere',
      'partOfProjects' => [$otherProject->id()],
    ]);

    $controller = SodaScsProjectApplicationsController::create($this->container);
    $data = json_decode((string) $controller->machineNames($project)->getContent(), TRUE);
    $names = $data['machineNames'];
    sort($names);

    $this->assertSame(['done', 'mydb'], $names);
  }

}
