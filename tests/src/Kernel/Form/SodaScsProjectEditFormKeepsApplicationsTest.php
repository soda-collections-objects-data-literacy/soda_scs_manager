<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Kernel\Form;

use Drupal\Core\Form\FormState;
use Drupal\soda_scs_manager\Form\SodaScsProjectEditForm;
use Drupal\Tests\soda_scs_manager\Kernel\SodaScsKernelTestBase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Issue 3643135: saving the project edit form keeps unlisted applications.
 */
#[CoversMethod(SodaScsProjectEditForm::class, 'copyFormValuesToEntity')]
#[Group('soda_scs_manager')]
class SodaScsProjectEditFormKeepsApplicationsTest extends SodaScsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('current_user')->setAccount($this->testUser);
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
    $formState = (new FormState())->setFormObject($formObject);
    $form = $formObject->buildForm([], $formState);

    $offered = array_map('strval', array_keys($form['connectedComponents']['widget']['#options']));
    $this->assertContains((string) $sql->id(), $offered);
    $this->assertNotContains((string) $triplestore->id(), $offered);

    // The user unticks every checkbox.
    $formState->setValue('connectedComponents', []);
    $built = $formObject->buildEntity($form, $formState);

    $this->assertSame(
      [(string) $triplestore->id()],
      array_map('strval', array_column($built->get('connectedComponents')->getValue(), 'target_id')),
    );
  }

}
