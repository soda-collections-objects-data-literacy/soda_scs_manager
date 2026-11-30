<?php

declare(strict_types=1);

namespace Drupal\soda_scs_manager\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\soda_scs_manager\ComponentActions\SodaScsWisskiComponentActions;
use Drupal\soda_scs_manager\Entity\SodaScsComponentInterface;
use Drupal\soda_scs_manager\Entity\SodaScsProjectInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Points the WissKIs of a renamed project at the renamed Team Folder.
 *
 * A WissKI binds the Team Folder from its owner's Nextcloud mount, and the
 * path ends with the project label (NEXTCLOUD_USER_MOUNT_SOURCE). It is set
 * when the WissKI is created, so after a rename of the Team Folder the bind
 * points at a folder that no longer exists until the WissKI is redeployed.
 */
class SodaScsWisskiTeamFolderRebind {

  /**
   * Stack environment variable with the host path of the Team Folder.
   */
  public const MOUNT_SOURCE_VARIABLE = 'NEXTCLOUD_USER_MOUNT_SOURCE';

  /**
   * Bundle of WissKI components.
   */
  protected const WISSKI_BUNDLE = 'soda_scs_wisski_component';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'logger.channel.soda_scs_manager')]
    protected LoggerInterface $logger,
    #[Autowire(service: 'soda_scs_manager.nextcloud_mount.manager')]
    protected NextcloudMountManager $nextcloudMountManager,
    #[Autowire(service: 'soda_scs_manager.wisski_component.actions')]
    protected SodaScsWisskiComponentActions $wisskiComponentActions,
  ) {}

  /**
   * Redeploys each WissKI of the project whose bind ends with the old label.
   *
   * A WissKI whose deployment cannot be read, whose bind does not point at
   * this Team Folder, or whose owner does not see the renamed folder yet is
   * not touched. A failed redeploy puts the previous deployment back.
   *
   * @param \Drupal\soda_scs_manager\Entity\SodaScsProjectInterface $project
   *   The project, already saved with its new label.
   * @param string $previousLabel
   *   The label (and Team Folder name) before the rename.
   *
   * @return list<string>
   *   Labels of the WissKIs that still point at the old name.
   */
  public function rebindAfterRename(SodaScsProjectInterface $project, string $previousLabel): array {
    $newLabel = (string) $project->label();
    if ($previousLabel === '' || $previousLabel === $newLabel) {
      return [];
    }

    $failed = [];
    foreach ($this->loadProjectWisskis($project) as $wisski) {
      if (!$this->rebind($wisski, $project, $previousLabel, $newLabel)) {
        $failed[] = (string) $wisski->label();
      }
    }
    return $failed;
  }

  /**
   * WissKI components that belong to the project.
   *
   * @return list<\Drupal\soda_scs_manager\Entity\SodaScsComponentInterface>
   *   The components.
   */
  protected function loadProjectWisskis(SodaScsProjectInterface $project): array {
    $components = $this->entityTypeManager->getStorage('soda_scs_component')->loadByProperties([
      'bundle' => self::WISSKI_BUNDLE,
      'partOfProjects' => $project->id(),
    ]);
    return array_values(array_filter(
      $components,
      static fn ($component): bool => $component instanceof SodaScsComponentInterface,
    ));
  }

  /**
   * Redeploys one WissKI with the bind path of the renamed folder.
   *
   * @return bool
   *   FALSE when the WissKI still points at the old name.
   */
  protected function rebind(SodaScsComponentInterface $wisski, SodaScsProjectInterface $project, string $previousLabel, string $newLabel): bool {
    $captured = $this->wisskiComponentActions->captureDeployment($wisski);
    if (!$captured->success) {
      $this->logFailure($wisski, $project, 'its deployment could not be read');
      return FALSE;
    }
    $deployment = $captured->data['deployment'];
    $env = array_column(array_filter($deployment['env'] ?? [], 'is_array'), 'value', 'name');
    $mountSource = (string) ($env[self::MOUNT_SOURCE_VARIABLE] ?? '');
    $oldSuffix = '/' . $previousLabel;
    if (!str_ends_with($mountSource, $oldSuffix)) {
      // Not bound to this Team Folder (no Drive account, disabled mount).
      return TRUE;
    }

    $owner = $wisski->getOwner();
    if (!$owner instanceof UserInterface || !$this->nextcloudMountManager->ensureProjectTeamFolderReady($owner, $project)) {
      $this->logFailure($wisski, $project, 'the renamed Team Folder is not visible under the owner mount');
      return FALSE;
    }

    $newMountSource = substr($mountSource, 0, -strlen($oldSuffix)) . '/' . $newLabel;
    $redeployed = $this->wisskiComponentActions->redeployWithEnvironment($wisski, [
      self::MOUNT_SOURCE_VARIABLE => $newMountSource,
    ]);
    if (!$redeployed->success) {
      // Portainer may have taken the new environment before it failed.
      $this->wisskiComponentActions->restoreDeployment($wisski, $deployment);
      $this->logFailure($wisski, $project, 'the redeploy failed: ' . (string) $redeployed->error);
      return FALSE;
    }

    $this->logger->info('Pointed WissKI @wisski at the renamed Team Folder of project @project.', [
      '@wisski' => $wisski->id(),
      '@project' => $project->id(),
    ]);
    return TRUE;
  }

  /**
   * Logs why a WissKI still points at the old Team Folder name.
   */
  protected function logFailure(SodaScsComponentInterface $wisski, SodaScsProjectInterface $project, string $reason): void {
    $this->logger->error('WissKI @wisski of renamed project @project still points at the old Team Folder name: @reason', [
      '@wisski' => $wisski->id(),
      '@project' => $project->id(),
      '@reason' => $reason,
    ]);
  }

}
