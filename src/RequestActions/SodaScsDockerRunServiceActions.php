<?php

declare(strict_types=1);

namespace Drupal\soda_scs_manager\RequestActions;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\DependencySerializationTrait;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Template\TwigEnvironment;
use Drupal\soda_scs_manager\ServiceActions\SodaScsServiceActionsInterface;
use Drupal\soda_scs_manager\Helpers\SodaScsServiceHelpers;
use GuzzleHttp\ClientInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Drupal\soda_scs_manager\Traits\RequestFailureLoggingTrait;

/**
 * Handles Docker container run operations via Portainer API.
 *
 * @todo Seperate container related requests from run
 * related requests maybe?
 */
class SodaScsDockerRunServiceActions implements SodaScsRunRequestInterface {

  use RequestFailureLoggingTrait;

  use DependencySerializationTrait;
  use StringTranslationTrait;

  /**
   * Seconds a pull of a helper image may take.
   */
  private const IMAGE_PULL_TIMEOUT_SECONDS = 300;

  /**
   * The database.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected Connection $database;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The HTTP client.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected ClientInterface $httpClient;

  /**
   * The language manager.
   *
   * @var \Drupal\Core\Language\LanguageManagerInterface
   */
  protected LanguageManagerInterface $languageManager;

  /**
   * The logger factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected LoggerChannelFactoryInterface $loggerFactory;

  /**
   * The mail manager.
   *
   * @var \Drupal\Core\Mail\MailManagerInterface
   */
  protected MailManagerInterface $mailManager;

  /**
   * The messenger service.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected MessengerInterface $messenger;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected RequestStack $requestStack;

  /**
   * The settings config.
   *
   * @var \Drupal\Core\Config\Config
   */
  protected Config $settings;

  /**
   * The SCS component helpers service.
   *
   * @var \Drupal\soda_scs_manager\Helpers\SodaScsServiceHelpers
   */
  protected SodaScsServiceHelpers $sodaScsServiceHelpers;

  /**
   * The SCS portainer actions service.
   *
   * @var \Drupal\soda_scs_manager\RequestActions\SodaScsServiceRequestInterface
   */
  protected SodaScsServiceRequestInterface $sodaScsPortainerServiceActions;

  /**
   * The SCS database actions service.
   *
   * @var \Drupal\soda_scs_manager\ServiceActions\SodaScsServiceActionsInterface
   */
  protected SodaScsServiceActionsInterface $sodaScsSqlServiceActions;

  /**
   * The Twig renderer.
   *
   * @var \Drupal\Core\Template\TwigEnvironment
   */
  protected TwigEnvironment $twig;

  /**
   * Class constructor.
   */
  public function __construct(
    ConfigFactoryInterface $configFactory,
    Connection $database,
    EntityTypeManagerInterface $entityTypeManager,
    ClientInterface $httpClient,
    LanguageManagerInterface $languageManager,
    LoggerChannelFactoryInterface $loggerFactory,
    MessengerInterface $messenger,
    RequestStack $requestStack,
    #[Autowire(service: 'soda_scs_manager.service.helpers')]
    SodaScsServiceHelpers $sodaScsServiceHelpers,
    #[Autowire(service: 'soda_scs_manager.portainer_service.actions')]
    SodaScsServiceRequestInterface $sodaScsPortainerServiceActions,
    #[Autowire(service: 'soda_scs_manager.sql_service.actions')]
    SodaScsServiceActionsInterface $sodaScsSqlServiceActions,
    TranslationInterface $stringTranslation,
    TwigEnvironment $twig,
  ) {
    // Services from container.
    $settings = $configFactory
      ->getEditable('soda_scs_manager.settings');
    $this->database = $database;
    $this->entityTypeManager = $entityTypeManager;
    $this->httpClient = $httpClient;
    $this->languageManager = $languageManager;
    $this->loggerFactory = $loggerFactory;
    $this->messenger = $messenger;
    $this->requestStack = $requestStack;
    $this->settings = $settings;
    $this->sodaScsServiceHelpers = $sodaScsServiceHelpers;
    $this->sodaScsPortainerServiceActions = $sodaScsPortainerServiceActions;
    $this->sodaScsSqlServiceActions = $sodaScsSqlServiceActions;
    $this->stringTranslation = $stringTranslation;
    $this->twig = $twig;
  }

  /**
   * Make request.
   *
   * @param array $request
   *   The request array.
   *
   * @return array
   *   The response array.
   */
  public function makeRequest($request): array {
    $response = $this->sendRequest($request);
    if ($response['success'] || empty($request['image']) || !self::isMissingImageError($response)) {
      return $response;
    }
    // containers/create never pulls; a fresh host lacks the helper image.
    $pull = $this->sendRequest($this->buildImagePullRequest((string) $request['image']));
    $pullError = $pull['success'] ? self::pullStreamError($pull) : $pull['error'];
    if ($pullError !== NULL) {
      $this->loggerFactory->get('soda_scs_manager')->error('Could not pull the image @image for a helper container: @error', [
        '@image' => $request['image'],
        '@error' => $pullError,
      ]);
      $response['error'] = 'The image ' . $request['image'] . ' is missing and could not be pulled (' . $pullError . '). ' . $response['error'];
      return $response;
    }
    $this->loggerFactory->get('soda_scs_manager')->notice('Pulled the image @image for helper containers.', ['@image' => $request['image']]);
    return $this->sendRequest($request);
  }

  /**
   * Sends a request and wraps the answer or the failure.
   *
   * @param array $request
   *   The request array.
   *
   * @return array
   *   The response array.
   */
  protected function sendRequest(array $request): array {
    // Assemble requestParams.
    $requestParams['headers'] = $request['headers'];
    if (isset($request['body'])) {
      $requestParams['body'] = $request['body'];
    }
    if (isset($request['query'])) {
      $requestParams['query'] = $request['query'];
    }
    $requestParams['timeout'] = $request['timeout'] ?? 600;

    // Send the request.
    try {
      $response = $this->httpClient->request($request['method'], $request['route'], $requestParams);
      return [
        'message' => 'Request succeeded',
        'data' => [
          'portainerResponse' => $response,
        ],
        'success' => TRUE,
        'error' => '',
        'statusCode' => $response->getStatusCode(),
      ];
    }
    catch (\Exception $e) {
      $statusCode = 0;
      if ($e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse()) {
        $statusCode = $e->getResponse()->getStatusCode();
      }
      elseif ($e->getCode() > 0) {
        $statusCode = (int) $e->getCode();
      }
      return [
        'message' => 'Request failed',
        'data' => [
          'portainerResponse' => $e,
        ],
        'success' => FALSE,
        'error' => $this->describeFailedRequest($e),
        'statusCode' => $statusCode,
      ];
    }
  }

  /**
   * Builds the get all containers request for the Docker run API.
   *
   * @param array $requestParams
   *   The request params.
   *
   * @return array
   *   The request array.
   *
   * @throws \Drupal\Core\TypedData\Exception\MissingDataException
   */
  public function buildGetAllRequest(array $requestParams): array {
    $portainerServiceSettings = $this->sodaScsServiceHelpers->initPortainerServiceSettings();
    $dockerApiSettings = $this->sodaScsServiceHelpers->initDockerApiSettings();
    $dockerRunServiceSettings = $this->sodaScsServiceHelpers->initDockerRunServiceSettings();

    $requestParams['routeParams']['endpointId'] = $portainerServiceSettings['endpointId'];

    $route =
      // https://portainer.example.com
      $portainerServiceSettings['host'] .
      // /api/endpoints
      $portainerServiceSettings['baseUrl'] .
      // /{endpointId}/docker
      $dockerApiSettings['baseUrl'] .
      // /containers
      $dockerRunServiceSettings['baseUrl'] .
      // /json
      $dockerRunServiceSettings['readAllUrl'];

    // Replace any route parameters.
    if (!empty($requestParams['routeParams'])) {
      foreach ($requestParams['routeParams'] as $key => $value) {
        $route = str_replace('{' . $key . '}', $value, $route);
      }
    }

    // Add query parameters if they exist.
    if (!empty($requestParams['queryParams'])) {
      $route .= '?' . http_build_query($requestParams['queryParams']);
    }

    return [
      'method' => 'GET',
      'route' => $route,
      'headers' => [
        'Accept' => 'application/json',
        'X-API-Key' => $portainerServiceSettings['authenticationToken'],
      ],
    ];
  }

  /**
   * Builds the create container request for the Docker run API.
   *
   * @param array $requestParams
   *   The request params.
   *
   * @return array
   *   The request array.
   *
   * @throws \Drupal\Core\TypedData\Exception\MissingDataException
   */
  public function buildCreateRequest(array $requestParams): array {
    // Initialize settings.
    $portainerServiceSettings = $this->sodaScsServiceHelpers->initPortainerServiceSettings();
    $dockerApiSettings = $this->sodaScsServiceHelpers->initDockerApiSettings();
    $dockerRunServiceSettings = $this->sodaScsServiceHelpers->initDockerRunServiceSettings();

    $route =
      // https://portainer.example.com
      $portainerServiceSettings['host'] .
      // /api/endpoints
      $portainerServiceSettings['baseUrl'] .
      // /{endpointId}/docker
      str_replace('{endpointId}', $portainerServiceSettings['endpointId'], $dockerApiSettings['baseUrl']) .
      // /containers
      $dockerRunServiceSettings['baseUrl'] .
      // /create
      $dockerRunServiceSettings['createUrl'];

    // Add name query parameter if specified.
    $query = [];
    if (!empty($requestParams['name'])) {
      $query['name'] = $requestParams['name'];
    }

    // Build container configuration.
    $containerConfig = [
      'Image' => $requestParams['image'],
      'Cmd' => $requestParams['cmd'] ?? NULL,
      'Entrypoint' => $requestParams['entrypoint'] ?? NULL,
      'Env' => $requestParams['env'] ?? [],
      'ExposedPorts' => $requestParams['exposedPorts'] ?? NULL,
      'Tty' => $requestParams['tty'] ?? FALSE,
      'OpenStdin' => $requestParams['openStdin'] ?? FALSE,
      'StdinOnce' => $requestParams['stdinOnce'] ?? FALSE,
      'WorkingDir' => $requestParams['workingDir'] ?? '',
      'Volumes' => $requestParams['volumes'] ?? NULL,
      'User' => $requestParams['user'] ?? NULL,
    ];

    // Host configuration if provided.
    if (!empty($requestParams['hostConfig'])) {
      $containerConfig['HostConfig'] = $requestParams['hostConfig'];
    }

    // Clean up null values.
    $containerConfig = array_filter($containerConfig, function ($value) {
      return $value !== NULL;
    });

    return [
      'method' => 'POST',
      'route' => $route,
      'headers' => [
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
        'X-API-Key' => $portainerServiceSettings['authenticationToken'],
      ],
      'query' => !empty($query) ? $query : NULL,
      'body' => json_encode($containerConfig),
      // Not sent; makeRequest() pulls it when Docker does not have it.
      'image' => $requestParams['image'],
    ];
  }

  /**
   * Builds the start container request for the Docker container API.
   *
   * @param array $requestParams
   *   The request parameters.
   *
   * @return array
   *   The start request.
   *
   * @throws \Drupal\Core\TypedData\Exception\MissingDataException
   */
  public function buildStartRequest(array $requestParams): array {
    // Initialize settings.
    $portainerServiceSettings = $this->sodaScsServiceHelpers->initPortainerServiceSettings();
    $dockerApiSettings = $this->sodaScsServiceHelpers->initDockerApiSettings();
    $dockerRunServiceSettings = $this->sodaScsServiceHelpers->initDockerRunServiceSettings();

    $requestParams['routeParams']['endpointId'] = $portainerServiceSettings['endpointId'];

    $route =
      // https://portainer.example.com
      $portainerServiceSettings['host'] .
      // /api/endpoints
      $portainerServiceSettings['baseUrl'] .
      // /{endpointId}/docker
      $dockerApiSettings['baseUrl'] .
      // /containers
      $dockerRunServiceSettings['baseUrl'] .
      // /{containerId}/start
      $dockerRunServiceSettings['startUrl'];

    // Replace any route parameters.
    if (!empty($requestParams['routeParams'])) {
      foreach ($requestParams['routeParams'] as $key => $value) {
        $route = str_replace('{' . $key . '}', $value, $route);
      }
    }

    // Add query parameters if they exist.
    if (!empty($requestParams['queryParams'])) {
      $route .= '?' . http_build_query($requestParams['queryParams']);
    }

    return [
      'method' => 'POST',
      'route' => $route,
      'headers' => [
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
        'X-API-Key' => $portainerServiceSettings['authenticationToken'],
      ],
    ];
  }

  /**
   * Builds the stop container request for the Docker container API.
   *
   * @param array $requestParams
   *   The request parameters.
   *
   * @return array
   *   The stop request.
   *
   * @throws \Drupal\Core\TypedData\Exception\MissingDataException
   */
  public function buildStopRequest(array $requestParams): array {
    // Initialize settings.
    $portainerServiceSettings = $this->sodaScsServiceHelpers->initPortainerServiceSettings();
    $dockerApiSettings = $this->sodaScsServiceHelpers->initDockerApiSettings();
    $dockerRunServiceSettings = $this->sodaScsServiceHelpers->initDockerRunServiceSettings();

    $requestParams['routeParams']['endpointId'] = $portainerServiceSettings['endpointId'];

    // Set timeout for request and container stop before force stop.
    $requestParams['timeout'] ??= 30;
    $requestParams['queryParams']['t'] = $requestParams['timeout'];

    $route =
      // https://portainer.example.com
      $portainerServiceSettings['host'] .
      // /api/endpoints
      $portainerServiceSettings['baseUrl'] .
      // /{endpointId}/docker
      $dockerApiSettings['baseUrl'] .
      // /containers/
      $dockerRunServiceSettings['baseUrl'] .
      // /{containerId}/stop
      $dockerRunServiceSettings['stopUrl'];

    // Replace any route parameters.
    if (!empty($requestParams['routeParams'])) {
      foreach ($requestParams['routeParams'] as $key => $value) {
        $route = str_replace('{' . $key . '}', $value, $route);
      }
    }

    if (!empty($requestParams['queryParams'])) {
      $route .= '?' . http_build_query($requestParams['queryParams']);
    }

    return [
      'method' => 'POST',
      'route' => $route,
      'headers' => [
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
        'X-API-Key' => $portainerServiceSettings['authenticationToken'],
      ],
    ];
  }

  /**
   * Builds the inspect image request for the Docker image API.
   *
   * @param string $imageId
   *   The image ID (sha256:…) or reference.
   *
   * @return array
   *   The inspect request.
   */
  public function buildImageInspectRequest(string $imageId): array {
    $portainerServiceSettings = $this->sodaScsServiceHelpers->initPortainerServiceSettings();
    $dockerApiSettings = $this->sodaScsServiceHelpers->initDockerApiSettings();

    // https://portainer.example.com/api/endpoints/{endpointId}/docker/images/{id}/json.
    $route = $portainerServiceSettings['host']
      . $portainerServiceSettings['baseUrl']
      . str_replace('{endpointId}', (string) $portainerServiceSettings['endpointId'], $dockerApiSettings['baseUrl'])
      . '/images/' . rawurlencode($imageId) . '/json';

    return [
      'method' => 'GET',
      'route' => $route,
      'headers' => [
        'Accept' => 'application/json',
        'X-API-Key' => $portainerServiceSettings['authenticationToken'],
      ],
    ];
  }

  /**
   * Builds the Docker API request that pulls an image.
   *
   * @param string $image
   *   Image reference, e.g. alpine:latest or registry:5000/name:tag.
   *
   * @return array
   *   The pull request.
   */
  public function buildImagePullRequest(string $image): array {
    $portainerServiceSettings = $this->sodaScsServiceHelpers->initPortainerServiceSettings();
    $dockerApiSettings = $this->sodaScsServiceHelpers->initDockerApiSettings();
    [$name, $tag] = self::splitImageReference($image);

    // https://portainer.example.com/api/endpoints/{endpointId}/docker/images/create.
    $route = $portainerServiceSettings['host']
      . $portainerServiceSettings['baseUrl']
      . str_replace('{endpointId}', (string) $portainerServiceSettings['endpointId'], $dockerApiSettings['baseUrl'])
      . '/images/create';

    return [
      'method' => 'POST',
      'route' => $route,
      'headers' => [
        'Accept' => 'application/json',
        'X-API-Key' => $portainerServiceSettings['authenticationToken'],
      ],
      'query' => ['fromImage' => $name, 'tag' => $tag],
      'timeout' => self::IMAGE_PULL_TIMEOUT_SECONDS,
    ];
  }

  /**
   * Builds the request for the last lines of a container's output.
   *
   * @param string $containerId
   *   The container ID.
   * @param int $tail
   *   Number of lines from the end.
   *
   * @return array
   *   The logs request.
   */
  public function buildLogsRequest(string $containerId, int $tail): array {
    $portainerServiceSettings = $this->sodaScsServiceHelpers->initPortainerServiceSettings();
    $dockerApiSettings = $this->sodaScsServiceHelpers->initDockerApiSettings();
    $dockerRunServiceSettings = $this->sodaScsServiceHelpers->initDockerRunServiceSettings();

    // https://portainer.example.com/api/endpoints/{endpointId}/docker/containers/{id}/logs.
    $route = $portainerServiceSettings['host']
      . $portainerServiceSettings['baseUrl']
      . str_replace('{endpointId}', (string) $portainerServiceSettings['endpointId'], $dockerApiSettings['baseUrl'])
      . $dockerRunServiceSettings['baseUrl']
      . '/' . rawurlencode($containerId) . '/logs';

    return [
      'method' => 'GET',
      'route' => $route,
      'headers' => [
        'X-API-Key' => $portainerServiceSettings['authenticationToken'],
      ],
      'query' => ['stdout' => '1', 'stderr' => '1', 'tail' => (string) $tail],
      'timeout' => 30,
    ];
  }

  /**
   * Turns Docker's multiplexed log stream into plain text.
   *
   * Without a TTY each chunk has an 8-byte header: stream type (1 stdout,
   * 2 stderr), three zero bytes and the big-endian payload length. Output
   * that does not start with such a header is returned as it is.
   */
  public static function demultiplexLogs(string $raw): string {
    $text = '';
    $offset = 0;
    $length = strlen($raw);
    while ($offset + 8 <= $length) {
      $header = unpack('Ctype/x3/Nsize', substr($raw, $offset, 8));
      if (!in_array($header['type'], [0, 1, 2], TRUE) || $offset + 8 + $header['size'] > $length) {
        return $offset === 0 ? $raw : $text;
      }
      $text .= substr($raw, $offset + 8, $header['size']);
      $offset += 8 + $header['size'];
    }
    return $offset === 0 ? $raw : $text;
  }

  /**
   * Splits an image reference into name and tag (default "latest").
   *
   * A colon before the last slash belongs to a registry port.
   *
   * @return array{0: string, 1: string}
   *   Name and tag.
   */
  public static function splitImageReference(string $image): array {
    $image = (string) preg_replace('/@.*$/', '', $image);
    $colon = strrpos($image, ':');
    if ($colon === FALSE || $colon < (int) strrpos($image, '/')) {
      return [$image, 'latest'];
    }
    return [substr($image, 0, $colon), substr($image, $colon + 1)];
  }

  /**
   * Whether a failed containers/create says the image is not on the host.
   */
  public static function isMissingImageError(array $response): bool {
    return (int) ($response['statusCode'] ?? 0) === 404
      && str_contains((string) ($response['error'] ?? ''), 'No such image');
  }

  /**
   * The error a successful (200) pull reports inside its progress stream.
   *
   * Docker answers images/create with 200 and streams JSON lines; a failed
   * pull ends with a line {"error": "…"}.
   *
   * @return string|null
   *   The error, or NULL when the pull finished.
   */
  public static function pullStreamError(array $response): ?string {
    $body = $response['data']['portainerResponse'] ?? NULL;
    $text = is_object($body) && method_exists($body, 'getBody') ? (string) $body->getBody() : '';
    foreach (preg_split('/\R/', $text) ?: [] as $line) {
      $message = json_decode($line, TRUE);
      if (is_array($message) && !empty($message['error'])) {
        return (string) $message['error'];
      }
    }
    return NULL;
  }

  /**
   * Builds the inspect container request for the Docker container API.
   *
   * @param array $requestParams
   *   The request parameters.
   *
   * @return array
   *   The inspect request.
   *
   * @throws \Drupal\Core\TypedData\Exception\MissingDataException
   */
  public function buildInspectRequest(array $requestParams): array {
    // Initialize settings.
    $portainerServiceSettings = $this->sodaScsServiceHelpers->initPortainerServiceSettings();
    $dockerApiSettings = $this->sodaScsServiceHelpers->initDockerApiSettings();
    $dockerRunServiceSettings = $this->sodaScsServiceHelpers->initDockerRunServiceSettings();

    $requestParams['routeParams']['endpointId'] = $portainerServiceSettings['endpointId'];

    $route =
      // https://portainer.example.com
      $portainerServiceSettings['host'] .
      // /api/endpoints
      $portainerServiceSettings['baseUrl'] .
      // /{endpointId}/docker
      $dockerApiSettings['baseUrl'] .
      // /containers
      $dockerRunServiceSettings['baseUrl'] .
      // /{containerId}/json
      $dockerRunServiceSettings['readOneUrl'];

    // Replace any route parameters.
    if (!empty($requestParams['routeParams'])) {
      foreach ($requestParams['routeParams'] as $key => $value) {
        $route = str_replace('{' . $key . '}', $value, $route);
      }
    }

    // Add query parameters if they exist.
    if (!empty($requestParams['queryParams'])) {
      $route .= '?' . http_build_query($requestParams['queryParams']);
    }

    return [
      'method' => 'GET',
      'route' => $route,
      'headers' => [
        'Accept' => 'application/json',
        'X-API-Key' => $portainerServiceSettings['authenticationToken'],
      ],
    ];
  }

  /**
   * Builds the remove container request for the Docker container API.
   *
   * @param array $requestParams
   *   The request parameters.
   *   - array queryParams: The query parameters.
   *     - bool force: Force the removal of the container.
   *     - bool v: Remove volumes associated with the container.
   *     - bool link: Remove the specified link associated with the container.
   *   - array routeParams: The route parameters.
   *     - string containerId: The container ID.
   *
   * @return array
   *   The remove request.
   *
   * @throws \Drupal\Core\TypedData\Exception\MissingDataException
   */
  public function buildRemoveRequest(array $requestParams): array {
    // Initialize settings.
    $portainerServiceSettings = $this->sodaScsServiceHelpers->initPortainerServiceSettings();
    $dockerApiSettings = $this->sodaScsServiceHelpers->initDockerApiSettings();
    $dockerRunServiceSettings = $this->sodaScsServiceHelpers->initDockerRunServiceSettings();

    $requestParams['routeParams']['endpointId'] = $portainerServiceSettings['endpointId'];

    $route =
      // https://portainer.example.com
      $portainerServiceSettings['host'] .
      // /api/endpoints
      $portainerServiceSettings['baseUrl'] .
      // /{endpointId}/docker
      $dockerApiSettings['baseUrl'] .
      // /containers/
      $dockerRunServiceSettings['baseUrl'] .
      // /{containerId}
      $dockerRunServiceSettings['removeUrl'];

    // Replace any route parameters.
    if (!empty($requestParams['routeParams'])) {
      foreach ($requestParams['routeParams'] as $key => $value) {
        $route = str_replace('{' . $key . '}', $value, $route);
      }
    }

    // Add query parameters if they exist.
    if (!empty($requestParams['queryParams'])) {
      $route .= '?' . http_build_query($requestParams['queryParams']);
    }

    return [
      'method' => 'DELETE',
      'route' => $route,
      'headers' => [
        'Accept' => 'application/json',
        'X-API-Key' => $portainerServiceSettings['authenticationToken'],
      ],
    ];
  }

}
