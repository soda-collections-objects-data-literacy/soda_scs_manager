<?php

declare(strict_types=1);

namespace Drupal\soda_scs_manager\Helpers;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\openid_connect\OpenIDConnectSessionInterface;
use Drupal\soda_scs_manager\RequestActions\SodaScsNextcloudServiceActions;
use Drupal\soda_scs_manager\Service\NextcloudMountCredentialsStore;
use Drupal\soda_scs_manager\Service\SodaScsOidcAccessToken;
use Drupal\soda_scs_manager\ValueObject\SodaScsResult;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Helper class for Nextcloud operations.
 *
 * Supports two credential flows:
 * - OIDC Bearer: validate token, then create app password (OCS or occ fallback).
 * - Login Flow v2: Connect flow stores login name in Keycloak and the app
 *   password encrypted in Drupal user data.
 */
class SodaScsNextcloudHelpers {

  use StringTranslationTrait;

  /**
   * Default Docker container for occ app-password provisioning.
   */
  public const DEFAULT_OCC_CONTAINER = 'nextcloud--nextcloud--app';

  /**
   * Seconds in which a failed SSO app password creation is not retried.
   *
   * A project page asks for credentials while rendering and again from the
   * connection status script; without the pause every page view of a user
   * whose SSO fails would hit Nextcloud (and the occ fallback) several times.
   */
  public const APP_PASSWORD_RETRY_PAUSE_SECONDS = 60;

  /**
   * Results of testStoredCredentials().
   *
   * Only Nextcloud's own rejection (401, 403) proves a stored app password
   * invalid. A 503 during maintenance, a timeout or a network error says
   * nothing about it.
   */
  public const CREDENTIALS_VALID = 'valid';
  public const CREDENTIALS_INVALID = 'invalid';
  public const CREDENTIALS_UNKNOWN = 'unknown';

  /**
   * Keycloak attribute for stored Nextcloud username (profile scope).
   */
  public const ATTR_USERNAME = 'nextcloud_login_name';

  /**
   * Keycloak attribute for stored Nextcloud app password (profile scope).
   */
  public const ATTR_APP_PASSWORD = 'nextcloud_app_password';

  /**
   * Default of nextcloud.generalSettings.useBearerToken while it is unset.
   *
   * The settings form, the runtime and config/install share it, so the form
   * never shows a value the code does not use.
   */
  public const USE_BEARER_TOKEN_DEFAULT = TRUE;

  /**
   * OCS v1 status code of a successful call.
   */
  protected const OCS_STATUS_OK = 100;

  /**
   * OCS v1 status code of the provisioning API for an unknown user.
   */
  protected const OCS_STATUS_UNKNOWN_USER = 103;

  /**
   * Constructs a new SodaScsNextcloudHelpers object.
   *
   * @param \Drupal\soda_scs_manager\RequestActions\SodaScsNextcloudServiceActions $nextcloudServiceActions
   *   The Nextcloud service actions.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger service.
   * @param \Drupal\openid_connect\OpenIDConnectSessionInterface $openIdConnectSession
   *   The OpenID Connect session for the current user's token.
   * @param \Drupal\soda_scs_manager\Helpers\SodaScsKeycloakHelpers $keycloakHelpers
   *   The Keycloak helpers.
   * @param \Drupal\soda_scs_manager\Helpers\SodaScsProjectHelpers $projectHelpers
   *   The project helpers.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory.
   * @param \Drupal\soda_scs_manager\Helpers\SodaScsContainerHelpers $containerHelpers
   *   Docker exec helper for occ fallbacks on SSO-only accounts.
   * @param \Drupal\soda_scs_manager\Service\NextcloudMountCredentialsStore $credentialsStore
   *   Encrypted Drupal store for Nextcloud app passwords.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   Remembers a failed app password creation for a short pause.
   * @param \Drupal\soda_scs_manager\Service\SodaScsOidcAccessToken $oidcAccessToken
   *   The session's OIDC access token, refreshed when it expired.
   */
  public function __construct(
    #[Autowire(service: 'soda_scs_manager.nextcloud_service.actions')]
    protected SodaScsNextcloudServiceActions $nextcloudServiceActions,
    #[Autowire(service: 'config.factory')]
    protected ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'current_user')]
    protected AccountProxyInterface $currentUser,
    #[Autowire(service: 'messenger')]
    protected MessengerInterface $messenger,
    #[Autowire(service: 'openid_connect.session')]
    protected OpenIDConnectSessionInterface $openIdConnectSession,
    #[Autowire(service: 'soda_scs_manager.keycloak_service.helpers')]
    protected SodaScsKeycloakHelpers $keycloakHelpers,
    #[Autowire(service: 'soda_scs_manager.project.helpers')]
    protected SodaScsProjectHelpers $projectHelpers,
    protected LoggerChannelFactoryInterface $loggerFactory,
    #[Autowire(service: 'soda_scs_manager.container.helpers')]
    protected SodaScsContainerHelpers $containerHelpers,
    #[Autowire(service: 'soda_scs_manager.nextcloud_mount.credentials')]
    protected NextcloudMountCredentialsStore $credentialsStore,
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
    #[Autowire(service: 'soda_scs_manager.oidc_access_token')]
    protected SodaScsOidcAccessToken $oidcAccessToken,
  ) {}

  /**
   * User-facing message when Drive SSO or credential provisioning fails.
   */
  public function getUserFacingSsoConnectionError(): string {
    return (string) $this->t(
      'Connecting Drive via SSO failed. Please try again. If the problem persists, contact your site administrator.'
    );
  }

  /**
   * User-facing message when the SSO login of the session has expired.
   */
  public function getUserFacingLoginExpiredError(): string {
    return (string) $this->t('Your login has expired. Please log in again.');
  }

  /**
   * Whether Flow B fails only because the owner's login has expired.
   *
   * The session holds an access token that has expired and could not be
   * refreshed: logging in again helps, connecting Drive does not.
   */
  public function isLoginExpired(UserInterface $owner): bool {
    return $this->nextcloudServiceActions->getUseBearerToken()
      && (int) $this->currentUser->id() === (int) $owner->id()
      && $this->oidcAccessToken->hasExpiredLogin();
  }

  /**
   * Builds a Nextcloud Files URL that opens a project's Team Folder.
   *
   * Team Folder mount name equals the project label.
   *
   * @param string $baseUrl
   *   Nextcloud public base URL, with or without a trailing slash.
   * @param string $projectLabel
   *   Project display name (Team Folder name in Files).
   */
  public static function buildProjectFilesUrl(string $baseUrl, string $projectLabel): string {
    $base = rtrim($baseUrl, '/');
    return $base . '/apps/files/files?dir=/' . rawurlencode($projectLabel);
  }

  /**
   * Logs technical Nextcloud SSO failure details for administrators.
   */
  protected function logNextcloudSsoFailure(string $operation, string $detail): void {
    $this->loggerFactory->get('soda_scs_manager')->warning(
      'Nextcloud SSO @operation failed (current user @uid): @detail',
      ['@operation' => $operation, '@uid' => $this->currentUser->id(), '@detail' => $detail],
    );
  }

  /**
   * Returns the Keycloak attribute name for storing the Nextcloud username.
   */
  public function getKeycloakUsernameAttr(): string {
    return $this->configFactory->get('soda_scs_manager.settings')
      ->get('nextcloud.generalSettings.keycloakUsernameAttr') ?? self::ATTR_USERNAME;
  }

  /**
   * Returns the Keycloak attribute name for storing the Nextcloud app password.
   */
  public function getKeycloakAppPasswordAttr(): string {
    return $this->configFactory->get('soda_scs_manager.settings')
      ->get('nextcloud.generalSettings.keycloakAppPasswordAttr') ?? self::ATTR_APP_PASSWORD;
  }

  /**
   * Tests if stored credentials work against Nextcloud.
   *
   * @param string $username
   *   Nextcloud username.
   * @param string $appPassword
   *   Nextcloud app password.
   *
   * @return string
   *   One of the CREDENTIALS_* constants.
   */
  public function testStoredCredentials(string $username, string $appPassword): string {
    $requestParams = [
      'appName' => 'test',
      'username' => $username,
      'password' => $appPassword,
    ];
    $getRequest = $this->nextcloudServiceActions->buildGetRequest($requestParams);
    $getRequest['timeout'] = 10;
    $getResponse = $this->nextcloudServiceActions->makeRequest($getRequest);
    if (!empty($getResponse['success'])) {
      return self::CREDENTIALS_VALID;
    }
    return in_array((int) ($getResponse['statusCode'] ?? 0), [401, 403], TRUE)
      ? self::CREDENTIALS_INVALID
      : self::CREDENTIALS_UNKNOWN;
  }

  /**
   * Returns whether Bearer token flow is enabled for Nextcloud.
   *
   * @return bool
   *   TRUE when Bearer should be used; FALSE for Login Flow v2 only.
   */
  public function isBearerEnabled(): bool {
    return $this->nextcloudServiceActions->getUseBearerToken();
  }

  /**
   * Gets stored Nextcloud credentials (login name + app password).
   *
   * App password is read from the encrypted Drupal store (with one-time
   * migration from the legacy Keycloak attribute). Login name remains in
   * Keycloak.
   *
   * @param \Drupal\user\UserInterface $owner
   *   The user (e.g. component owner).
   *
   * @return array|null
   *   Array with 'username' and 'appPassword' keys, or NULL if not stored.
   */
  public function getStoredNextcloudCredentials(UserInterface $owner): ?array {
    return $this->getValidatedStoredNextcloudCredentials($owner);
  }

  /**
   * Returns credentials for mount lifecycle without a live Nextcloud probe.
   *
   * @return array{username: string, appPassword: string}|null
   *   Credentials or NULL.
   */
  public function getMountCredentials(UserInterface $owner): ?array {
    return $this->readStoredNextcloudCredentials($owner);
  }

  /**
   * Says which part of the mount credentials is missing, for the log.
   *
   * @param \Drupal\user\UserInterface $owner
   *   The Drupal user whose getMountCredentials() returned NULL.
   *
   * @return string
   *   An English sentence for administrators.
   */
  public function describeMissingMountCredentials(UserInterface $owner): string {
    $keycloakUserId = $this->projectHelpers->getUserSsoUuid($owner);
    if (empty($keycloakUserId)) {
      return 'the account is not linked to Keycloak.';
    }
    $appPassword = $this->credentialsStore->getAppPassword($owner);
    if ($appPassword === NULL || $appPassword === '') {
      return 'no Nextcloud app password is stored (Drive not connected yet).';
    }
    $attribute = $this->getKeycloakUsernameAttr();
    if ($this->keycloakHelpers->getKeycloakUserAttributes($keycloakUserId) === NULL) {
      return sprintf('Keycloak could not be asked for the attribute %s.', $attribute);
    }
    return sprintf('the app password is stored, but the Keycloak attribute %s is missing. Check that the realm User Profile allows it (unmanagedAttributePolicy ADMIN_EDIT), then connect Drive again.', $attribute);
  }

  /**
   * Whether the user's Keycloak account is gone (Keycloak answers 404).
   *
   * @param \Drupal\user\UserInterface $owner
   *   The Drupal user.
   *
   * @return bool
   *   FALSE also when the user has no SSO link or Keycloak cannot be asked.
   */
  public function isKeycloakUserMissing(UserInterface $owner): bool {
    $keycloakUserId = $this->projectHelpers->getUserSsoUuid($owner);
    if (empty($keycloakUserId)) {
      return FALSE;
    }
    return $this->keycloakHelpers->isKeycloakUserMissing($keycloakUserId);
  }

  /**
   * Returns stored credentials only when they match the Keycloak sub.
   *
   * Stale credentials (e.g. after Keycloak user recreation) are cleared from
   * Keycloak and treated as missing so the Connect flow can run again.
   *
   * @param \Drupal\user\UserInterface $owner
   *   The Drupal user.
   *
   * @return array|null
   *   Array with 'username' and 'appPassword', or NULL.
   */
  public function getValidatedStoredNextcloudCredentials(UserInterface $owner): ?array {
    $keycloakUserId = $this->projectHelpers->getUserSsoUuid($owner);
    if (empty($keycloakUserId)) {
      return NULL;
    }

    $raw = $this->readStoredNextcloudCredentials($owner);
    if ($raw === NULL) {
      return NULL;
    }

    if (!$this->storedUsernameMatchesKeycloakSub($keycloakUserId, $raw['username'])) {
      $this->clearStoredNextcloudCredentialsForUser($owner);
      $this->loggerFactory->get('soda_scs_manager')->notice(
        'Cleared stale Nextcloud credentials for Keycloak user @id (stored @stored, expected @expected).',
        [
          '@id' => $keycloakUserId,
          '@stored' => $raw['username'],
          '@expected' => $this->expectedNextcloudUsernameForKeycloakId($keycloakUserId),
        ]
      );
      return NULL;
    }

    // Kept when Nextcloud cannot answer (maintenance, timeout): the password
    // works again once Nextcloud is back.
    if ($this->testStoredCredentials($raw['username'], $raw['appPassword']) === self::CREDENTIALS_INVALID) {
      $this->clearStoredNextcloudCredentialsForUser($owner);
      $this->loggerFactory->get('soda_scs_manager')->notice(
        'Cleared invalid Nextcloud app password for Keycloak user @id.',
        ['@id' => $keycloakUserId]
      );
      return NULL;
    }

    return $raw;
  }

  /**
   * Clears stored Nextcloud credentials when they no longer match Keycloak sub.
   *
   * Called on login after Keycloak user recreation or SSO relinking.
   *
   * @param \Drupal\user\UserInterface $owner
   *   The Drupal user.
   *
   * @return bool
   *   TRUE when stale credentials were cleared.
   */
  public function invalidateMismatchedStoredCredentials(UserInterface $owner): bool {
    $keycloakUserId = $this->projectHelpers->getUserSsoUuid($owner);
    if (empty($keycloakUserId)) {
      return FALSE;
    }

    $raw = $this->readStoredNextcloudCredentials($owner);
    if ($raw === NULL) {
      return FALSE;
    }

    if ($this->storedUsernameMatchesKeycloakSub($keycloakUserId, $raw['username'])) {
      return FALSE;
    }

    $this->clearStoredNextcloudCredentialsForUser($owner);
    $this->loggerFactory->get('soda_scs_manager')->notice(
      'Invalidated Nextcloud credentials for Drupal user @name after Keycloak SSO change.',
      ['@name' => $owner->getAccountName()]
    );
    return TRUE;
  }

  /**
   * Deletes the Nextcloud account(s) linked to a Keycloak user.
   *
   * Revokes the stored app password when present, then deletes the expected
   * user_oidc account via the OCS API when admin credentials are configured.
   * Also attempts to delete a previously stored username when it differs
   * (orphaned account from an old Keycloak sub).
   *
   * @param string $keycloakUserId
   *   Keycloak user ID (OIDC sub).
   *
   * @return bool
   *   TRUE when cleanup ran without fatal errors.
   */
  public function deleteNextcloudAccountForKeycloakUser(string $keycloakUserId, ?UserInterface $owner = NULL): bool {
    $logger = $this->loggerFactory->get('soda_scs_manager');
    $ok = TRUE;
    $raw = $owner ? $this->readStoredNextcloudCredentials($owner) : $this->readLegacyKeycloakCredentials($keycloakUserId);

    if ($raw !== NULL && !empty($raw['appPassword'])) {
      $revoke = $this->nextcloudServiceActions->buildDeleteRequest([
        'username' => $raw['username'],
        'password' => $raw['appPassword'],
      ]);
      if ($revoke['success'] ?? FALSE) {
        $response = $this->nextcloudServiceActions->makeRequest($revoke);
        if (!$response['success']) {
          $logger->warning('Could not revoke Nextcloud app password for @user: @error', [
            '@user' => $raw['username'],
            '@error' => $response['error'] ?? 'unknown',
          ]);
        }
      }
    }

    $usernames = array_unique(array_filter([
      $this->expectedNextcloudUsernameForKeycloakId($keycloakUserId),
      $raw['username'] ?? NULL,
    ]));

    foreach ($usernames as $username) {
      $delete = $this->nextcloudServiceActions->buildDeleteUserRequest(['userId' => $username]);
      if (!($delete['success'] ?? FALSE)) {
        $logger->notice('Skipping Nextcloud user delete for @user: @error', [
          '@user' => $username,
          '@error' => $delete['error'] ?? 'not configured',
        ]);
        continue;
      }
      $response = $this->nextcloudServiceActions->makeRequest($delete);
      if ($response['success']) {
        $logger->notice('Deleted Nextcloud user @user for Keycloak id @id.', [
          '@user' => $username,
          '@id' => $keycloakUserId,
        ]);
      }
      else {
        $ok = FALSE;
        $logger->warning('Failed to delete Nextcloud user @user: @error', [
          '@user' => $username,
          '@error' => $response['error'] ?? 'unknown',
        ]);
      }
    }

    if ($owner) {
      $this->clearStoredNextcloudCredentialsForUser($owner);
    }
    else {
      $this->clearStoredNextcloudCredentials($keycloakUserId);
    }
    return $ok;
  }

  /**
   * Persists Connect/Bearer credentials (no mount call — avoids DI cycles).
   *
   * Login name is kept in Keycloak; app password is encrypted in Drupal.
   * Legacy Keycloak app-password attributes are cleared after migration.
   * Callers should invoke NextcloudMountManager::ensureMounted() afterwards.
   *
   * @return bool
   *   TRUE when the Keycloak login-name attribute was stored.
   */
  public function persistNextcloudCredentials(UserInterface $owner, string $loginName, string $appPassword): bool {
    $keycloakUserId = $this->projectHelpers->getUserSsoUuid($owner);
    if (empty($keycloakUserId)) {
      return FALSE;
    }

    $this->credentialsStore->setAppPassword($owner, $appPassword);
    $stored = $this->keycloakHelpers->setKeycloakUserAttributes($keycloakUserId, [
      $this->getKeycloakUsernameAttr() => [$loginName],
    ]);
    // Remove legacy plaintext app password from Keycloak when present.
    $this->keycloakHelpers->removeKeycloakUserAttributes($keycloakUserId, [
      $this->getKeycloakAppPasswordAttr(),
    ]);

    return $stored;
  }

  /**
   * Returns the Nextcloud username expected for a Keycloak user ID.
   */
  public function expectedNextcloudUsernameForKeycloakId(string $keycloakUserId): string {
    return $this->normalizeNextcloudUsername($keycloakUserId);
  }

  /**
   * Checks whether a stored Nextcloud username belongs to the Keycloak sub.
   */
  public function storedUsernameMatchesKeycloakSub(string $keycloakUserId, string $storedUsername): bool {
    $expected = $this->expectedNextcloudUsernameForKeycloakId($keycloakUserId);
    $normalized = $this->normalizeNextcloudUsername($storedUsername);
    if (strcasecmp($normalized, $expected) === 0) {
      return TRUE;
    }
    // Legacy Drive accounts (e.g. sociallogin) may use the raw Keycloak sub.
    return strcasecmp($storedUsername, $keycloakUserId) === 0;
  }

  /**
   * Removes Nextcloud credential attributes from Keycloak.
   */
  public function clearStoredNextcloudCredentials(string $keycloakUserId): bool {
    return $this->keycloakHelpers->removeKeycloakUserAttributes($keycloakUserId, [
      $this->getKeycloakUsernameAttr(),
      $this->getKeycloakAppPasswordAttr(),
    ]);
  }

  /**
   * Clears encrypted Drupal secret, Keycloak attrs, and mount status.
   */
  public function clearStoredNextcloudCredentialsForUser(UserInterface $owner): bool {
    $this->credentialsStore->clearAppPassword($owner);
    $this->credentialsStore->clearMountStatus($owner);
    $keycloakUserId = $this->projectHelpers->getUserSsoUuid($owner);
    if (empty($keycloakUserId)) {
      return TRUE;
    }
    return $this->clearStoredNextcloudCredentials($keycloakUserId);
  }

  /**
   * Reads credentials from Drupal (preferred) or migrates from Keycloak.
   *
   * @return array{username: string, appPassword: string}|null
   *   Credentials or NULL when not stored.
   */
  protected function readStoredNextcloudCredentials(UserInterface $owner): ?array {
    $keycloakUserId = $this->projectHelpers->getUserSsoUuid($owner);
    if (empty($keycloakUserId)) {
      return NULL;
    }

    $attributes = $this->keycloakHelpers->getKeycloakUserAttributes($keycloakUserId) ?? [];
    $username = $attributes[$this->getKeycloakUsernameAttr()][0] ?? NULL;
    $appPassword = $this->credentialsStore->getAppPassword($owner);

    // One-time migration from legacy Keycloak attribute.
    if (($appPassword === NULL || $appPassword === '') && !empty($attributes[$this->getKeycloakAppPasswordAttr()][0])) {
      $legacy = (string) $attributes[$this->getKeycloakAppPasswordAttr()][0];
      $this->credentialsStore->setAppPassword($owner, $legacy);
      $this->keycloakHelpers->removeKeycloakUserAttributes($keycloakUserId, [
        $this->getKeycloakAppPasswordAttr(),
      ]);
      $appPassword = $legacy;
      $this->loggerFactory->get('soda_scs_manager')->notice(
        'Migrated Nextcloud app password for user @name from Keycloak to encrypted Drupal storage.',
        ['@name' => $owner->getAccountName()]
      );
    }

    if (empty($username) || empty($appPassword)) {
      return NULL;
    }

    return [
      'username' => $username,
      'appPassword' => $appPassword,
    ];
  }

  /**
   * Legacy Keycloak-only read (no Drupal user available).
   *
   * @return array{username: string, appPassword: string}|null
   *   Credentials or NULL.
   */
  protected function readLegacyKeycloakCredentials(string $keycloakUserId): ?array {
    $attributes = $this->keycloakHelpers->getKeycloakUserAttributes($keycloakUserId) ?? [];
    $username = $attributes[$this->getKeycloakUsernameAttr()][0] ?? NULL;
    $appPassword = $attributes[$this->getKeycloakAppPasswordAttr()][0] ?? NULL;
    if (empty($username) || empty($appPassword)) {
      return NULL;
    }
    return [
      'username' => $username,
      'appPassword' => $appPassword,
    ];
  }

  /**
   * Resolves the Nextcloud account id used for occ and Basic auth.
   *
   * Prefer the raw id from cloud/user. Legacy sociallogin users often use the
   * Keycloak sub without the user_oidc prefix.
   */
  protected function resolveOccUsername(string $cloudUserId): string {
    $prefix = $this->nextcloudServiceActions->getOidcUsernamePrefix();
    if ($prefix !== '' && str_starts_with($cloudUserId, $prefix)) {
      $without = substr($cloudUserId, strlen($prefix));
      if (preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $without)) {
        return $without;
      }
    }
    return $cloudUserId;
  }

  /**
   * Creates an app password via occ (SSO accounts cannot use OCS getapppassword).
   */
  protected function createAppPasswordViaOcc(string $cloudUserId): ?string {
    $occUser = $this->resolveOccUsername($cloudUserId);
    $result = $this->runOcc(['user:add-app-password', $occUser]);

    if (!$result->success) {
      $this->logNextcloudSsoFailure(
        'occ app password',
        (string) ($result->error ?? 'docker exec failed')
      );
      return NULL;
    }

    $output = (string) ($result->data['output'] ?? '');
    if (preg_match('/app password:\s*(\S+)/i', $output, $matches)) {
      return $matches[1];
    }

    $this->logNextcloudSsoFailure('occ app password', 'could not parse occ output');
    return NULL;
  }

  /**
   * Runs an occ command in the Nextcloud container as www-data.
   *
   * @param list<string> $arguments
   *   The occ command and its arguments.
   * @param list<string> $env
   *   Environment entries (NAME=value), e.g. a password for
   *   --password-from-env.
   *
   * @return \Drupal\soda_scs_manager\ValueObject\SodaScsResult
   *   The docker exec result; data['output'] holds the command output.
   */
  protected function runOcc(array $arguments, array $env = []): SodaScsResult {
    $container = (string) ($this->configFactory->get('soda_scs_manager.settings')
      ->get('nextcloud.generalSettings.occContainerName') ?? '');
    if ($container === '') {
      $container = self::DEFAULT_OCC_CONTAINER;
    }
    $request = [
      'cmd' => ['php', '/var/www/html/occ', ...$arguments, '-n', '--no-warnings'],
      'containerName' => $container,
      'user' => 'www-data',
    ];
    if ($env !== []) {
      $request['env'] = $env;
    }
    return $this->containerHelpers->executeDockerExecCommand($request);
  }

  /**
   * Tests if the current user's OIDC token is accepted by Nextcloud.
   *
   * Only verifies the GET /ocs/v1.php/cloud/user endpoint. Does not create
   * an app password. Use for debugging OIDC Bearer token integration.
   *
   * Tries access token first, then ID token (some Nextcloud setups accept
   * either for Bearer validation).
   *
   * @param \Drupal\user\UserInterface $user
   *   The user (must be current user, logged in via OIDC).
   * @param int $timeout
   *   Timeout in seconds for the Nextcloud request (default 10).
   *
   * @return array
   *   Array with 'username' key on success.
   *
   * @throws \Exception
   *   When token is missing or Nextcloud rejects it.
   */
  public function testNextcloudToken(UserInterface $user, int $timeout = 10): array {
    if ((int) $this->currentUser->id() !== (int) $user->id()) {
      throw new \Exception('User must be the current user.');
    }

    $accessToken = $this->oidcAccessToken->current();
    if (empty($accessToken)) {
      throw new \Exception('No valid OIDC access token found. Log in via Keycloak first.');
    }

    return $this->testNextcloudTokenWithToken($accessToken, $timeout);
  }

  /**
   * Tests a specific token against Nextcloud.
   *
   * @param string $token
   *   OIDC access or ID token.
   * @param int $timeout
   *   Timeout in seconds.
   *
   * @return array
   *   Array with 'username' on success.
   *
   * @throws \Exception
   *   When the request fails.
   */
  protected function testNextcloudTokenWithToken(string $token, int $timeout): ?array {
    $requestParams = [
      'appName' => 'test',
      'token' => $token,
    ];

    $getRequest = $this->nextcloudServiceActions->buildGetRequest($requestParams);
    $getRequest['timeout'] = $timeout;
    $getResponse = $this->nextcloudServiceActions->makeRequest($getRequest);
    if (!$getResponse['success']) {
      $this->logNextcloudSsoFailure(
        'token validation',
        (string) ($getResponse['error'] ?? 'unknown error')
      );
      throw new \Exception($this->getUserFacingSsoConnectionError());
    }

    $userBody = json_decode((string) $getResponse['data']['nextcloudResponse']->getBody()->getContents(), TRUE);
    $data = $userBody['ocs']['data'] ?? [];
    $username = $data['id'] ?? $data['userid'] ?? $data['user_id'] ?? NULL;
    if (empty($username)) {
      $this->logNextcloudSsoFailure('token validation', 'cloud/user response missing username');
      throw new \Exception($this->getUserFacingSsoConnectionError());
    }

    return ['username' => $this->resolveOccUsername($username)];
  }

  /**
   * Ensures Nextcloud credentials exist for the owner.
   *
   * Tries stored credentials first (Login Flow v2). If not found and the
   * current user is the owner with an active OIDC session, automatically
   * creates an app password via Bearer token (Flow B) and persists it to
   * Keycloak so subsequent calls return the cached value.
   *
   * @param \Drupal\user\UserInterface $owner
   *   The component owner.
   * @param string $appName
   *   App name label used when creating a new app password.
   *
   * @return array|null
   *   Array with 'username' and 'appPassword', or NULL if credentials could
   *   not be obtained by either method.
   */
  public function ensureCredentials(UserInterface $owner, string $appName = 'SCS Manager'): ?array {
    $stored = $this->getValidatedStoredNextcloudCredentials($owner);
    if ($stored !== NULL) {
      return $stored;
    }

    if (!$this->canCreateAppPasswordViaBearer($owner)) {
      return NULL;
    }

    $retryPauseCid = 'soda_scs_manager:nextcloud_app_password_failed:' . $owner->id();
    if ($this->cache->get($retryPauseCid)) {
      return NULL;
    }

    try {
      $credentials = $this->createAppPassword($appName, $owner);
    }
    catch (\Exception $e) {
      // createAppPassword() logs the cause before each throw it can reach
      // from here (logNextcloudSsoFailure()); the message is the user-facing
      // text, so it is not logged again.
      $this->cache->set($retryPauseCid, TRUE, time() + self::APP_PASSWORD_RETRY_PAUSE_SECONDS);
      return NULL;
    }

    if (empty($credentials)) {
      return NULL;
    }

    if ($this->persistNextcloudCredentials(
      $owner,
      $credentials['username'],
      $credentials['appPassword'],
    )) {
      // Resolved at call time to avoid a constructor cycle with MountManager.
      \Drupal::service('soda_scs_manager.nextcloud_mount.manager')->ensureMounted($owner);
    }

    return $credentials;
  }

  /**
   * Creates a Nextcloud account for an SSO user via occ.
   *
   * Stores the mount credentials as well. For service accounts that own
   * applications but never log in to Drive: the account gets the id Drive
   * login would give it (the raw Keycloak sub), and an app password that the
   * WebDAV mounts use. Idempotent.
   *
   * @param \Drupal\user\UserInterface $user
   *   The Drupal user, linked to Keycloak.
   * @param string $password
   *   The login password of the Nextcloud account.
   *
   * @return bool
   *   TRUE when the account exists and mount credentials are stored.
   */
  public function ensureAccountViaOcc(UserInterface $user, string $password): bool {
    $keycloakUserId = $this->projectHelpers->getUserSsoUuid($user);
    if (empty($keycloakUserId) || $password === '') {
      return FALSE;
    }
    $cloudUserId = $this->resolveOccUsername($keycloakUserId);

    // user:info exits non-zero for a missing user, which the exec helper
    // logs as an error; the list answers both cases without one.
    $list = $this->runOcc(['user:list', '--output=json', '--limit=100000']);
    $users = $list->success ? json_decode((string) ($list->data['output'] ?? ''), TRUE) : NULL;
    if (!is_array($users)) {
      $this->logNextcloudSsoFailure('occ user:list', (string) ($list->error ?? 'unreadable output'));
      return FALSE;
    }
    if (!array_key_exists($cloudUserId, $users)) {
      $added = $this->runOcc(
        ['user:add', '--password-from-env', '--display-name=' . $user->getAccountName(), $cloudUserId],
        ['OC_PASS=' . $password],
      );
      if (!$added->success) {
        $this->logNextcloudSsoFailure('occ user:add', (string) ($added->error ?? 'docker exec failed'));
        return FALSE;
      }
    }

    if ($this->getMountCredentials($user) !== NULL) {
      return TRUE;
    }
    $appPassword = $this->createAppPasswordViaOcc($cloudUserId);
    if ($appPassword === NULL) {
      return FALSE;
    }
    return $this->persistNextcloudCredentials($user, $cloudUserId, $appPassword);
  }

  /**
   * Whether ensureCredentials() would obtain credentials, without creating any.
   *
   * The create-project wizard checks a WissKI step before the project exists;
   * that check must not leave an app password in Nextcloud.
   *
   * @param \Drupal\user\UserInterface $owner
   *   The component owner.
   *
   * @return bool
   *   TRUE when stored credentials are valid or Flow B could create them.
   */
  public function canEnsureCredentials(UserInterface $owner): bool {
    return $this->getValidatedStoredNextcloudCredentials($owner) !== NULL
      || $this->canCreateAppPasswordViaBearer($owner);
  }

  /**
   * Says why no Drive credentials could be obtained, for the log.
   *
   * @param \Drupal\user\UserInterface $owner
   *   The user for whom ensureCredentials() or canEnsureCredentials() failed.
   *
   * @return string
   *   An English sentence for administrators.
   */
  public function describeMissingCredentials(UserInterface $owner): string {
    $stored = 'No usable stored app password (' . rtrim($this->describeMissingMountCredentials($owner), '.') . ')';
    if (!$this->nextcloudServiceActions->getUseBearerToken()) {
      return $stored . '; the Bearer flow is off (nextcloud.generalSettings.useBearerToken), so only Connected Accounts can connect Drive.';
    }
    if ((int) $this->currentUser->id() !== (int) $owner->id()) {
      return $stored . '; the Bearer flow works only for the owner in their own session.';
    }
    if (empty($this->oidcAccessToken->current())) {
      return $stored . '; the session has no OIDC access token (not logged in via SSO, or the token expired).';
    }
    return $stored . '; Nextcloud did not issue an app password for the OIDC token (see the Nextcloud SSO entries before this one).';
  }

  /**
   * Whether Flow B (OIDC Bearer) can create an app password for the owner.
   *
   * Only when Bearer is enabled (otherwise Login Flow v2 only) and the owner
   * is the current user with an access token in the session.
   */
  private function canCreateAppPasswordViaBearer(UserInterface $owner): bool {
    if (!$this->nextcloudServiceActions->getUseBearerToken()) {
      return FALSE;
    }
    if ((int) $this->currentUser->id() !== (int) $owner->id()) {
      return FALSE;
    }
    return !empty($this->oidcAccessToken->current());
  }

  /**
   * Creates a Nextcloud app password for the component owner.
   *
   * Uses the owner's OIDC token from their session. The current user must be
   * the owner (logged in via OIDC) for this to succeed.
   *
   * @param string $appName
   *   The app name (e.g. WissKI component machine name). Used as the token
   *   label in Nextcloud → Settings → Security.
   * @param \Drupal\user\UserInterface $owner
   *   The component owner. Must be the current user (logged in via OIDC).
   *
   * @return array|null
   *   Array with keys 'username' and 'appPassword' on success, NULL if skipped.
   *
   * @throws \Exception
   *   When the current user is not the owner, or when no OIDC token is
   *   available, or when the Nextcloud request fails.
   */
  public function createAppPassword(string $appName, UserInterface $owner): ?array {
    if ((int) $this->currentUser->id() !== (int) $owner->id()) {
      throw new \Exception('Nextcloud app password can only be created when the component owner is the current user. The owner must create the component while logged in via OIDC.');
    }

    // An expired token would only earn a 401 from Nextcloud.
    $token = $this->oidcAccessToken->current();
    if (empty($token)) {
      throw new \Exception('No valid OIDC access token found. The component owner must be logged in via OpenID Connect (Keycloak) to create a Nextcloud app password.');
    }

    $requestParams = [
      'appName' => 'SCS Manager (' . $owner->getAccountName() . ')',
      'token' => $token,
    ];

    // Resolve the Nextcloud username for the authenticated token.
    $getRequest = $this->nextcloudServiceActions->buildGetRequest($requestParams);
    $getResponse = $this->nextcloudServiceActions->makeRequest($getRequest);
    if (!$getResponse['success']) {
      $this->logNextcloudSsoFailure(
        'app password user lookup',
        (string) ($getResponse['error'] ?? 'unknown error')
      );
      throw new \Exception($this->getUserFacingSsoConnectionError());
    }

    $userBody = json_decode((string) $getResponse['data']['nextcloudResponse']->getBody()->getContents(), TRUE);
    $username = $userBody['ocs']['data']['id'] ?? NULL;
    if (empty($username)) {
      $this->logNextcloudSsoFailure('app password user lookup', 'cloud/user response missing username');
      throw new \Exception($this->getUserFacingSsoConnectionError());
    }

    // Create the app password (OCS getapppassword does not work for SSO bearer).
    $createRequest = $this->nextcloudServiceActions->buildCreateRequest($requestParams);
    $createResponse = $this->nextcloudServiceActions->makeRequest($createRequest);
    $appPassword = NULL;
    if ($createResponse['success']) {
      $createBody = json_decode((string) $createResponse['data']['nextcloudResponse']->getBody()->getContents(), TRUE);
      $appPassword = $createBody['ocs']['data']['apppassword'] ?? NULL;
    }
    else {
      $this->logNextcloudSsoFailure(
        'app password creation (OCS)',
        (string) ($createResponse['error'] ?? 'unknown error')
      );
    }

    if (empty($appPassword)) {
      $appPassword = $this->createAppPasswordViaOcc($username);
    }

    if (empty($appPassword)) {
      throw new \Exception($this->getUserFacingSsoConnectionError());
    }

    return [
      'username' => $username,
      'appPassword' => $appPassword,
    ];
  }

  /**
   * Normalizes Nextcloud username for user_oidc (adds prefix if raw UUID).
   *
   * When cloud/user returns a raw UUID, user_oidc expects the full username
   * with provider prefix (e.g. keycloak-{uuid}) for WebDAV/Basic auth.
   *
   * @param string $username
   *   Username from cloud/user (id field).
   *
   * @return string
   *   Normalized username with prefix if applicable.
   */
  public function normalizeNextcloudUsername(string $username): string {
    $prefix = $this->nextcloudServiceActions->getOidcUsernamePrefix();
    if (empty($prefix)) {
      return $username;
    }
    // If already has the prefix, return as-is.
    if (str_starts_with($username, $prefix)) {
      return $username;
    }
    // If it looks like a raw UUID (8-4-4-4-12 hex), add the prefix.
    if (preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $username)) {
      return $prefix . $username;
    }
    return $username;
  }

  /**
   * Adds a user to a Nextcloud group, e.g. a project's Team Folder group.
   *
   * Nextcloud copies Keycloak groups only when the user logs in to Drive, so
   * a new project's Team Folder stays hidden until then. Keycloak lists the
   * user in the same group, so the next login keeps this membership.
   *
   * @param string $groupId
   *   The Nextcloud group id (for projects: the Keycloak gid).
   * @param \Drupal\user\UserInterface $user
   *   The Drupal user.
   *
   * @return bool
   *   TRUE when the user is in the group afterwards.
   */
  public function addUserToGroup(string $groupId, UserInterface $user): bool {
    return $this->changeGroupMembership($groupId, $user, FALSE);
  }

  /**
   * Removes a user from a Nextcloud group.
   *
   * Without this, a removed project member keeps the Team Folder until their
   * next Drive login.
   *
   * @param string $groupId
   *   The Nextcloud group id (for projects: the Keycloak gid).
   * @param \Drupal\user\UserInterface $user
   *   The Drupal user.
   *
   * @return bool
   *   TRUE when the user is no longer in the group.
   */
  public function removeUserFromGroup(string $groupId, UserInterface $user): bool {
    return $this->changeGroupMembership($groupId, $user, TRUE);
  }

  /**
   * Adds or removes a group membership via the provisioning API.
   *
   * Users who never logged in to Drive have no Nextcloud account yet; they
   * are skipped with a notice and get their groups at the first login.
   */
  protected function changeGroupMembership(string $groupId, UserInterface $user, bool $remove): bool {
    // Nextcloud user ids are the raw Keycloak sub (user_oidc without prefix).
    $nextcloudUserId = $this->projectHelpers->getUserSsoUuid($user);
    if ($groupId === '' || $nextcloudUserId === NULL || $nextcloudUserId === '') {
      return FALSE;
    }

    $requestParams = ['groupId' => $groupId, 'userId' => $nextcloudUserId];
    $request = $remove
      ? $this->nextcloudServiceActions->buildRemoveUserFromGroupRequest($requestParams)
      : $this->nextcloudServiceActions->buildAddUserToGroupRequest($requestParams);
    $logger = $this->loggerFactory->get('soda_scs_manager');
    if (empty($request['success'])) {
      $logger->warning('Nextcloud group membership for user @user not changed: @error', [
        '@user' => $user->id(),
        '@error' => (string) ($request['error'] ?? 'request could not be built'),
      ]);
      return FALSE;
    }

    $response = $this->nextcloudServiceActions->makeRequest($request);
    $statusCode = NULL;
    if (!empty($response['success'])) {
      $decoded = json_decode((string) $response['data']['nextcloudResponse']->getBody(), TRUE);
      $statusCode = is_array($decoded) ? ($decoded['ocs']['meta']['statuscode'] ?? NULL) : NULL;
    }
    if ($statusCode === self::OCS_STATUS_OK) {
      return TRUE;
    }

    $level = $statusCode === self::OCS_STATUS_UNKNOWN_USER ? 'notice' : 'warning';
    $logger->log($level, 'Could not @action Nextcloud group @group for user @user (OCS status @status).', [
      '@action' => $remove ? 'leave' : 'join',
      '@group' => $groupId,
      '@user' => $user->id(),
      '@status' => $statusCode ?? 'none',
    ]);
    return FALSE;
  }

}
