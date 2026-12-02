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
   * Returns JSON: { "machineNames": string[] }.
   */
  public function machineNames(SodaScsProjectInterface $soda_scs_project): JsonResponse {
    $machineNames = [];
    foreach (['soda_scs_stack', 'soda_scs_component'] as $entityTypeId) {
      $storage = $this->entityTypeManager()->getStorage($entityTypeId);
      $ids = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('partOfProjects', $soda_scs_project->id())
        ->execute();
      foreach ($storage->loadMultiple($ids) as $application) {
        $machineName = (string) ($application->get('machineName')->value ?? '');
        if ($machineName !== '') {
          $machineNames[] = $this->withoutStoredPrefix($machineName, $application->bundle(), $entityTypeId);
        }
      }
    }
    return new JsonResponse(['machineNames' => array_values(array_unique($machineNames))]);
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
