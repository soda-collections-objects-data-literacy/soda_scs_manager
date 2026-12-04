<?php

declare(strict_types=1);

namespace Drupal\fake_soda_scs_manager;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\fake_soda_scs_manager\ServiceActions\FakeSqlServiceActions;

/**
 * Swaps the services that do not talk HTTP for fakes.
 *
 * Everything that talks HTTP is answered by the middleware instead; the SQL
 * service runs the mysql client, so it gets a fake class. The constructor
 * arguments stay those of the original definition.
 */
class FakeSodaScsManagerServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    if ($container->hasDefinition('soda_scs_manager.sql_service.actions')) {
      $container->getDefinition('soda_scs_manager.sql_service.actions')
        ->setClass(FakeSqlServiceActions::class);
    }
  }

}
