<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\Service;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\soda_scs_manager\ComponentActions\SodaScsWisskiComponentActions;
use Drupal\soda_scs_manager\Entity\SodaScsComponentInterface;
use Drupal\soda_scs_manager\Entity\SodaScsProjectInterface;
use Drupal\soda_scs_manager\Service\NextcloudMountManager;
use Drupal\soda_scs_manager\Service\SodaScsWisskiTeamFolderRebind;
use Drupal\soda_scs_manager\ValueObject\SodaScsResult;
use Drupal\Tests\UnitTestCase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * A renamed Team Folder is rebound into the project's WissKIs.
 *
 * Issue 3642753: the WissKI bind path ends with the project label and was
 * only set when the WissKI was created.
 */
#[CoversClass(SodaScsWisskiTeamFolderRebind::class)]
#[Group('soda_scs_manager')]
class SodaScsWisskiTeamFolderRebindTest extends UnitTestCase {

  /**
   * Host path of the owner's mount.
   */
  private const MOUNT_ROOT = '/srv/nextcloud-mounts/owner';

  /**
   * The WissKI component actions double.
   */
  private SodaScsWisskiComponentActions&MockObject $wisskiActions;

  /**
   * The mount manager double.
   */
  private NextcloudMountManager&MockObject $mountManager;

  /**
   * The component storage double.
   */
  private EntityStorageInterface&MockObject $componentStorage;

  /**
   * The logger double.
   */
  private LoggerInterface&MockObject $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->wisskiActions = $this->createMock(SodaScsWisskiComponentActions::class);
    $this->mountManager = $this->createMock(NextcloudMountManager::class);
    $this->componentStorage = $this->createMock(EntityStorageInterface::class);
    $this->logger = $this->createMock(LoggerInterface::class);
  }

  /**
   * An unchanged label loads no WissKI.
   */
  public function testUnchangedLabelTouchesNothing(): void {
    $this->componentStorage->expects($this->never())->method('loadByProperties');

    $this->assertSame([], $this->rebind()->rebindAfterRename($this->project('Alpha'), 'Alpha'));
  }

  /**
   * A WissKI bound to the old folder is redeployed with the new path.
   */
  public function testRedeploysWisskiBoundToOldFolder(): void {
    $wisski = $this->wisski();
    $this->componentsOfProject([$wisski]);
    $this->deployment($wisski, self::MOUNT_ROOT . '/Alpha');
    $this->mountManager->expects($this->once())->method('ensureProjectTeamFolderReady')->willReturn(TRUE);
    $this->wisskiActions->expects($this->once())->method('redeployWithEnvironment')
      ->with($wisski, ['NEXTCLOUD_USER_MOUNT_SOURCE' => self::MOUNT_ROOT . '/Beta'])
      ->willReturn(SodaScsResult::success(data: [], message: ''));
    $this->wisskiActions->expects($this->never())->method('restoreDeployment');

    $this->assertSame([], $this->rebind()->rebindAfterRename($this->project('Beta'), 'Alpha'));
  }

  /**
   * A WissKI without a bind to this folder is not redeployed.
   */
  public function testSkipsWisskiNotBoundToFolder(): void {
    $wisski = $this->wisski();
    $this->componentsOfProject([$wisski]);
    $this->deployment($wisski, '/srv/nextcloud-mounts/_disabled');
    $this->wisskiActions->expects($this->never())->method('redeployWithEnvironment');

    $this->assertSame([], $this->rebind()->rebindAfterRename($this->project('Beta'), 'Alpha'));
  }

  /**
   * An unreadable deployment is reported and not redeployed.
   */
  public function testReportsWisskiWhoseDeploymentCannotBeRead(): void {
    $wisski = $this->wisski();
    $this->componentsOfProject([$wisski]);
    $this->wisskiActions->method('captureDeployment')
      ->willReturn(SodaScsResult::failure('Portainer 500', '', log: FALSE));
    $this->wisskiActions->expects($this->never())->method('redeployWithEnvironment');
    $this->logger->expects($this->once())->method('error');

    $this->assertSame(['Collection A'], $this->rebind()->rebindAfterRename($this->project('Beta'), 'Alpha'));
  }

  /**
   * The WissKI is not redeployed while the renamed folder is not visible.
   */
  public function testReportsWisskiWhenRenamedFolderIsNotVisible(): void {
    $wisski = $this->wisski();
    $this->componentsOfProject([$wisski]);
    $this->deployment($wisski, self::MOUNT_ROOT . '/Alpha');
    $this->mountManager->method('ensureProjectTeamFolderReady')->willReturn(FALSE);
    $this->wisskiActions->expects($this->never())->method('redeployWithEnvironment');

    $this->assertSame(['Collection A'], $this->rebind()->rebindAfterRename($this->project('Beta'), 'Alpha'));
  }

  /**
   * A failed redeploy puts the previous deployment back.
   */
  public function testRestoresDeploymentWhenRedeployFails(): void {
    $wisski = $this->wisski();
    $this->componentsOfProject([$wisski]);
    $deployment = $this->deployment($wisski, self::MOUNT_ROOT . '/Alpha');
    $this->mountManager->method('ensureProjectTeamFolderReady')->willReturn(TRUE);
    $this->wisskiActions->method('redeployWithEnvironment')
      ->willReturn(SodaScsResult::failure('Portainer 500', '', log: FALSE));
    $this->wisskiActions->expects($this->once())->method('restoreDeployment')
      ->with($wisski, $deployment)->willReturn(SodaScsResult::success(data: [], message: ''));

    $this->assertSame(['Collection A'], $this->rebind()->rebindAfterRename($this->project('Beta'), 'Alpha'));
  }

  /**
   * Builds the service.
   */
  private function rebind(): SodaScsWisskiTeamFolderRebind {
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->with('soda_scs_component')->willReturn($this->componentStorage);
    return new SodaScsWisskiTeamFolderRebind($entityTypeManager, $this->logger, $this->mountManager, $this->wisskiActions);
  }

  /**
   * A project double with id 5 and the given label.
   */
  private function project(string $label): SodaScsProjectInterface {
    $project = $this->createMock(SodaScsProjectInterface::class);
    $project->method('id')->willReturn(5);
    $project->method('label')->willReturn($label);
    return $project;
  }

  /**
   * A WissKI component double with an owner.
   */
  private function wisski(): SodaScsComponentInterface&MockObject {
    $wisski = $this->createMock(SodaScsComponentInterface::class);
    $wisski->method('id')->willReturn(11);
    $wisski->method('label')->willReturn('Collection A');
    $wisski->method('getOwner')->willReturn($this->createMock(UserInterface::class));
    return $wisski;
  }

  /**
   * The storage lists the given WissKIs for project 5.
   *
   * @param list<\Drupal\soda_scs_manager\Entity\SodaScsComponentInterface> $wisskis
   *   The components.
   */
  private function componentsOfProject(array $wisskis): void {
    $this->componentStorage->method('loadByProperties')
      ->with(['bundle' => 'soda_scs_wisski_component', 'partOfProjects' => 5])
      ->willReturn($wisskis);
  }

  /**
   * The WissKI's captured deployment binds the given path.
   *
   * @return array<string, mixed>
   *   The deployment.
   */
  private function deployment(SodaScsComponentInterface $wisski, string $mountSource): array {
    $deployment = ['env' => [['name' => 'NEXTCLOUD_USER_MOUNT_SOURCE', 'value' => $mountSource]]];
    $this->wisskiActions->method('captureDeployment')->with($wisski)
      ->willReturn(SodaScsResult::success(data: ['deployment' => $deployment], message: ''));
    return $deployment;
  }

}
