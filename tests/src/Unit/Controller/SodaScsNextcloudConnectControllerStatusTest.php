<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\Controller;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\soda_scs_manager\Controller\SodaScsNextcloudConnectController;
use Drupal\soda_scs_manager\Helpers\SodaScsKeycloakHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsNextcloudHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsProjectHelpers;
use Drupal\soda_scs_manager\RequestActions\SodaScsNextcloudServiceActions;
use Drupal\soda_scs_manager\Service\NextcloudMountManager;
use Drupal\Tests\UnitTestCase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * The status check tells an expired login from an unconnected Drive.
 *
 * Issue 3642752: with an expired SSO session the status line said "not
 * connected" and offered the Connect button, which could not help.
 */
#[CoversMethod(SodaScsNextcloudConnectController::class, 'status')]
#[Group('soda_scs_manager')]
class SodaScsNextcloudConnectControllerStatusTest extends UnitTestCase {

  /**
   * The Nextcloud helpers double.
   */
  private SodaScsNextcloudHelpers&MockObject $nextcloudHelpers;

  /**
   * The project helpers double.
   */
  private SodaScsProjectHelpers&MockObject $projectHelpers;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $user = $this->createMock(UserInterface::class);
    $user->method('id')->willReturn(7);
    $user->method('getAccountName')->willReturn('alice');
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->with(7)->willReturn($user);
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->with('user')->willReturn($storage);
    $currentUser = $this->createMock(AccountProxyInterface::class);
    $currentUser->method('isAnonymous')->willReturn(FALSE);
    $currentUser->method('id')->willReturn(7);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));

    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entityTypeManager);
    $container->set('current_user', $currentUser);
    $container->set('logger.factory', $loggerFactory);
    \Drupal::setContainer($container);

    $this->nextcloudHelpers = $this->createMock(SodaScsNextcloudHelpers::class);
    $this->nextcloudHelpers->method('getValidatedStoredNextcloudCredentials')->willReturn(NULL);
    $this->nextcloudHelpers->method('ensureCredentials')->willReturn(NULL);
    $this->nextcloudHelpers->method('getUserFacingLoginExpiredError')->willReturn('Your login has expired. Please log in again.');
    $this->nextcloudHelpers->method('getUserFacingSsoConnectionError')->willReturn('SSO connection failed.');
    $this->projectHelpers = $this->createMock(SodaScsProjectHelpers::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  /**
   * An expired login is reported as such, without probing Nextcloud.
   */
  public function testStatusReportsExpiredLogin(): void {
    $this->nextcloudHelpers->method('isLoginExpired')->willReturn(TRUE);
    $this->nextcloudHelpers->expects($this->never())->method('testNextcloudToken');
    $this->projectHelpers->expects($this->never())->method('getUserSsoUuid');

    $response = $this->controller()->status();

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([
      'connected' => FALSE,
      'method' => NULL,
      'bearer_error' => 'Your login has expired. Please log in again.',
      'login_expired' => TRUE,
    ], json_decode((string) $response->getContent(), TRUE));
  }

  /**
   * A valid login whose SSO fails keeps the generic SSO error.
   */
  public function testStatusKeepsSsoErrorWhenLoginIsValid(): void {
    $this->nextcloudHelpers->method('isLoginExpired')->willReturn(FALSE);
    $this->nextcloudHelpers->expects($this->once())->method('testNextcloudToken')
      ->willThrowException(new \Exception('HTTP 401'));
    $this->projectHelpers->method('getUserSsoUuid')->willReturn(NULL);

    $data = json_decode((string) $this->controller()->status()->getContent(), TRUE);

    $this->assertFalse($data['connected']);
    $this->assertSame('SSO connection failed.', $data['bearer_error']);
    $this->assertArrayNotHasKey('login_expired', $data);
  }

  /**
   * Builds the controller in bearer mode.
   */
  private function controller(): SodaScsNextcloudConnectController {
    $nextcloudActions = $this->createMock(SodaScsNextcloudServiceActions::class);
    $nextcloudActions->method('getUseBearerToken')->willReturn(TRUE);
    $controller = new SodaScsNextcloudConnectController(
      $nextcloudActions,
      $this->createMock(SodaScsKeycloakHelpers::class),
      $this->nextcloudHelpers,
      $this->projectHelpers,
      $this->createMock(NextcloudMountManager::class),
    );
    $controller->setStringTranslation($this->getStringTranslationStub());
    return $controller;
  }

}
