<?php

declare(strict_types=1);

namespace Drupal\fake_soda_scs_manager\HttpClientMiddleware;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\fake_soda_scs_manager\FakeService\FakeServiceBase;
use Drupal\fake_soda_scs_manager\FakeService\JupyterHubFake;
use Drupal\fake_soda_scs_manager\FakeService\KeycloakFake;
use Drupal\fake_soda_scs_manager\FakeService\MounterFake;
use Drupal\fake_soda_scs_manager\FakeService\NextcloudFake;
use Drupal\fake_soda_scs_manager\FakeService\PortainerFake;
use Drupal\fake_soda_scs_manager\FakeService\TriplestoreFake;
use Drupal\fake_soda_scs_manager\FakeService\WebprotegeFake;
use Drupal\fake_soda_scs_manager\FakeService\WisskiFake;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Answers a request from the fake service its host names.
 *
 * The hosts are the ones fake_soda_scs_manager_install() writes into the
 * settings: <service>.fake.invalid, and <instance>.wisski.fake.invalid for
 * WissKI. A request to any other host, or to a route the service lacks, gets
 * a 503 and a log entry naming the route, so a missing fake shows up as a
 * failed action, never as a real call.
 */
final class FakeServiceResponder {

  /**
   * Host suffix of every fake service.
   */
  public const HOST_SUFFIX = '.fake.invalid';

  /**
   * The fake services by host name.
   *
   * @var array<string, \Drupal\fake_soda_scs_manager\FakeService\FakeServiceBase>
   */
  private array $services;

  public function __construct(
    private readonly LoggerChannelFactoryInterface $loggerFactory,
    KeyValueFactoryInterface $keyValueFactory,
    UuidInterface $uuid,
  ) {
    $this->services = [
      'keycloak' => new KeycloakFake($keyValueFactory, $uuid),
      'nextcloud' => new NextcloudFake($keyValueFactory, $uuid),
      'mounter' => new MounterFake($keyValueFactory, $uuid),
      'triplestore' => new TriplestoreFake($keyValueFactory, $uuid),
      'webprotege' => new WebprotegeFake($keyValueFactory, $uuid),
      'portainer' => new PortainerFake($keyValueFactory, $uuid),
      'jupyterhub' => new JupyterHubFake($keyValueFactory, $uuid),
      'wisski' => new WisskiFake($keyValueFactory, $uuid),
    ];
  }

  /**
   * Builds the fake response for a request.
   */
  public function respond(RequestInterface $request): ResponseInterface {
    $method = $request->getMethod();
    $path = $request->getUri()->getPath();
    foreach ($this->service($request->getUri()->getHost())?->routes() ?? [] as [$routeMethod, $pattern, $answer]) {
      if (($routeMethod === '*' || $routeMethod === $method) && preg_match('#^(?:' . $pattern . ')$#', $path, $matches)) {
        array_shift($matches);
        return $answer($request, ...$matches);
      }
    }

    $this->loggerFactory->get('fake_soda_scs_manager')->warning('No fake for @method @host@path: answered 503.', [
      '@method' => $method,
      '@host' => $request->getUri()->getHost(),
      '@path' => $path,
    ]);
    return new Response(
      503,
      ['Content-Type' => 'application/json'],
      '{"message":"fake_soda_scs_manager: no fake for this route"}',
    );
  }

  /**
   * The fake service of a host, if it is one.
   */
  private function service(string $host): ?FakeServiceBase {
    if (!str_ends_with($host, self::HOST_SUFFIX)) {
      return NULL;
    }
    $name = substr($host, 0, -strlen(self::HOST_SUFFIX));
    // WissKI instances: <instance>.wisski and raw.<instance>.wisski.
    if (str_ends_with($name, '.wisski')) {
      $name = 'wisski';
    }
    return $this->services[$name] ?? NULL;
  }

}
