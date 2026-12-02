<?php

declare(strict_types=1);

namespace Drupal\soda_scs_manager\Helpers;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\soda_scs_manager\Entity\SodaScsProjectInterface;
use Drupal\soda_scs_manager\Exception\SodaScsOntologyImportsException;
use Drupal\soda_scs_manager\RequestActions\SodaScsWebprotegeServiceActions;
use Drupal\soda_scs_manager\ValueObject\SodaScsResult;
use Drupal\user\UserInterface;
use GuzzleHttp\ClientInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Provisions WebProtégé ontology projects for SCS projects.
 */
class SodaScsWebprotegeHelpers {

  use StringTranslationTrait;

  /**
   * Default Classes perspective used in WebProtégé project URLs.
   */
  public const CLASSES_PERSPECTIVE_ID = '69df8fa8-4f84-499e-9341-28eb5085c40b';

  /**
   * Commit message of the first revision the manager writes.
   *
   * Not translated: it stays in the project history, and the reconcile
   * command recognizes the revision by it.
   */
  public const INITIAL_REVISION_MESSAGE = 'Initial revision created by the SCS Manager';

  /**
   * WebProtégé OIDC login endpoint (see OidcAuthServlet in the webprotege repo).
   */
  private const OIDC_LOGIN_PATH = '/webprotege/oidc/login';

  /**
   * Seconds an uploaded ontology may take, imports included.
   *
   * Below nginx's fastcgi_read_timeout (300 s), so the user gets a message
   * instead of a gateway timeout while WebProtégé is still busy.
   */
  private const ONTOLOGY_IMPORT_TIMEOUT = 240;

  /**
   * Smallest document whose axiom makes WebProtégé write a first revision.
   *
   * A project created through the API has no ontology and no revision, so it
   * cannot be downloaded. Declaring the built-in rdfs:label changes no
   * meaning but creates the project ontology and revision 1.
   */
  private const INITIAL_REVISION_DOCUMENT = "Prefix(rdfs:=<http://www.w3.org/2000/01/rdf-schema#>)\nOntology(\nDeclaration(AnnotationProperty(rdfs:label))\n)\n";

  /**
   * UUID pattern used by WebProtégé project ids.
   */
  private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

  /**
   * Constructs the helper.
   */
  public function __construct(
    #[Autowire(service: 'soda_scs_manager.webprotege_service.actions')]
    protected SodaScsWebprotegeServiceActions $webprotegeServiceActions,
    LoggerChannelFactoryInterface $loggerFactory,
    #[Autowire(service: 'soda_scs_manager.ontology_import_inspector')]
    protected SodaScsOntologyImportInspector $ontologyImportInspector,
  ) {
    $this->logger = $loggerFactory->get('soda_scs_manager');
  }

  /**
   * Logger channel.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected LoggerChannelInterface $logger;

  /**
   * Maps a Drupal/Keycloak account name to a WebProtégé UserId.
   *
   * Mirrors OidcSsoUserProvisioner.sanitizeUserName().
   */
  public static function sanitizeUserName(string $raw): string {
    $trimmed = strtolower(trim($raw));
    if ($trimmed === '') {
      return '';
    }

    $sanitized = '';
    $length = strlen($trimmed);
    for ($i = 0; $i < $length; $i++) {
      $char = $trimmed[$i];
      if (
        ($char >= 'a' && $char <= 'z')
        || ($char >= '0' && $char <= '9')
        || $char === '_'
        || $char === '-'
        || $char === '.'
      ) {
        $sanitized .= $char;
      }
      else {
        $sanitized .= '_';
      }
    }

    if (strlen($sanitized) > 200) {
      $sanitized = substr($sanitized, 0, 200);
    }

    return $sanitized;
  }

  /**
   * Builds the public WebProtégé hash URL for a project or the project list.
   */
  public static function buildProjectHashUrl(string $publicHost, ?string $projectUuid): string {
    return self::normalizeHost($publicHost) . '/WebProtege.jsp#' . self::placeToken($projectUuid);
  }

  /**
   * Builds a WebProtégé URL that opens the project after Keycloak sign-in.
   *
   * The hash fragment of a plain project URL is lost during the OIDC
   * redirect, so signed-out users would land on the project list. The OIDC
   * login endpoint keeps the place in {@code return_to} and skips the IdP
   * round trip for users who are already signed in.
   */
  public static function buildProjectLoginUrl(string $publicHost, ?string $projectUuid): string {
    return self::normalizeHost($publicHost) . self::OIDC_LOGIN_PATH . '?' . http_build_query([
      'return_to' => self::placeToken($projectUuid),
    ]);
  }

  /**
   * Whether WebProtégé serves its OIDC login endpoint.
   *
   * The endpoint exists only when WebProtégé has OIDC enabled; it then
   * redirects to Keycloak (or, with a session, back into WebProtégé).
   *
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client.
   * @param string $baseUrl
   *   A WebProtégé base URL the Manager can reach (internal or public).
   * @param float $timeoutSeconds
   *   Connect and request timeout.
   *
   * @return array{enabled: bool|null, reason: string}
   *   'enabled' is TRUE for a redirect, FALSE for a 404 and NULL when the
   *   answer says neither; only then 'reason' says why (request error or
   *   status).
   */
  public static function probeOidcLogin(ClientInterface $httpClient, string $baseUrl, float $timeoutSeconds = 3.0): array {
    if ($baseUrl === '') {
      return ['enabled' => NULL, 'reason' => 'no WebProtégé URL is configured'];
    }
    try {
      $response = $httpClient->request('GET', self::normalizeHost($baseUrl) . self::OIDC_LOGIN_PATH, [
        'allow_redirects' => FALSE,
        'connect_timeout' => $timeoutSeconds,
        'http_errors'     => FALSE,
        'timeout'         => $timeoutSeconds,
      ]);
    }
    catch (\Throwable $e) {
      return ['enabled' => NULL, 'reason' => 'the request failed: ' . $e->getMessage()];
    }
    $statusCode = $response->getStatusCode();
    if ($statusCode >= 300 && $statusCode < 400) {
      return ['enabled' => TRUE, 'reason' => ''];
    }
    if ($statusCode === 404) {
      return ['enabled' => FALSE, 'reason' => ''];
    }
    return ['enabled' => NULL, 'reason' => 'it answered HTTP ' . $statusCode];
  }

  /**
   * WebProtégé place token of a project's Classes perspective or the list.
   */
  private static function placeToken(?string $projectUuid): string {
    if (is_string($projectUuid) && preg_match(self::UUID_PATTERN, $projectUuid)) {
      return 'projects/' . strtolower($projectUuid) . '/perspectives/' . self::CLASSES_PERSPECTIVE_ID;
    }
    return 'projects/list';
  }

  /**
   * Trims the host and adds https:// when no scheme is given.
   */
  private static function normalizeHost(string $publicHost): string {
    $host = rtrim($publicHost, '/');
    if ($host !== '' && !preg_match('#^https?://#i', $host)) {
      $host = 'https://' . $host;
    }
    return $host;
  }

  /**
   * Reads a WebProtégé project UUID from a create response body or Location header.
   */
  public static function extractProjectId(?array $payload, ?string $locationHeader = NULL): ?string {
    $candidates = [
      $payload['_id'] ?? NULL,
      $payload['projectId'] ?? NULL,
    ];
    if (is_array($payload['projectId'] ?? NULL)) {
      $candidates[] = $payload['projectId']['id'] ?? NULL;
    }
    foreach ($candidates as $candidate) {
      if (is_string($candidate) && preg_match(self::UUID_PATTERN, $candidate)) {
        return strtolower($candidate);
      }
    }

    if (is_string($locationHeader) && preg_match('/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(?:\/)?$/i', $locationHeader, $matches)) {
      return strtolower($matches[1]);
    }

    return NULL;
  }

  /**
   * Creates a WebProtégé ontology project for the SCS project and stores the UUID.
   */
  public function createOntologyProject(SodaScsProjectInterface $project): SodaScsResult {
    $existingId = trim((string) ($project->get('webprotegeProjectId')->value ?? ''));
    if ($existingId !== '') {
      return SodaScsResult::success(
        data: ['webprotegeProjectId' => $existingId],
        message: (string) $this->t('WebProtégé project already linked for @project.', [
          '@project' => $project->label(),
        ]),
      );
    }

    $owner = $project->getOwner();
    if (!$owner instanceof UserInterface) {
      return SodaScsResult::failure(
        'Project owner is missing.',
        (string) $this->t('Could not create a WebProtégé project for @project.', [
          '@project' => $project->label(),
        ]),
      );
    }

    $ownerUserId = self::sanitizeUserName($owner->getAccountName());
    if ($ownerUserId === '' || $ownerUserId === 'guest') {
      return SodaScsResult::failure(
        'Could not map the project owner to a WebProtégé user id.',
        (string) $this->t('Could not create a WebProtégé project for @project.', [
          '@project' => $project->label(),
        ]),
      );
    }

    $description = trim((string) ($project->get('description')->value ?? ''));
    if ($description === '') {
      $description = 'SCS project ' . $project->id();
    }

    $request = $this->webprotegeServiceActions->buildCreateRequest([
      'body' => [
        'projectOwner' => $ownerUserId,
        'displayName' => (string) $project->label(),
        'langTag' => $this->langTagForProject($project),
        'description' => $description,
      ],
    ]);
    $response = $this->webprotegeServiceActions->makeRequest($request);
    if (empty($response['success'])) {
      $error = (string) ($response['error'] ?? 'WebProtégé create failed.');
      $this->logger->error('Failed to create WebProtégé project for SCS project @project: @error', [
        '@project' => $project->label(),
        '@error' => $error,
      ]);
      return SodaScsResult::failure(
        $error,
        (string) $this->t('Could not create a WebProtégé project for @project.', [
          '@project' => $project->label(),
        ]),
        FALSE,
      );
    }

    $payload = $this->decodeResponseBody($response);
    $location = NULL;
    $rawResponse = $response['data']['webprotegeResponse'] ?? NULL;
    if (is_object($rawResponse) && method_exists($rawResponse, 'getHeaderLine')) {
      $location = $rawResponse->getHeaderLine('Location');
    }
    $projectId = self::extractProjectId($payload, $location !== '' ? $location : NULL);
    if ($projectId === NULL) {
      return SodaScsResult::failure(
        'WebProtégé create response did not include a project id.',
        (string) $this->t('Could not create a WebProtégé project for @project.', [
          '@project' => $project->label(),
        ]),
      );
    }

    $project->set('webprotegeProjectId', $projectId);
    $project->save();

    // The project stays linked: the next sync or download retries this.
    $initialRevision = $this->ensureInitialRevision($project);
    if (!$initialRevision->success) {
      $this->logger->warning('WebProtégé project @id of SCS project @project has no revision yet: @error', [
        '@error'   => (string) $initialRevision->error,
        '@id'      => $projectId,
        '@project' => $project->id(),
      ]);
    }

    $this->syncMemberEditAccess($project);

    return SodaScsResult::success(
      data: ['webprotegeProjectId' => $projectId],
      message: (string) $this->t('Created WebProtégé project for @project.', [
        '@project' => $project->label(),
      ]),
    );
  }

  /**
   * Ensures a WebProtégé project exists and members have EDIT.
   *
   * Idempotent: safe to re-run here and later on scs-prime. Creates the
   * ontology project when {@code webprotegeProjectId} is empty, then grants
   * EDIT to current members (the owner is skipped).
   */
  public function syncOntologyProject(SodaScsProjectInterface $project): SodaScsResult {
    $alreadyLinked = $this->linkedProjectId($project) !== NULL;
    $create = $this->createOntologyProject($project);
    if (!$create->success) {
      return $create;
    }

    // A new project got its first revision in createOntologyProject().
    // Members are synced even when this fails, and the failure is returned
    // afterwards.
    $initialRevision = $alreadyLinked ? $this->ensureInitialRevision($project) : NULL;

    $members = $this->syncMemberEditAccess($project);
    if ($initialRevision !== NULL && !$initialRevision->success) {
      return $initialRevision;
    }
    $failedMembers = [];
    foreach ($members as $row) {
      if (empty($row['success'])) {
        $failedMembers[] = $row;
      }
    }

    $projectId = (string) ($create->data['webprotegeProjectId'] ?? $this->linkedProjectId($project) ?? '');
    $message = $alreadyLinked
      ? (string) $this->t('Synced WebProtégé members for @project.', [
        '@project' => $project->label(),
      ])
      : (string) $create->message;

    if ($failedMembers !== []) {
      return SodaScsResult::failure(
        'Failed to grant WebProtégé EDIT to one or more members.',
        $message,
        FALSE,
      );
    }

    return SodaScsResult::success(
      data: [
        'alreadyLinked' => $alreadyLinked,
        'webprotegeProjectId' => $projectId,
        'members' => $members,
      ],
      message: $message,
    );
  }

  /**
   * Grants EDIT on the linked WebProtégé project to a user.
   */
  public function grantEdit(SodaScsProjectInterface $project, UserInterface $user): SodaScsResult {
    $projectId = $this->linkedProjectId($project);
    if ($projectId === NULL) {
      return SodaScsResult::success(
        data: ['skipped' => TRUE],
        message: (string) $this->t('No WebProtégé project is linked yet.'),
      );
    }

    if ((int) $project->getOwnerId() === (int) $user->id()) {
      return SodaScsResult::success(
        data: ['skipped' => TRUE],
        message: (string) $this->t('Project owner already manages the WebProtégé project.'),
      );
    }

    $userName = self::sanitizeUserName($user->getAccountName());
    if ($userName === '' || $userName === 'guest') {
      return SodaScsResult::failure(
        'Could not map the user to a WebProtégé user id.',
        (string) $this->t('Could not grant WebProtégé access to @user.', [
          '@user' => $user->getDisplayName(),
        ]),
      );
    }

    $request = $this->webprotegeServiceActions->buildUpdateRequest([
      'routeParams' => [
        'projectId' => $projectId,
        'userName' => $userName,
      ],
      'body' => ['permission' => 'EDIT'],
    ]);
    $response = $this->webprotegeServiceActions->makeRequest($request);
    if (empty($response['success'])) {
      $error = (string) ($response['error'] ?? 'WebProtégé collaborator update failed.');
      $this->logger->error('Failed to grant WebProtégé EDIT to @user on project @project: @error', [
        '@user' => $user->getAccountName(),
        '@project' => $project->label(),
        '@error' => $error,
      ]);
      return SodaScsResult::failure(
        $error,
        (string) $this->t('Could not grant WebProtégé access to @user.', [
          '@user' => $user->getDisplayName(),
        ]),
        FALSE,
      );
    }

    return SodaScsResult::success(
      data: ['userName' => $userName],
      message: (string) $this->t('Granted WebProtégé edit access to @user.', [
        '@user' => $user->getDisplayName(),
      ]),
    );
  }

  /**
   * Revokes WebProtégé access for a user. The owner is never revoked.
   */
  public function revokeAccess(SodaScsProjectInterface $project, UserInterface $user): SodaScsResult {
    $projectId = $this->linkedProjectId($project);
    if ($projectId === NULL) {
      return SodaScsResult::success(
        data: ['skipped' => TRUE],
        message: (string) $this->t('No WebProtégé project is linked yet.'),
      );
    }

    if ((int) $project->getOwnerId() === (int) $user->id()) {
      return SodaScsResult::success(
        data: ['skipped' => TRUE],
        message: (string) $this->t('Project owner WebProtégé access is not revoked.'),
      );
    }

    $userName = self::sanitizeUserName($user->getAccountName());
    if ($userName === '' || $userName === 'guest') {
      return SodaScsResult::failure(
        'Could not map the user to a WebProtégé user id.',
        (string) $this->t('Could not revoke WebProtégé access from @user.', [
          '@user' => $user->getDisplayName(),
        ]),
      );
    }

    $request = $this->webprotegeServiceActions->buildDeleteRequest([
      'type' => 'collaborator',
      'routeParams' => [
        'projectId' => $projectId,
        'userName' => $userName,
      ],
    ]);
    $response = $this->webprotegeServiceActions->makeRequest($request);
    if (empty($response['success'])) {
      $error = (string) ($response['error'] ?? 'WebProtégé collaborator delete failed.');
      $this->logger->error('Failed to revoke WebProtégé access from @user on project @project: @error', [
        '@user' => $user->getAccountName(),
        '@project' => $project->label(),
        '@error' => $error,
      ]);
      return SodaScsResult::failure(
        $error,
        (string) $this->t('Could not revoke WebProtégé access from @user.', [
          '@user' => $user->getDisplayName(),
        ]),
        FALSE,
      );
    }

    return SodaScsResult::success(
      data: ['userName' => $userName],
      message: (string) $this->t('Revoked WebProtégé access from @user.', [
        '@user' => $user->getDisplayName(),
      ]),
    );
  }

  /**
   * Moves the linked WebProtégé project to trash.
   */
  public function trashOntologyProject(SodaScsProjectInterface $project): SodaScsResult {
    $projectId = $this->linkedProjectId($project);
    if ($projectId === NULL) {
      return SodaScsResult::success(
        data: ['removed' => FALSE],
        message: (string) $this->t('No WebProtégé project is linked for @project.', [
          '@project' => $project->label(),
        ]),
      );
    }

    $request = $this->webprotegeServiceActions->buildDeleteRequest([
      'type' => 'project',
      'routeParams' => ['projectId' => $projectId],
    ]);
    $response = $this->webprotegeServiceActions->makeRequest($request);
    if (empty($response['success'])) {
      $error = (string) ($response['error'] ?? 'WebProtégé trash failed.');
      $this->logger->error('Failed to trash WebProtégé project @id for SCS project @project: @error', [
        '@id' => $projectId,
        '@project' => $project->label(),
        '@error' => $error,
      ]);
      return SodaScsResult::failure(
        $error,
        (string) $this->t('Could not delete the WebProtégé project for @project.', [
          '@project' => $project->label(),
        ]),
        FALSE,
      );
    }

    return SodaScsResult::success(
      data: ['removed' => TRUE, 'webprotegeProjectId' => $projectId],
      message: (string) $this->t('Moved the WebProtégé project for @project to trash.', [
        '@project' => $project->label(),
      ]),
    );
  }

  /**
   * Deletes the local WebProtégé account of a Drupal user.
   *
   * Ontology projects are not removed here. Missing accounts are a success.
   * The endpoint exists in the SCS WebProtégé fork; an older image answers
   * 404 until it is rebuilt.
   */
  public function deleteUserAccount(UserInterface $user): SodaScsResult {
    $userName = self::sanitizeUserName($user->getAccountName());
    if ($userName === '' || $userName === 'guest') {
      return SodaScsResult::failure(
        'Could not map the user to a WebProtégé user id.',
        (string) $this->t('Could not delete the WebProtégé account of @user.', [
          '@user' => $user->getDisplayName(),
        ]),
      );
    }

    $request = $this->webprotegeServiceActions->buildDeleteRequest([
      'type' => 'user',
      'routeParams' => ['userName' => $userName],
    ]);
    $response = $this->webprotegeServiceActions->makeRequest($request);
    $statusCode = (int) ($response['statusCode'] ?? 0);
    if (!empty($response['success']) || $statusCode === 404) {
      return SodaScsResult::success(
        data: ['userName' => $userName],
        message: (string) $this->t('Deleted the WebProtégé account of @user.', [
          '@user' => $user->getDisplayName(),
        ]),
      );
    }

    $error = (string) ($response['error'] ?? 'WebProtégé user delete failed.');
    $this->logger->error('Failed to delete WebProtégé account of @user: @error', [
      '@user' => $user->getAccountName(),
      '@error' => $error,
    ]);
    return SodaScsResult::failure(
      $error,
      (string) $this->t('Could not delete the WebProtégé account of @user.', [
        '@user' => $user->getDisplayName(),
      ]),
      FALSE,
    );
  }

  /**
   * Loads the details (createdAt, modifiedAt, …) of the linked WebProtégé project.
   *
   * @return \Drupal\soda_scs_manager\ValueObject\SodaScsResult
   *   On success, data has webprotegeProjectId and details (decoded JSON).
   */
  public function getProjectDetails(SodaScsProjectInterface $project): SodaScsResult {
    $projectId = $this->linkedProjectId($project);
    if ($projectId === NULL) {
      return SodaScsResult::failure(
        'No WebProtégé project is linked.',
        (string) $this->t('No WebProtégé project is linked for @project.', [
          '@project' => $project->label(),
        ]),
        FALSE,
      );
    }

    $request = $this->webprotegeServiceActions->buildGetRequest([
      'routeParams' => ['projectId' => $projectId],
    ]);
    $response = $this->webprotegeServiceActions->makeRequest($request);
    $details = empty($response['success']) ? NULL : $this->decodeResponseBody($response);
    if ($details === NULL) {
      return SodaScsResult::failure(
        (string) ($response['error'] ?? '') ?: 'WebProtégé project details could not be read.',
        (string) $this->t('Could not read the WebProtégé project for @project.', [
          '@project' => $project->label(),
        ]),
        FALSE,
      );
    }

    return SodaScsResult::success(
      data: [
        'webprotegeProjectId' => $projectId,
        'details' => $details,
      ],
      message: (string) $this->t('Read WebProtégé project details for @project.', [
        '@project' => $project->label(),
      ]),
    );
  }

  /**
   * Gives the linked WebProtégé project the project's current label.
   *
   * WebProtégé gets the name only at creation. Its API changes the display
   * name only together with all project settings, so the settings are read
   * and written back with the new name. They stay JSON objects (not PHP
   * arrays) on the way, so empty objects are not sent as lists.
   *
   * @return \Drupal\soda_scs_manager\ValueObject\SodaScsResult
   *   Success also when no project is linked or the name is already right.
   */
  public function renameOntologyProject(SodaScsProjectInterface $project): SodaScsResult {
    $projectId = $this->linkedProjectId($project);
    $label = (string) $project->label();
    if ($projectId === NULL || $label === '') {
      return SodaScsResult::success(data: [], message: 'No WebProtégé project is linked.');
    }

    $read = $this->webprotegeServiceActions->makeRequest(
      $this->webprotegeServiceActions->buildGetSettingsRequest($projectId)
    );
    $settings = empty($read['success']) ? NULL : self::decodeSettings($read);
    if ($settings === NULL) {
      return SodaScsResult::failure(
        error: 'WebProtégé settings of project ' . $projectId . ' could not be read: ' . (string) ($read['error'] ?? ''),
        message: (string) $this->t('Could not rename the WebProtégé project of @project.', ['@project' => $label]),
      );
    }
    if (($settings->projectSettings->displayName ?? NULL) === $label) {
      return SodaScsResult::success(data: [], message: 'The WebProtégé project already has this name.');
    }

    $settings->projectSettings->displayName = $label;
    $written = $this->webprotegeServiceActions->makeRequest(
      $this->webprotegeServiceActions->buildSetSettingsRequest($projectId, (string) json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
    );
    if (empty($written['success'])) {
      return SodaScsResult::failure(
        error: 'WebProtégé project ' . $projectId . ' could not be renamed: ' . (string) ($written['error'] ?? ''),
        message: (string) $this->t('Could not rename the WebProtégé project of @project.', ['@project' => $label]),
      );
    }
    return SodaScsResult::success(
      data: ['webprotegeProjectId' => $projectId],
      message: (string) $this->t('Renamed the WebProtégé project of @project.', ['@project' => $label]),
    );
  }

  /**
   * AllProjectSettings from a response, as objects, or NULL.
   */
  public static function decodeSettings(array $response): ?object {
    $rawResponse = $response['data']['webprotegeResponse'] ?? NULL;
    if (!is_object($rawResponse) || !method_exists($rawResponse, 'getBody')) {
      return NULL;
    }
    $decoded = json_decode((string) $rawResponse->getBody());
    return is_object($decoded) && isset($decoded->projectSettings) && is_object($decoded->projectSettings) ? $decoded : NULL;
  }

  /**
   * Lists the revisions of the linked WebProtégé project.
   *
   * A project nobody has edited has no revisions.
   *
   * @return \Drupal\soda_scs_manager\ValueObject\SodaScsResult
   *   On success, data has webprotegeProjectId, count, and latest (the last
   *   revision as returned by WebProtégé, or NULL).
   */
  public function listRevisions(SodaScsProjectInterface $project): SodaScsResult {
    $projectId = $this->linkedProjectId($project);
    if ($projectId === NULL) {
      return SodaScsResult::failure(
        'No WebProtégé project is linked.',
        (string) $this->t('No WebProtégé project is linked for @project.', [
          '@project' => $project->label(),
        ]),
        FALSE,
      );
    }

    $request = $this->webprotegeServiceActions->buildGetRequest([
      'type' => 'revisions',
      'routeParams' => ['projectId' => $projectId],
    ]);
    $response = $this->webprotegeServiceActions->makeRequest($request);
    if (empty($response['success'])) {
      return SodaScsResult::failure(
        (string) ($response['error'] ?? 'WebProtégé revisions request failed.'),
        (string) $this->t('Could not read the WebProtégé project for @project.', [
          '@project' => $project->label(),
        ]),
        FALSE,
      );
    }

    $revisions = $this->decodeResponseBody($response);
    if ($revisions === NULL || !array_is_list($revisions)) {
      return SodaScsResult::failure(
        'WebProtégé revisions response is not a list.',
        (string) $this->t('Could not read the WebProtégé project for @project.', [
          '@project' => $project->label(),
        ]),
      );
    }

    return SodaScsResult::success(
      data: [
        'webprotegeProjectId' => $projectId,
        'count' => count($revisions),
        'latest' => $revisions === [] ? NULL : end($revisions),
      ],
      message: (string) $this->t('Read WebProtégé revisions for @project.', [
        '@project' => $project->label(),
      ]),
    );
  }

  /**
   * Saves the ontology of the linked WebProtégé project as a zip file.
   *
   * The zip holds the root ontology and its imports in OWL functional syntax.
   */
  public function downloadOntologyArchive(SodaScsProjectInterface $project, string $targetFile): SodaScsResult {
    $projectId = $this->linkedProjectId($project);
    if ($projectId === NULL) {
      return SodaScsResult::failure(
        'No WebProtégé project is linked.',
        (string) $this->t('No WebProtégé project is linked for @project.', ['@project' => $project->label()]),
        FALSE,
      );
    }

    $initialRevision = $this->ensureInitialRevision($project);
    if (!$initialRevision->success) {
      return $initialRevision;
    }

    $response = $this->webprotegeServiceActions->makeRequest($this->webprotegeServiceActions->buildDownloadOntologyRequest($projectId));
    $rawResponse = $response['data']['webprotegeResponse'] ?? NULL;
    if (empty($response['success']) || !is_object($rawResponse) || !method_exists($rawResponse, 'getBody')) {
      return SodaScsResult::failure(
        (string) ($response['error'] ?? '') ?: 'WebProtégé ontology download failed.',
        (string) $this->t('Could not download the ontology of @project.', ['@project' => $project->label()]),
        FALSE,
      );
    }
    if (file_put_contents($targetFile, (string) $rawResponse->getBody()) === FALSE) {
      return SodaScsResult::failure(
        sprintf('Could not write %s.', $targetFile),
        (string) $this->t('Could not download the ontology of @project.', ['@project' => $project->label()]),
      );
    }

    return SodaScsResult::success(
      data: ['file' => $targetFile, 'webprotegeProjectId' => $projectId],
      message: (string) $this->t('Downloaded the ontology of @project.', ['@project' => $project->label()]),
    );
  }

  /**
   * Gives a linked WebProtégé project without revisions its first revision.
   *
   * Projects created through the API stay empty until someone edits them,
   * and WebProtégé can neither export nor diff an empty project. Projects
   * that already have a revision are left untouched.
   *
   * @param \Drupal\soda_scs_manager\Entity\SodaScsProjectInterface $project
   *   The SCS project whose WebProtégé project is checked.
   *
   * @return \Drupal\soda_scs_manager\ValueObject\SodaScsResult
   *   On success, data has webprotegeProjectId and created (TRUE when the
   *   first revision was written now).
   */
  public function ensureInitialRevision(SodaScsProjectInterface $project): SodaScsResult {
    $revisions = $this->listRevisions($project);
    if (!$revisions->success) {
      return $revisions;
    }

    $projectId = (string) $revisions->data['webprotegeProjectId'];
    if ((int) $revisions->data['count'] > 0) {
      return SodaScsResult::success(
        data: ['created' => FALSE, 'webprotegeProjectId' => $projectId],
        message: (string) $this->t('The WebProtégé project of @project already has a revision.', ['@project' => $project->label()]),
      );
    }

    $request = $this->webprotegeServiceActions->buildAddAxiomsRequest(
      self::INITIAL_REVISION_MESSAGE,
      self::INITIAL_REVISION_DOCUMENT,
      $projectId,
    );
    $response = $this->webprotegeServiceActions->makeRequest($request);
    if (empty($response['success'])) {
      $error = (string) ($response['error'] ?? 'WebProtégé axioms request failed.');
      $this->logger->error('Failed to write the initial revision of WebProtégé project @id for SCS project @project: @error', [
        '@error'   => $error,
        '@id'      => $projectId,
        '@project' => $project->id(),
      ]);
      return SodaScsResult::failure(
        $error,
        (string) $this->t('Could not prepare the WebProtégé project of @project.', ['@project' => $project->label()]),
        FALSE,
      );
    }

    $this->logger->info('Wrote the initial revision of WebProtégé project @id for SCS project @project.', [
      '@id'      => $projectId,
      '@project' => $project->id(),
    ]);
    return SodaScsResult::success(
      data: ['created' => TRUE, 'webprotegeProjectId' => $projectId],
      message: (string) $this->t('Wrote the first revision of the WebProtégé project of @project.', ['@project' => $project->label()]),
    );
  }

  /**
   * Tells whether someone has worked in a WebProtégé project.
   *
   * A project counts as used when it has a revision or was modified after it
   * was created. The manager's own first revision does not count: when it is
   * the only one, a modification time equal to its timestamp is not use
   * either. Missing details count as used, so nothing is trashed on doubt.
   *
   * @param int $count
   *   Number of revisions, as returned by listRevisions().
   * @param array<string, mixed>|null $latest
   *   The latest revision, as returned by listRevisions().
   * @param string $createdAt
   *   The project's createdAt from getProjectDetails(), or ''.
   * @param string $modifiedAt
   *   The project's modifiedAt from getProjectDetails(), or ''.
   *
   * @return bool
   *   TRUE when the project must be kept.
   */
  public function isOntologyProjectUsed(int $count, ?array $latest, string $createdAt, string $modifiedAt): bool {
    if ($createdAt === '') {
      return TRUE;
    }

    $onlyInitialRevision = $count === 1
      && is_array($latest)
      && ($latest['msg'] ?? NULL) === self::INITIAL_REVISION_MESSAGE;
    if ($onlyInitialRevision) {
      return $modifiedAt !== $createdAt && $modifiedAt !== (string) ($latest['timestamp'] ?? '');
    }

    return $count > 0 || $modifiedAt !== $createdAt;
  }

  /**
   * Adds all axioms of an ontology zip to the linked WebProtégé project.
   *
   * Every document of the zip (root ontology and imports) is posted on its
   * own, so imported ontologies end up merged into the root ontology.
   *
   * @param string $archiveFile
   *   Zip as written by downloadOntologyArchive().
   * @param string $commitMessage
   *   Revision message shown in the WebProtégé history.
   * @param \Drupal\soda_scs_manager\Entity\SodaScsProjectInterface $project
   *   The SCS project whose WebProtégé project receives the axioms.
   */
  public function importOntologyArchive(string $archiveFile, string $commitMessage, SodaScsProjectInterface $project): SodaScsResult {
    $projectId = $this->linkedProjectId($project);
    $failureMessage = (string) $this->t('Could not import the ontology into @project.', ['@project' => $project->label()]);
    if ($projectId === NULL) {
      return SodaScsResult::failure('No WebProtégé project is linked.', $failureMessage, FALSE);
    }

    $documents = $this->readOntologyDocuments($archiveFile);
    if ($documents === NULL) {
      return SodaScsResult::failure(sprintf('%s is not a readable ontology zip.', $archiveFile), $failureMessage);
    }

    foreach ($documents as $name => $document) {
      $request = $this->webprotegeServiceActions->buildAddAxiomsRequest($commitMessage, self::removeImportDeclarations($document), $projectId);
      $response = $this->webprotegeServiceActions->makeRequest($request);
      if (empty($response['success'])) {
        $error = sprintf('Posting %s failed: %s', $name, (string) ($response['error'] ?? 'unknown error'));
        $this->logger->error('Failed to import ontology document @document into WebProtégé project @id: @error', [
          '@document' => $name,
          '@error' => $error,
          '@id' => $projectId,
        ]);
        return SodaScsResult::failure($error, $failureMessage, FALSE);
      }
    }

    return SodaScsResult::success(
      data: ['documentCount' => count($documents), 'webprotegeProjectId' => $projectId],
      message: (string) $this->t('Imported the ontology into @project.', ['@project' => $project->label()]),
    );
  }

  /**
   * Adds the axioms of one uploaded ontology document to the linked project.
   *
   * WebProtégé's own "Apply external edits" only merges an ontology with the
   * same ontology IRI, which a project created by the manager never has, so
   * users import files through this method. Axioms are added, never removed.
   * The document's owl:imports stay: WebProtégé fetches them and adds their
   * axioms too, once the inspector has found every direct import to point at
   * a public http(s) address.
   *
   * @param string $commitMessage
   *   Revision message shown in the WebProtégé history.
   * @param string $document
   *   The ontology document.
   * @param string $extension
   *   File extension; a key of ONTOLOGY_DOCUMENT_MIME_TYPES.
   * @param \Drupal\soda_scs_manager\Entity\SodaScsProjectInterface $project
   *   The SCS project whose WebProtégé project receives the axioms.
   *
   * @return \Drupal\soda_scs_manager\ValueObject\SodaScsResult
   *   On success, data has webprotegeProjectId and the checked imports.
   */
  public function importOntologyDocument(string $commitMessage, string $document, string $extension, SodaScsProjectInterface $project): SodaScsResult {
    $failureMessage = (string) $this->t('Could not import the ontology into @project.', ['@project' => $project->label()]);
    $projectId = $this->linkedProjectId($project);
    if ($projectId === NULL) {
      return SodaScsResult::failure('No WebProtégé project is linked.', $failureMessage, FALSE);
    }

    $extension = strtolower($extension);
    $mimeType = SodaScsWebprotegeServiceActions::ONTOLOGY_DOCUMENT_MIME_TYPES[$extension] ?? NULL;
    if ($mimeType === NULL) {
      return SodaScsResult::failure(sprintf('Unsupported ontology file extension "%s".', $extension), $failureMessage, FALSE);
    }

    $imports = $this->checkOntologyImports($document, $mimeType, $projectId, $project);
    if ($imports instanceof SodaScsResult) {
      return $imports;
    }

    $request = $this->webprotegeServiceActions->buildAddAxiomsRequest($commitMessage, $document, $projectId, $mimeType, self::ONTOLOGY_IMPORT_TIMEOUT);
    $response = $this->webprotegeServiceActions->makeRequest($request);
    if (empty($response['success'])) {
      $parserError = self::parserErrorFromResponse($response['data']['webprotegeResponse'] ?? NULL);
      $this->logger->error('Failed to import an ontology document (@format, @imports imports) into WebProtégé project @id for SCS project @project, HTTP @status: @error', [
        '@error' => $parserError ?? (string) ($response['error'] ?? 'unknown error'),
        '@format' => $mimeType,
        '@id' => $projectId,
        '@imports' => count($imports),
        '@project' => $project->id(),
        '@status' => (int) ($response['statusCode'] ?? 0),
      ]);
      $status = (int) ($response['statusCode'] ?? 0);
      // WebProtégé answers 400 for a file it cannot parse, but 500 when an
      // import downloads as something else than an ontology (an HTML page).
      if ($imports !== [] && in_array($status, [400, 500], TRUE)) {
        $failureMessage = (string) $this->t('WebProtégé could not read the ontology file or one of its imports. Check that the file is valid RDF/XML, Turtle or OWL functional syntax and that every import can be downloaded.');
      }
      elseif ($status === 400) {
        $failureMessage = (string) $this->t('WebProtégé could not read the ontology file. Check that it is valid RDF/XML, Turtle or OWL functional syntax.');
      }
      return SodaScsResult::failure((string) ($response['error'] ?? 'WebProtégé request failed.'), $failureMessage, FALSE);
    }

    $this->logger->info('Imported an ontology document (@format, @imports imports) into WebProtégé project @id for SCS project @project.', [
      '@format' => $mimeType,
      '@id' => $projectId,
      '@imports' => count($imports),
      '@project' => $project->id(),
    ]);
    return SodaScsResult::success(
      data: ['imports' => $imports, 'webprotegeProjectId' => $projectId],
      message: (string) $this->t('Imported the ontology into @project.', ['@project' => $project->label()]),
    );
  }

  /**
   * Replaces the linked WebProtégé project with a new, empty one.
   *
   * WebProtégé cannot clear a project, so a reset trashes the old project
   * and creates a new one; members get EDIT again.
   */
  public function recreateOntologyProject(SodaScsProjectInterface $project): SodaScsResult {
    $trash = $this->trashOntologyProject($project);
    if (!$trash->success) {
      return $trash;
    }
    $project->set('webprotegeProjectId', NULL);
    $project->save();
    return $this->createOntologyProject($project);
  }

  /**
   * Reads the parser error of a failed POST …/axioms response.
   *
   * WebProtégé answers 400 with errorMessage, lineNumber and columnNumber
   * when it cannot parse a posted document.
   *
   * @return string|null
   *   The message with line and column, or NULL when the body has none.
   */
  public static function parserErrorFromResponse(mixed $response): ?string {
    if (!is_object($response) || !method_exists($response, 'getBody')) {
      return NULL;
    }
    $payload = json_decode((string) $response->getBody(), TRUE);
    if (!is_array($payload) || !is_string($payload['errorMessage'] ?? NULL)) {
      return NULL;
    }
    return sprintf(
      '%s (line %d, column %d)',
      mb_substr($payload['errorMessage'], 0, 500),
      (int) ($payload['lineNumber'] ?? -1),
      (int) ($payload['columnNumber'] ?? -1),
    );
  }

  /**
   * Removes Import() declarations from an OWL functional syntax document.
   *
   * Used for ontology zips: WebProtégé would resolve the imports over the
   * network, but the zip already holds the imported documents, which are
   * posted separately.
   */
  public static function removeImportDeclarations(string $functionalSyntax): string {
    return (string) preg_replace('/^[ \t]*Import\(<[^>]*>\)[ \t]*\R?/m', '', $functionalSyntax);
  }

  /**
   * Maps a Drupal user to the WebProtégé UserId string.
   */
  public function toWebprotegeUserId(UserInterface $user): string {
    return self::sanitizeUserName($user->getAccountName());
  }

  /**
   * Whether the WebProtégé API key is set in SCS Manager settings.
   */
  public function isApiConfigured(): bool {
    $request = $this->webprotegeServiceActions->buildCreateRequest(['body' => []]);
    return !empty($request['success']);
  }

  /**
   * Reads the direct imports of a document and checks where they point.
   *
   * @return list<string>|\Drupal\soda_scs_manager\ValueObject\SodaScsResult
   *   The import IRIs, or a failure when one cannot be read or is not public.
   */
  private function checkOntologyImports(string $document, string $mimeType, string $projectId, SodaScsProjectInterface $project): array|SodaScsResult {
    try {
      $imports = $this->ontologyImportInspector->importIris($document, $mimeType);
    }
    catch (SodaScsOntologyImportsException $e) {
      $this->logger->warning('Refused an ontology document (@format) for WebProtégé project @id of SCS project @project: @error', [
        '@error' => $e->getMessage(),
        '@format' => $mimeType,
        '@id' => $projectId,
        '@project' => $project->id(),
      ]);
      $message = $e->getCode() === SodaScsOntologyImportsException::OWL_XML
        ? $this->t('This file is OWL/XML, which cannot be imported. Save the ontology as RDF/XML or Turtle in Protégé and upload that file.')
        : $this->t('The ontology file or one of its imports (owl:imports) could not be read. Check that the file is valid RDF/XML, Turtle or OWL functional syntax and that every import is a full http or https address.');
      return SodaScsResult::failure($e->getMessage(), (string) $message, FALSE);
    }

    foreach ($imports as $iri) {
      if (!$this->ontologyImportInspector->isAllowedImportIri($iri)) {
        $this->logger->warning('Refused an ontology document for WebProtégé project @id of SCS project @project: import @iri is not a public http(s) address.', [
          '@id' => $projectId,
          '@iri' => mb_substr($iri, 0, 500),
          '@project' => $project->id(),
        ]);
        return SodaScsResult::failure(
          sprintf('Import %s is not a public http(s) address.', $iri),
          (string) $this->t('The ontology file imports @iri, which is not a public http or https address. WebProtégé can only load imports that anyone can download from the internet.', ['@iri' => $iri]),
          FALSE,
        );
      }
    }
    return $imports;
  }

  /**
   * Grants EDIT to current project members (not the owner).
   *
   * @return list<array{uid: int|string, accountName: string, success: bool, skipped: bool, error: string|null, message: string}>
   */
  public function syncMemberEditAccess(SodaScsProjectInterface $project): array {
    $rows = [];
    if (!$project->hasField('members') || $project->get('members')->isEmpty()) {
      return $rows;
    }

    foreach ($project->get('members')->referencedEntities() as $member) {
      if (!$member instanceof UserInterface) {
        continue;
      }
      $grant = $this->grantEdit($project, $member);
      $rows[] = [
        'uid' => $member->id(),
        'accountName' => $member->getAccountName(),
        'success' => $grant->success,
        'skipped' => !empty($grant->data['skipped']),
        'error' => $grant->error,
        'message' => $grant->message,
      ];
    }

    return $rows;
  }

  private function linkedProjectId(SodaScsProjectInterface $project): ?string {
    $projectId = trim((string) ($project->get('webprotegeProjectId')->value ?? ''));
    if ($projectId === '' || !preg_match(self::UUID_PATTERN, $projectId)) {
      return NULL;
    }
    return strtolower($projectId);
  }

  /**
   * Functional syntax documents of an ontology zip, keyed by entry name.
   *
   * @return array<string, string>|null
   *   Documents, or NULL when the zip cannot be read or holds none.
   */
  private function readOntologyDocuments(string $archiveFile): ?array {
    $zip = new \ZipArchive();
    if ($zip->open($archiveFile, \ZipArchive::RDONLY) !== TRUE) {
      return NULL;
    }
    $documents = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
      $name = (string) $zip->getNameIndex($index);
      if (str_ends_with($name, '.' . SodaScsWebprotegeServiceActions::FUNCTIONAL_SYNTAX_FORMAT)) {
        $documents[$name] = (string) $zip->getFromIndex($index);
      }
    }
    $zip->close();
    return $documents === [] ? NULL : $documents;
  }

  private function langTagForProject(SodaScsProjectInterface $project): string {
    $langcode = $project->language()->getId();
    if ($langcode === '' || $langcode === 'und') {
      return 'en';
    }
    return str_replace('_', '-', $langcode);
  }

  /**
   * @param array<string, mixed> $response
   *
   * @return array<string, mixed>|null
   */
  private function decodeResponseBody(array $response): ?array {
    $rawResponse = $response['data']['webprotegeResponse'] ?? NULL;
    if (!is_object($rawResponse) || !method_exists($rawResponse, 'getBody')) {
      return NULL;
    }
    try {
      $contents = (string) $rawResponse->getBody();
      $decoded = json_decode($contents, TRUE);
      return is_array($decoded) ? $decoded : NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

}
