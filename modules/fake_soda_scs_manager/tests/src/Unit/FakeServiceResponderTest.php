<?php

declare(strict_types=1);

namespace Drupal\Tests\fake_soda_scs_manager\Unit;

use Drupal\Component\Uuid\Php;
use Drupal\Core\KeyValueStore\KeyValueMemoryFactory;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\fake_soda_scs_manager\HttpClientMiddleware\FakeServiceResponder;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\Group;

/**
 * The fake services answer known routes and refuse everything else.
 */
#[Group('fake_soda_scs_manager')]
class FakeServiceResponderTest extends UnitTestCase {

  /**
   * The responder under test.
   */
  private FakeServiceResponder $responder;

  /**
   * The logger the responder writes to.
   */
  private LoggerChannelInterface $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->logger = $this->createMock(LoggerChannelInterface::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($this->logger);
    $this->responder = new FakeServiceResponder($loggerFactory, new KeyValueMemoryFactory(), new Php());
  }

  /**
   * A real host gets a 503 and a log entry naming the route.
   */
  public function testUnknownHostIsRefused(): void {
    $this->logger->expects($this->once())->method('warning');
    $response = $this->responder->respond(new Request('GET', 'https://www.drupal.org/project/drupal'));
    $this->assertSame(503, $response->getStatusCode());
  }

  /**
   * A fake host without a route for the path gets a 503 as well.
   */
  public function testUnknownRouteIsRefused(): void {
    $this->logger->expects($this->once())->method('warning');
    $response = $this->responder->respond(new Request('GET', 'https://keycloak.fake.invalid/no/such/route'));
    $this->assertSame(503, $response->getStatusCode());
  }

  /**
   * A Keycloak group created by POST is found by GET, as the module expects.
   */
  public function testKeycloakGroupCanBeCreatedAndFound(): void {
    $base = 'https://keycloak.fake.invalid/admin/realms/fake/groups';
    $created = $this->responder->respond(new Request('POST', $base, [], json_encode(['name' => 'project-1'])));
    $this->assertSame(201, $created->getStatusCode());
    $id = basename($created->getHeaderLine('Location'));

    $groups = json_decode((string) $this->responder->respond(new Request('GET', $base . '?briefRepresentation=false'))->getBody(), TRUE);
    $this->assertSame([$id], array_column($groups, 'id'));
    $this->assertSame('project-1', $groups[0]['name']);

    $this->assertSame(204, $this->responder->respond(new Request('DELETE', $base . '/' . $id))->getStatusCode());
    $this->assertSame(404, $this->responder->respond(new Request('GET', $base . '/' . $id))->getStatusCode());
  }

  /**
   * A Portainer stack gets an id; its container runs and is healthy.
   */
  public function testPortainerStackAndContainer(): void {
    $stack = json_decode((string) $this->responder->respond(new Request(
      'POST',
      'https://portainer.fake.invalid/api/stacks/create/standalone/repository?endpointId=1',
      [],
      json_encode(['Name' => 'wisski-demo']),
    ))->getBody(), TRUE);
    $this->assertSame(1, $stack['Id']);
    $this->assertSame('wisski-demo', $stack['Name']);

    $filters = rawurlencode(json_encode(['name' => ['wisski-demo--drupal']]));
    $containers = json_decode((string) $this->responder->respond(new Request(
      'GET',
      'https://portainer.fake.invalid/api/endpoints/1/docker/containers/json?filters=' . $filters,
    ))->getBody(), TRUE);
    $this->assertSame('running', $containers[0]['State']);

    $inspect = json_decode((string) $this->responder->respond(new Request(
      'GET',
      'https://portainer.fake.invalid/api/endpoints/1/docker/containers/' . $containers[0]['Id'] . '/json',
    ))->getBody(), TRUE);
    $this->assertTrue($inspect['State']['Running']);
    $this->assertSame('healthy', $inspect['State']['Health']['Status']);
  }

  /**
   * OCS v1 reports success as 100, OCS v2 as 200.
   */
  public function testOcsStatusCodes(): void {
    $v1 = json_decode((string) $this->responder->respond(new Request('GET', 'https://nextcloud.fake.invalid/ocs/v1.php/cloud/user'))->getBody(), TRUE);
    $v2 = json_decode((string) $this->responder->respond(new Request('GET', 'https://nextcloud.fake.invalid/ocs/v2.php/apps/scs_manager_integration/api/v1/folders'))->getBody(), TRUE);
    $this->assertSame(100, $v1['ocs']['meta']['statuscode']);
    $this->assertSame(200, $v2['ocs']['meta']['statuscode']);
  }

  /**
   * A route with alternatives still matches only whole paths.
   */
  public function testAlternativesMatchWholePaths(): void {
    $base = 'https://webprotege.fake.invalid';
    $created = $this->responder->respond(new Request('POST', $base . '/data/projects', [], '{"displayName":"Test"}'));
    $id = json_decode((string) $created->getBody(), TRUE)['projectId'];
    $revisions = $this->responder->respond(new Request('GET', $base . '/data/projects/' . $id . '/revisions'));
    $this->assertSame('[]', (string) $revisions->getBody());
    $page = $this->responder->respond(new Request('GET', $base . '/webprotege/oidc/login'));
    $this->assertStringContainsString('text/html', $page->getHeaderLine('Content-Type'));
  }

}
