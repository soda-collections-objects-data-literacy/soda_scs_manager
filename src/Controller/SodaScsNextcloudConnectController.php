<?php

declare(strict_types=1);

namespace Drupal\soda_scs_manager\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\soda_scs_manager\Helpers\SodaScsKeycloakHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsNextcloudHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsProjectHelpers;
use Drupal\soda_scs_manager\RequestActions\SodaScsNextcloudServiceActions;
use Drupal\soda_scs_manager\Service\NextcloudMountManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controller for Nextcloud Connect flow (Login Flow v2).
 *
 * User logs in to Nextcloud once via popup; we store the login name in
 * Keycloak and the app password encrypted in Drupal, then mount via the
 * sidecar.
 *
 * @see https://docs.nextcloud.com/server/stable/developer_manual/client_apis/LoginFlow/
 */
class SodaScsNextcloudConnectController extends ControllerBase {

  /**
   * Constructs the controller.
   */
  public function __construct(
    protected SodaScsNextcloudServiceActions $nextcloudServiceActions,
    protected SodaScsKeycloakHelpers $keycloakHelpers,
    protected SodaScsNextcloudHelpers $nextcloudHelpers,
    protected SodaScsProjectHelpers $projectHelpers,
    protected NextcloudMountManager $mountManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('soda_scs_manager.nextcloud_service.actions'),
      $container->get('soda_scs_manager.keycloak_service.helpers'),
      $container->get('soda_scs_manager.nextcloud.helpers'),
      $container->get('soda_scs_manager.project.helpers'),
      $container->get('soda_scs_manager.nextcloud_mount.manager'),
    );
  }

  /**
   * Initiates Nextcloud Login Flow v2.
   *
   * POST to Nextcloud /index.php/login/v2, returns login URL and poll token.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON with loginUrl, pollToken, pollEndpoint.
   */
  public function init(): JsonResponse {
    if ($this->currentUser()->isAnonymous()) {
      return new JsonResponse(['error' => 'Unauthorized'], 401);
    }

    $appName = 'SCS Manager (' . $this->currentUser()->getAccountName() . ')';
    $request = $this->nextcloudServiceActions->buildLoginFlowV2InitRequest($appName);
    $response = $this->nextcloudServiceActions->makeRequest($request);

    if (!$response['success']) {
      return new JsonResponse([
        'error' => $response['error'] ?? 'Failed to initiate Nextcloud login',
      ], 502);
    }

    $body = json_decode(
      (string) $response['data']['nextcloudResponse']->getBody(),
      TRUE
    );
    $login = $body['login'] ?? NULL;
    $poll = $body['poll'] ?? NULL;

    if (empty($login) || empty($poll['token']) || empty($poll['endpoint'])) {
      return new JsonResponse([
        'error' => 'Invalid Nextcloud login flow response',
      ], 502);
    }

    return new JsonResponse([
      'loginUrl' => $login,
      'pollToken' => $poll['token'],
      'pollEndpoint' => $poll['endpoint'],
    ]);
  }

  /**
   * Polls Nextcloud for login completion and stores credentials in Keycloak.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   Request with pollToken and pollEndpoint (POST body or query).
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   JSON with success or error.
   */
  public function poll(Request $request): Response {
    if ($this->currentUser()->isAnonymous()) {
      return new JsonResponse(['error' => 'Unauthorized'], 401);
    }

    $pollToken = $request->request->get('pollToken') ?? $request->query->get('pollToken');
    $pollEndpoint = $request->request->get('pollEndpoint') ?? $request->query->get('pollEndpoint');

    if (empty($pollToken) || empty($pollEndpoint)) {
      return new JsonResponse([
        'error' => 'Missing pollToken or pollEndpoint',
      ], 400);
    }

    $appName = 'SCS Manager (' . $this->currentUser()->getAccountName() . ')';
    $pollRequest = $this->nextcloudServiceActions->buildLoginFlowV2PollRequest(
      $pollEndpoint,
      $pollToken,
      $appName
    );
    $response = $this->nextcloudServiceActions->makeRequest($pollRequest);

    $statusCode = $response['statusCode'] ?? 0;
    if (!$response['success']) {
      // 404 = user has not completed login yet, keep polling.
      if ($statusCode === 404) {
        return new JsonResponse(['pending' => TRUE], 200);
      }
      return new JsonResponse([
        'error' => $response['error'] ?? 'Poll request failed',
      ], 200);
    }

    if ($statusCode === 404) {
      return new JsonResponse(['pending' => TRUE], 200);
    }

    if ($statusCode !== 200) {
      return new JsonResponse([
        'error' => 'Unexpected poll response: ' . $statusCode,
      ], 502);
    }

    $body = json_decode(
      (string) $response['data']['nextcloudResponse']->getBody(),
      TRUE
    );
    $loginName = $body['loginName'] ?? $body['login_name'] ?? NULL;
    $appPassword = $body['appPassword'] ?? $body['app_password'] ?? NULL;

    if (empty($loginName) || empty($appPassword)) {
      return new JsonResponse([
        'error' => 'Invalid credentials in poll response',
      ], 502);
    }

    $user = $this->entityTypeManager()->getStorage('user')->load($this->currentUser()->id());
    if (!$user) {
      return new JsonResponse(['error' => 'User not found'], 500);
    }

    $keycloakUserId = $this->projectHelpers->getUserSsoUuid($user);
    if (empty($keycloakUserId)) {
      return new JsonResponse([
        'error' => 'User is not linked to Keycloak. Log in via Keycloak first.',
      ], 400);
    }

    if (!$this->nextcloudHelpers->storedUsernameMatchesKeycloakSub($keycloakUserId, $loginName)) {
      return new JsonResponse([
        'error' => $this->t('The Nextcloud account you logged into does not match your Keycloak user. Log out of Nextcloud in the popup, then sign in with the same Keycloak account you use for SCS Manager.'),
        'expected' => $this->nextcloudHelpers->expectedNextcloudUsernameForKeycloakId($keycloakUserId),
        'received' => $loginName,
      ], 400);
    }

    if (!$this->nextcloudHelpers->persistNextcloudCredentials($user, $loginName, $appPassword)) {
      return new JsonResponse([
        'error' => 'Failed to store Nextcloud credentials',
      ], 500);
    }

    // Best-effort mount; reconciler retries if the sidecar is briefly down.
    $this->mountManager->ensureMounted($user);

    return new JsonResponse([
      'success' => TRUE,
      'loginName' => $loginName,
    ]);
  }

  /**
   * Checks Nextcloud connection status.
   *
   * When Bearer mode is enabled, ensures app-password credentials exist in
   * Keycloak (via ensureCredentials) so WissKI/JupyterHub can use them — a
   * successful token probe alone is not enough.
   *
   * Falls back to stored credentials from Login Flow v2 when Bearer fails.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON with connected, method ('bearer'|'stored'), and optionally username.
   */
  public function status(): JsonResponse {
    if ($this->currentUser()->isAnonymous()) {
      return new JsonResponse([
        'connected' => FALSE,
        'method' => NULL,
      ], 200);
    }

    $user = $this->entityTypeManager()->getStorage('user')->load($this->currentUser()->id());
    if (!$user) {
      return new JsonResponse([
        'connected' => FALSE,
        'method' => NULL,
      ], 200);
    }

    $bearerError = NULL;
    if ($this->nextcloudServiceActions->getUseBearerToken()) {
      $hadStored = $this->nextcloudHelpers->getValidatedStoredNextcloudCredentials($user) !== NULL;
      $appName = 'SCS Manager (' . $user->getAccountName() . ')';
      $credentials = $this->nextcloudHelpers->ensureCredentials($user, $appName);
      if ($credentials !== NULL) {
        return new JsonResponse([
          'connected' => TRUE,
          'method' => $hadStored ? 'stored' : 'bearer',
          'username' => $credentials['username'],
          'credentials_ready' => TRUE,
        ], 200);
      }

      if ($this->nextcloudHelpers->isLoginExpired($user)) {
        return new JsonResponse([
          'connected' => FALSE,
          'method' => NULL,
          'bearer_error' => $this->nextcloudHelpers->getUserFacingLoginExpiredError(),
          'login_expired' => TRUE,
        ], 200);
      }

      try {
        $this->nextcloudHelpers->testNextcloudToken($user);
        $this->getLogger('soda_scs_manager')->warning(
          'Nextcloud SSO token validated but app credentials could not be provisioned for user @uid.',
          ['@uid' => $user->id()]
        );
      }
      catch (\Exception $e) {
        $this->getLogger('soda_scs_manager')->warning(
          'Nextcloud SSO status check failed for user @uid: @error',
          ['@uid' => $user->id(), '@error' => $e->getMessage()]
        );
      }
      $bearerError = $this->nextcloudHelpers->getUserFacingSsoConnectionError();
    }

    $keycloakUserId = $this->projectHelpers->getUserSsoUuid($user);
    if (empty($keycloakUserId)) {
      return new JsonResponse([
        'connected' => FALSE,
        'method' => NULL,
        'bearer_error' => $bearerError,
      ], 200);
    }

    $stored = $this->nextcloudHelpers->getValidatedStoredNextcloudCredentials($user);
    $storedConnected = $stored !== NULL;

    return new JsonResponse([
      'connected' => $storedConnected,
      'method' => $storedConnected ? 'stored' : NULL,
      'username' => $stored['username'] ?? NULL,
      'bearer_error' => $bearerError,
      'needs_reconnect' => !$storedConnected && $bearerError === NULL,
    ], 200);
  }

}
