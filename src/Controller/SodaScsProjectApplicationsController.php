<?php

declare(strict_types=1);

namespace Drupal\soda_scs_manager\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\soda_scs_manager\Entity\SodaScsProjectInterface;
use Drupal\soda_scs_manager\Helpers\SodaScsMachineNameHelper;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Lists the applications of a project for the create-project wizard.
 *
 * Creating a WissKI takes long; when the browser drops the request, the
 * server may still finish it. The wizard asks here before it reports an
 * application as not created.
 */
final class SodaScsProjectApplicationsController extends ControllerBase {

  /**
   * Machine names of the stacks and components that belong to the project.
   *
   * Without the prefixes the Manager adds when it stores them ("stack-",
   * "sql-" …), so they compare with the name typed into the create form.
   *
   * A stack that is still being created is left out, and so are the
   * components it has created so far: they carry its name, and the creation
   * may still fail and remove them.
   *
   * Returns JSON: { "machineNames": string[] }.
   */
  public function machineNames(SodaScsProjectInterface $soda_scs_project): JsonResponse {
    $machineNames = [];
    $namesOfStacksInCreation = [];
    foreach (['soda_scs_stack', 'soda_scs_component'] as $entityTypeId) {
      $storage = $this->entityTypeManager()->getStorage($entityTypeId);
      $ids = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('partOfProjects', $soda_scs_project->id())
        ->execute();
      foreach ($storage->loadMultiple($ids) as $application) {
        $machineName = (string) ($application->get('machineName')->value ?? '');
        if ($machineName === '') {
          continue;
        }
        if ($this->isStackInCreation($machineName, $application->bundle(), $entityTypeId)) {
          $namesOfStacksInCreation[] = $machineName;
          continue;
        }
        $machineNames[] = $this->withoutStoredPrefix($machineName, $application->bundle(), $entityTypeId);
      }
    }
    $finishedNames = array_diff(array_unique($machineNames), $namesOfStacksInCreation);
    return new JsonResponse(['machineNames' => array_values($finishedNames)]);
  }

  /**
   * Whether a stack still has the bare name its creation starts with.
   *
   * The create action of such a bundle adds the prefix only once all its
   * components exist (see SodaScsMachineNameHelper).
   */
  private function isStackInCreation(string $machineName, string $bundle, string $entityTypeId): bool {
    $prefixes = SodaScsMachineNameHelper::STORED_MACHINE_NAME_PREFIXES[$bundle][$entityTypeId] ?? [];
    if (!in_array('', $prefixes, TRUE)) {
      return FALSE;
    }
    foreach ($prefixes as $prefix) {
      if ($prefix !== '' && str_starts_with($machineName, $prefix)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Strips the prefix the bundle stores its machine name with.
   */
  private function withoutStoredPrefix(string $machineName, string $bundle, string $entityTypeId): string {
    foreach (SodaScsMachineNameHelper::STORED_MACHINE_NAME_PREFIXES[$bundle][$entityTypeId] ?? [] as $prefix) {
      if ($prefix !== '' && str_starts_with($machineName, $prefix)) {
        return substr($machineName, strlen($prefix));
      }
    }
    return $machineName;
  }

}
