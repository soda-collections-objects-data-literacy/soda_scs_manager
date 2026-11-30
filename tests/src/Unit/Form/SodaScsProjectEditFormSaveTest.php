<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\soda_scs_manager\Entity\SodaScsProjectInterface;
use Drupal\soda_scs_manager\Form\SodaScsProjectEditForm;
use Drupal\soda_scs_manager\Helpers\SodaScsKeycloakHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsProjectDbAccessHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsProjectHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsProjectMembershipHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsWebprotegeHelpers;
use Drupal\soda_scs_manager\RequestActions\SodaScsServiceRequestInterface;
use Drupal\soda_scs_manager\Service\NextcloudProjectMountManager;
use Drupal\soda_scs_manager\Service\SodaScsWisskiTeamFolderRebind;
use Drupal\soda_scs_manager\ServiceActions\SodaScsServiceActionsInterface;
use Drupal\soda_scs_manager\ServiceKeyActions\SodaScsServiceKeyActionsInterface;
use Drupal\soda_scs_manager\ValueObject\SodaScsResult;
use Drupal\Tests\UnitTestCase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * Saving the project form renames the Team Folder only for a changed label.
 *
 * Issue 3642753: save() read the previous label from $project->original,
 * which is not set before the entity is saved, so a rename never reached
 * Keycloak or Nextcloud; an unchanged label with a trailing space was
 * trimmed and no longer matched its Team Folder.
 */
#[CoversMethod(SodaScsProjectEditForm::class, 'save')]
#[Group('soda_scs_manager')]
class SodaScsProjectEditFormSaveTest extends UnitTestCase {

  /**
   * The project helpers double.
   */
  private SodaScsProjectHelpers&MockObject $projectHelpers;

  /**
   * The project storage double.
   */
  private EntityStorageInterface&MockObject $projectStorage;

  /**
   * The WissKI rebind double.
   */
  private SodaScsWisskiTeamFolderRebind&MockObject $wisskiRebind;

  /**
   * The messenger double.
   */
  private MessengerInterface&MockObject $messenger;

  /**
   * Values set on the project, by field name.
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
    $this->projectHelpers->method('syncKeycloakGroupMembers')->willReturn(SodaScsResult::success(data: [], message: ''));
    $this->projectStorage = $this->createMock(EntityStorageInterface::class);
    $this->wisskiRebind = $this->createMock(SodaScsWisskiTeamFolderRebind::class);
    $this->messenger = $this->createMock(MessengerInterface::class);
  }

  /**
   * An unchanged label keeps its spaces and renames nothing.
   */
  public function testSaveKeepsUnchangedLabelAsItIs(): void {
    $this->storedLabel('Alpha ');
    $project = $this->project('Alpha ');
    $this->projectHelpers->expects($this->never())->method('updateProjectGroupAttributes');
    $this->projectHelpers->expects($this->never())->method('updateProjectTeamFolderLabel');
    $this->wisskiRebind->expects($this->never())->method('rebindAfterRename');

    $this->form($project)->save([], new FormState());

    $this->assertArrayNotHasKey('label', $this->setValues);
    $this->assertSame('Alpha ', $project->label());
  }

  /**
   * A changed label is trimmed and renames the group and the Team Folder.
   */
  public function testSaveTrimsChangedLabelAndRenamesFromStoredLabel(): void {
    $this->storedLabel('Alpha');
    $project = $this->project(' Beta ');
    $this->projectHelpers->expects($this->once())->method('updateProjectGroupAttributes')
      ->with($project)->willReturn(SodaScsResult::success(data: [], message: ''));
    $this->projectHelpers->expects($this->once())->method('updateProjectTeamFolderLabel')
      ->willReturnCallback(function (SodaScsProjectInterface $renamed): SodaScsResult {
        $this->assertSame('Beta', $renamed->label(), 'The Team Folder gets the trimmed label.');
        return SodaScsResult::success(data: [], message: '');
      });
    $this->wisskiRebind->expects($this->once())->method('rebindAfterRename')
      ->with($project, 'Alpha')->willReturn([]);
    $this->messenger->expects($this->never())->method('addError');

    $this->form($project)->save([], new FormState());

    $this->assertSame('Beta', $this->setValues['label']);
  }

  /**
   * WissKIs that still use the old folder name are named to the user.
   */
  public function testSaveReportsWisskisStillOnOldFolderName(): void {
    $this->storedLabel('Alpha');
    $project = $this->project('Beta');
    $this->projectHelpers->method('updateProjectGroupAttributes')->willReturn(SodaScsResult::success(data: [], message: ''));
    $this->projectHelpers->method('updateProjectTeamFolderLabel')->willReturn(SodaScsResult::success(data: [], message: ''));
    $this->wisskiRebind->method('rebindAfterRename')->willReturn(['Collection A']);
    $this->messenger->expects($this->once())->method('addError')
      ->with($this->callback(fn ($message): bool => str_contains((string) $message, 'Collection A')));

    $this->form($project)->save([], new FormState());
  }

  /**
   * A failed folder rename does not touch the WissKIs.
   */
  public function testSaveLeavesWisskisAloneWhenFolderRenameFails(): void {
    $this->storedLabel('Alpha');
    $project = $this->project('Beta');
    $this->projectHelpers->method('updateProjectGroupAttributes')->willReturn(SodaScsResult::success(data: [], message: ''));
    $this->projectHelpers->method('updateProjectTeamFolderLabel')
      ->willReturn(SodaScsResult::failure('Nextcloud 503', 'Could not update.', log: FALSE));
    $this->wisskiRebind->expects($this->never())->method('rebindAfterRename');

    $this->form($project)->save([], new FormState());
  }

  /**
   * The stored project answers loadUnchanged() with the given label.
   */
  private function storedLabel(string $label): void {
    $stored = $this->createMock(SodaScsProjectInterface::class);
    $stored->method('label')->willReturn($label);
    $this->projectStorage->expects($this->once())->method('loadUnchanged')->with(42)->willReturn($stored);
  }

  /**
   * A saved project double whose label follows set('label', …).
   */
  private function project(string $label): SodaScsProjectInterface&MockObject {
    $project = $this->createMock(SodaScsProjectInterface::class);
    $project->method('isNew')->willReturn(FALSE);
    $project->method('id')->willReturn(42);
    $project->method('getEntityTypeId')->willReturn('soda_scs_project');
    $project->method('label')->willReturnCallback(fn (): string => (string) ($this->setValues['label'] ?? $label));
    $project->method('set')->willReturnCallback(function (string $name, mixed $value) use ($project): SodaScsProjectInterface {
      $this->setValues[$name] = $value;
      return $project;
    });
    $project->method('save')->willReturn(2);
    // No SQL components: the member DB sync has nothing to grant.
    $connectedComponents = $this->createMock(EntityReferenceFieldItemListInterface::class);
    $connectedComponents->method('referencedEntities')->willReturn([]);
    $project->method('get')->with('connectedComponents')->willReturn($connectedComponents);
    return $project;
  }

  /**
   * Builds the form for the project; the current user is uid 7.
   */
  private function form(SodaScsProjectInterface $project): SodaScsProjectEditForm {
    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with(7)->willReturn($this->createMock(UserInterface::class));
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->willReturnMap([
      ['soda_scs_project', $this->projectStorage],
      ['user', $userStorage],
    ]);
    $currentUser = $this->createMock(AccountProxyInterface::class);
    $currentUser->method('id')->willReturn(7);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')->willReturn($this->createMock(Config::class));
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $projectMountManager = $this->createMock(NextcloudProjectMountManager::class);
    $projectMountManager->method('needsProjectMount')->willReturn(FALSE);

    $form = new SodaScsProjectEditForm(
      $this->createMock(EntityRepositoryInterface::class),
      $this->createMock(EntityTypeBundleInfoInterface::class),
      $this->createMock(TimeInterface::class),
      $currentUser,
      $configFactory,
      $entityTypeManager,
      $loggerFactory,
      $this->createMock(SodaScsServiceRequestInterface::class),
      $this->createMock(SodaScsServiceRequestInterface::class),
      $this->createMock(SodaScsServiceRequestInterface::class),
      $this->projectHelpers,
      // Final class; never called without invitations in the form state.
      (new \ReflectionClass(SodaScsProjectMembershipHelpers::class))->newInstanceWithoutConstructor(),
      // Final class: a real instance whose services are doubles.
      new SodaScsProjectDbAccessHelpers(
        $entityTypeManager,
        $this->createMock(EntityTypeBundleInfoInterface::class),
        $this->projectHelpers,
        $this->createMock(SodaScsServiceActionsInterface::class),
        $this->createMock(SodaScsServiceKeyActionsInterface::class),
        $this->createMock(SodaScsKeycloakHelpers::class),
        $this->createMock(LoggerInterface::class),
      ),
      $this->createMock(SodaScsWebprotegeHelpers::class),
      $projectMountManager,
      $this->wisskiRebind,
    );
    $form->setEntity($project);
    $form->setStringTranslation($this->getStringTranslationStub());
    $form->setMessenger($this->messenger);
    return $form;
  }

}
