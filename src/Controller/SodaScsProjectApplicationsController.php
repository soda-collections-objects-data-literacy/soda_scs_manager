<?php

declare(strict_types=1);

namespace Drupal\soda_scs_manager\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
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
        if ($this->isStackInCreation($application, $entityTypeId)) {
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
   * Whether a stack is saved but its creation has not finished.
   *
   * Stacks that keep the bare name during their creation (see
   * SodaScsMachineNameHelper) store their components only in the final save.
   * The name cannot tell: a bare name may itself start with the prefix.
   */
  private function isStackInCreation(EntityInterface $application, string $entityTypeId): bool {
    $prefixes = SodaScsMachineNameHelper::STORED_MACHINE_NAME_PREFIXES[$application->bundle()][$entityTypeId] ?? [];
    return in_array('', $prefixes, TRUE)
      && $application instanceof FieldableEntityInterface
      && $application->hasField('includedComponents')
      && $application->get('includedComponents')->isEmpty();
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
