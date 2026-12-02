<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Kernel\ViewBuilder;

use Drupal\Core\Url;
use Drupal\soda_scs_manager\ListBuilder\SodaScsComponentListBuilder;
use Drupal\soda_scs_manager\Service\SodaScsApplicationCardBuilder;
use Drupal\Tests\soda_scs_manager\Kernel\SodaScsKernelTestBase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Issue 3643143: no "Open"/"Show" link that ends in "Access denied".
 */
#[CoversMethod(SodaScsApplicationCardBuilder::class, 'buildComponentCard')]
#[CoversMethod(SodaScsComponentListBuilder::class, 'getDefaultOperations')]
#[Group('soda_scs_manager')]
class SodaScsTriplestoreServiceLinkHiddenTest extends SodaScsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('current_user')->setAccount($this->testUser);
  }

  /**
   * A triplestore card has no service URL; a SQL database card has one.
   */
  public function testCardLinksOnlyOpenableServices(): void {
    $cardBuilder = $this->container->get('soda_scs_manager.application_card_builder');

    $triplestoreCard = $cardBuilder->buildComponentCard($this->createTestComponent('soda_scs_triplestore_component'));
    $sqlCard = $cardBuilder->buildComponentCard($this->createTestComponent('soda_scs_sql_component'));

    $this->assertNull($triplestoreCard['#url']);
    $this->assertInstanceOf(Url::class, $sqlCard['#url']);
  }

  /**
   * The component list offers "Show" for a SQL database, not a triplestore.
   */
  public function testListOffersShowOnlyForOpenableServices(): void {
    $listBuilder = $this->entityTypeManager->getListBuilder('soda_scs_component');

    $triplestoreOperations = $listBuilder->getOperations($this->createTestComponent('soda_scs_triplestore_component'));
    $sqlOperations = $listBuilder->getOperations($this->createTestComponent('soda_scs_sql_component'));

    $this->assertArrayNotHasKey('service_link', $triplestoreOperations);
    $this->assertArrayHasKey('service_link', $sqlOperations);
  }

}
