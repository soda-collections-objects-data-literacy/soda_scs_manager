<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\Service;

use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\soda_scs_manager\Entity\SodaScsProjectInterface;
use Drupal\soda_scs_manager\Helpers\SodaScsKeycloakHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsProjectDbAccessHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsProjectHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsProjectNameHelpers;
use Drupal\soda_scs_manager\Service\SodaScsProjectProvisioner;
use Drupal\soda_scs_manager\ServiceActions\SodaScsServiceActionsInterface;
use Drupal\soda_scs_manager\ServiceKeyActions\SodaScsServiceKeyActionsInterface;
use Drupal\soda_scs_manager\ValueObject\SodaScsResult;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * Project creation trims the label and keeps a project without Team Folder.
 *
 * Issue 3642753: a label with a trailing space became a Team Folder with a
 * trailing space; a Team Folder that could not be created showed the raw
 * Nextcloud error.
 */
#[CoversMethod(SodaScsProjectProvisioner::class, 'provision')]
#[Group('soda_scs_manager')]
class SodaScsProjectProvisionerTest extends UnitTestCase {

  /**
   * The project helpers double.
   */
  private SodaScsProjectHelpers&MockObject $projectHelpers;

  /**
   * The project name helpers double.
   */
  private SodaScsProjectNameHelpers&MockObject $nameHelpers;

  /**
   * Field values set on the project, by field name.
   *
   * @var array<string, mixed>
   */
  private array $setValues = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->projectHelpers = $this->createMock(SodaScsProjectHelpers::class);
    $this->projectHelpers->method('createProjectGroup')->willReturn(SodaScsResult::success(
      data: ['keycloakGroupData' => (object) ['uuid' => 'kc-group-uuid']],
      message: '',
    ));
    $this->projectHelpers->method('syncKeycloakGroupMembers')->willReturn(SodaScsResult::success(data: [], message: ''));
    $this->nameHelpers = $this->createMock(SodaScsProjectNameHelpers::class);
    $this->nameHelpers->method('checkLabel')->willReturn(['error' => NULL, 'machineName' => 'trim_test']);
    $this->nameHelpers->method('isMachineNameTaken')->willReturn(FALSE);
  }

  /**
   * Leading and trailing spaces are removed from the label before saving.
   */
  public function testProvisionTrimsLabelBeforeSave(): void {
    $this->nameHelpers->expects($this->once())->method('checkLabel')->with('Trim test');
    $this->projectHelpers->method('createProjectTeamFolder')
      ->willReturnCallback(function (SodaScsProjectInterface $project): SodaScsResult {
        $this->assertSame('Trim test', $project->label(), 'The Team Folder is named after the trimmed label.');
        return SodaScsResult::failure('HTTP 503', '', log: FALSE);
      });

    $project = $this->project(' Trim test ');
    $project->expects($this->atLeastOnce())->method('save')->willReturnCallback(function (): int {
      $this->assertSame('Trim test', $this->setValues['label'] ?? NULL, 'The label is trimmed before the first save.');
      return 1;
    });

    $result = $this->provisioner()->provision($project);

    $this->assertTrue($result->success);
    $this->assertSame('Trim test', $this->setValues['label']);
  }

  /**
   * A Team Folder that cannot be created keeps the project.
   *
   * The warning says the folder follows later and carries no Nextcloud error.
   */
  public function testProvisionKeepsProjectWhenTeamFolderFails(): void {
    $this->projectHelpers->method('createProjectTeamFolder')
      ->willReturn(SodaScsResult::failure('HTTP 503 Service Unavailable', '', log: FALSE));
    $this->projectHelpers->expects($this->never())->method('deleteProjectGroup');
    $this->projectHelpers->expects($this->never())->method('grantTeamFolderAccess');

    $project = $this->project('Trim test');
    $project->method('save')->willReturn(1);
    $project->expects($this->never())->method('delete');

    $result = $this->provisioner()->provision($project);

    $this->assertTrue($result->success);
    $this->assertSame($project, $result->data['project']);
    $this->assertCount(1, $result->data['warnings']);
    $warning = $result->data['warnings'][0];
    $this->assertSame('The Team Folder of project Trim test could not be created in Nextcloud yet. It is created as soon as an application of the project needs it.', $warning);
    $this->assertStringNotContainsString('503', $warning);
  }

  /**
   * A created Team Folder is opened to owner and members right away.
   */
  public function testProvisionGrantsTeamFolderAccessWhenFolderIsCreated(): void {
    $this->projectHelpers->method('createProjectTeamFolder')
      ->willReturn(SodaScsResult::success(data: ['folderId' => 23, 'created' => TRUE], message: ''));

    $project = $this->project('Trim test');
    $project->method('save')->willReturn(1);
    $project->expects($this->never())->method('delete');
    $this->projectHelpers->expects($this->once())->method('grantTeamFolderAccess')->with($project);

    $result = $this->provisioner()->provision($project);

    $this->assertTrue($result->success);
    $this->assertSame([], $result->data['warnings']);
  }

  /**
   * A project double whose label follows set('label', …).
   */
  private function project(string $label): SodaScsProjectInterface&MockObject {
    $this->setValues = [];
    $project = $this->createMock(SodaScsProjectInterface::class);
    $project->method('id')->willReturn('42');
    $project->method('label')->willReturnCallback(fn (): string => (string) ($this->setValues['label'] ?? $label));
    // No SQL components: the member DB sync has nothing to grant.
    $connectedComponents = $this->createMock(EntityReferenceFieldItemListInterface::class);
    $connectedComponents->method('referencedEntities')->willReturn([]);
    $project->method('get')->with('connectedComponents')->willReturn($connectedComponents);
    $project->method('set')->willReturnCallback(function (string $name, mixed $value) use ($project): SodaScsProjectInterface {
      $this->setValues[$name] = $value;
      return $project;
    });
    return $project;
  }

  /**
   * Builds the provisioner; the name lock is always free.
   */
  private function provisioner(): SodaScsProjectProvisioner {
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    return new SodaScsProjectProvisioner(
      $lock,
      $this->createMock(LoggerInterface::class),
      // Final class: a real instance whose services are doubles.
      new SodaScsProjectDbAccessHelpers(
        $this->createMock(EntityTypeManagerInterface::class),
        $this->createMock(EntityTypeBundleInfoInterface::class),
        $this->projectHelpers,
        $this->createMock(SodaScsServiceActionsInterface::class),
        $this->createMock(SodaScsServiceKeyActionsInterface::class),
        $this->createMock(SodaScsKeycloakHelpers::class),
        $this->createMock(LoggerInterface::class),
      ),
      $this->projectHelpers,
      $this->nameHelpers,
      $this->getStringTranslationStub(),
    );
  }

}
