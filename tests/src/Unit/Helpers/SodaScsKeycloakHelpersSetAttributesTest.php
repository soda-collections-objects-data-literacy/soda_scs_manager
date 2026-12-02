<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\Helpers;

use Drupal\soda_scs_manager\Helpers\SodaScsKeycloakHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsNextcloudGroupHelpers;
use Drupal\soda_scs_manager\RequestActions\SodaScsKeycloakServiceGroupActions;
use Drupal\soda_scs_manager\RequestActions\SodaScsServiceRequestInterface;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\Prophecy\ObjectProphecy;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

/**
 * Whether Keycloak really stored the user attributes the Manager sent.
 *
 * Issue 3643142: a realm whose User Profile does not allow an attribute
 * answers 204 and drops it; that must not count as success.
 */
#[CoversMethod(SodaScsKeycloakHelpers::class, 'setKeycloakUserAttributes')]
#[Group('soda_scs_manager')]
class SodaScsKeycloakHelpersSetAttributesTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The mocked Keycloak user request actions.
   */
  private ObjectProphecy $userActions;

  /**
   * The mocked logger.
   */
  private ObjectProphecy $logger;

  /**
   * The service under test.
   */
  private SodaScsKeycloakHelpers $helpers;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->userActions = $this->prophesize(SodaScsServiceRequestInterface::class);
    $this->userActions->buildTokenRequest()->willReturn(['request' => 'token']);
    $this->userActions->makeRequest(['request' => 'token'])->will(fn () => [
      'success' => TRUE,
      'data' => ['keycloakResponse' => new Response(200, [], json_encode(['access_token' => 'token']))],
    ]);
    $this->userActions->buildGetRequest(Argument::any())->willReturn(['request' => 'get']);
    $this->userActions->buildUpdateRequest(Argument::any())->willReturn(['request' => 'put']);
    $this->userActions->makeRequest(['request' => 'put'])->willReturn(['success' => TRUE, 'statusCode' => 204]);
    $this->logger = $this->prophesize(LoggerInterface::class);
    $this->helpers = new SodaScsKeycloakHelpers(
      $this->prophesize(SodaScsKeycloakServiceGroupActions::class)->reveal(),
      $this->userActions->reveal(),
      $this->prophesize(SodaScsNextcloudGroupHelpers::class)->reveal(),
      $this->logger->reveal(),
    );
  }

  /**
   * A stored attribute is a success and nothing is logged.
   */
  public function testStoredAttributeIsSuccess(): void {
    $this->answerGetWith([], ['nextcloud_login_name' => ['alice']]);
    $this->logger->error(Argument::cetera())->shouldNotBeCalled();

    $this->assertTrue($this->helpers->setKeycloakUserAttributes('sub-1', ['nextcloud_login_name' => ['alice']]));
  }

  /**
   * An attribute that Keycloak dropped is a failure, logged by name.
   */
  public function testDroppedAttributeIsFailureAndLogged(): void {
    $this->answerGetWith([], []);
    $this->logger->error(Argument::containingString('did not store'), Argument::withEntry('@names', 'nextcloud_login_name'))
      ->shouldBeCalledOnce();

    $this->assertFalse($this->helpers->setKeycloakUserAttributes('sub-1', ['nextcloud_login_name' => ['alice']]));
  }

  /**
   * A failed read-back is no dropped attribute: success with a warning.
   */
  public function testFailedReadBackIsSuccessWithWarning(): void {
    $userWithoutAttributes = [
      'success' => TRUE,
      'statusCode' => 200,
      'data' => ['keycloakResponse' => new Response(200, [], json_encode(['id' => 'sub-1', 'attributes' => []]))],
    ];
    $this->userActions->makeRequest(['request' => 'get'])
      ->willReturn($userWithoutAttributes, ['success' => FALSE, 'statusCode' => 503]);
    $this->logger->error(Argument::cetera())->shouldNotBeCalled();
    $this->logger->warning(Argument::containingString('reading the user back failed'), Argument::withEntry('@names', 'nextcloud_login_name'))
      ->shouldBeCalledOnce();

    $this->assertTrue($this->helpers->setKeycloakUserAttributes('sub-1', ['nextcloud_login_name' => ['alice']]));
  }

  /**
   * A rejected PUT is a failure without the read-back.
   */
  public function testRejectedUpdateIsFailure(): void {
    $this->answerGetWith([]);
    $this->userActions->makeRequest(['request' => 'put'])->willReturn(['success' => FALSE, 'statusCode' => 400]);
    $this->logger->error(Argument::cetera())->shouldNotBeCalled();

    $this->assertFalse($this->helpers->setKeycloakUserAttributes('sub-1', ['nextcloud_login_name' => ['alice']]));
  }

  /**
   * Answers the user GET requests with these attributes, one per call.
   *
   * @param array ...$attributeSets
   *   The attributes of the user, in the order of the GET requests.
   */
  private function answerGetWith(array ...$attributeSets): void {
    $responses = array_map(static fn (array $attributes): array => [
      'success' => TRUE,
      'statusCode' => 200,
      'data' => ['keycloakResponse' => new Response(200, [], json_encode(['id' => 'sub-1', 'attributes' => $attributes]))],
    ], $attributeSets);
    $this->userActions->makeRequest(['request' => 'get'])->willReturn(...$responses);
  }

}
