<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Kernel\Form;

use Drupal\Core\Form\FormState;
use Drupal\soda_scs_manager\Form\SodaScsProjectEditForm;
use Drupal\soda_scs_manager\Helpers\SodaScsProjectHelpers;
use Drupal\soda_scs_manager\ValueObject\SodaScsResult;
use Drupal\Tests\soda_scs_manager\Kernel\SodaScsKernelTestBase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Issue 3643135: saving the project edit form keeps unlisted applications.
 */
#[CoversMethod(SodaScsProjectEditForm::class, 'submitForm')]
#[CoversMethod(SodaScsProjectEditForm::class, 'keepApplicationsWithoutCheckbox')]
#[Group('soda_scs_manager')]
class SodaScsProjectEditFormKeepsApplicationsTest extends SodaScsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('current_user')->setAccount($this->testUser);

    // Saving syncs the members to Keycloak.
    $projectHelpers = $this->createMock(SodaScsProjectHelpers::class);
    $projectHelpers->method('syncKeycloakGroupMembers')
      ->willReturn(SodaScsResult::success([], 'Synced.'));
    $this->container->set('soda_scs_manager.project.helpers', $projectHelpers);
  }

  /**
   * A triplestore has no checkbox and stays linked; a listed SQL can go.
   */
  public function testApplicationWithoutCheckboxStaysLinked(): void {
    $sql = $this->createTestComponent('soda_scs_sql_component');
    $triplestore = $this->createTestComponent('soda_scs_triplestore_component');
    $project = $this->createTestProject([
      'connectedComponents' => [$sql->id(), $triplestore->id()],
    ]);

    $formObject = $this->entityTypeManager->getFormObject('soda_scs_project', 'edit');
    $formObject->setEntity($project);
    $formObject->setModuleHandler($this->container->get('module_handler'));
    $formObject->setEntityTypeManager($this->entityTypeManager);
    // The user unticks every checkbox and saves.
    $formState = (new FormState())
      ->setValues(['connectedComponents' => [], 'op' => 'Save']);
    $this->container->get('form_builder')->submitForm($formObject, $formState);

    $form = $formState->getCompleteForm();
    $offered = array_map('strval', array_keys($form['connectedComponents']['widget']['#options']));
    $this->assertContains((string) $sql->id(), $offered);
    $this->assertNotContains((string) $triplestore->id(), $offered);
    $this->assertSame([], array_map('strval', $formState->getErrors()));
    $this->assertSame(
      [(string) $triplestore->id()],
      array_map('strval', array_column($this->entityTypeManager->getStorage('soda_scs_project')->loadUnchanged($project->id())->get('connectedComponents')->getValue(), 'target_id')),
    );
  }

}
