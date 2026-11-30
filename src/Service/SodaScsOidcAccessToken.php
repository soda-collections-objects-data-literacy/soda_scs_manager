<?php

declare(strict_types=1);

namespace Drupal\soda_scs_manager\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\openid_connect\OpenIDConnectSessionInterface;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The OIDC access token of the current session, refreshed when it expired.
 *
 * Keycloak access tokens live minutes, Drupal sessions days. openid_connect
 * stores the refresh token but never uses it, so a token read from an old
 * session is rejected by Nextcloud with 401.
 */
class SodaScsOidcAccessToken {

  /**
   * A token that expires within this many seconds is refreshed first.
   */
  public const EXPIRY_MARGIN_SECONDS = 30;

  /**
   * Timeout of the token endpoint request, in seconds.
   */
  protected const REFRESH_TIMEOUT_SECONDS = 10;

  /**
   * Seconds before a refresh token that failed is tried again.
   *
   * Once the Keycloak session has ended, every page view would otherwise ask
   * Keycloak again, wait for it and log the failure.
   */
  public const REFRESH_RETRY_PAUSE_SECONDS = 300;

  /**
   * Set after a failed refresh, so one request asks Keycloak only once.
   */
  protected bool $refreshFailed = FALSE;

  public function __construct(
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
    #[Autowire(service: 'current_user')]
    protected AccountProxyInterface $currentUser,
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'http_client')]
    protected ClientInterface $httpClient,
    #[Autowire(service: 'logger.channel.soda_scs_manager')]
    protected LoggerInterface $logger,
    #[Autowire(service: 'openid_connect.session')]
    protected OpenIDConnectSessionInterface $session,
    #[Autowire(service: 'datetime.time')]
    protected TimeInterface $time,
  ) {}

  /**
   * Returns a usable access token of the current session.
   *
   * @return string|null
   *   The token, refreshed when it had expired; NULL when the session has
   *   none or the refresh failed (the user has to log in again).
   */
  public function current(): ?string {
    $token = $this->session->retrieveAccessToken(FALSE);
    if (empty($token)) {
      return NULL;
    }
    if (!$this->isExpired()) {
      return $token;
    }
    return $this->refresh();
  }

  /**
   * Whether the session had a token that expired and could not be refreshed.
   *
   * Callers use it to ask the user to log in again instead of showing a
   * generic connection error.
   */
  public function hasExpiredLogin(): bool {
    return !empty($this->session->retrieveAccessToken(FALSE)) && $this->current() === NULL;
  }

  /**
   * Whether the stored access token has expired or is about to.
   *
   * A session without an expiry time (older logins) counts as valid.
   */
  protected function isExpired(): bool {
    $expire = $this->session->retrieveExpireToken(FALSE);
    if ($expire === NULL) {
      return FALSE;
    }
    return $expire <= $this->time->getCurrentTime() + self::EXPIRY_MARGIN_SECONDS;
  }

  /**
   * Gets new tokens with the refresh token and stores them in the session.
   *
   * @return string|null
   *   The new access token, or NULL.
   */
  protected function refresh(): ?string {
    if ($this->refreshFailed) {
      return NULL;
    }
    $refreshToken = $this->session->retrieveRefreshToken(FALSE);
    $clientName = $this->session->retrieveClientName(FALSE);
    if (empty($refreshToken) || empty($clientName)) {
      return $this->refreshFailed('no refresh token or client in the session');
    }
    // Keyed by a hash of the refresh token: a new login brings a new one.
    $retryPauseCid = 'soda_scs_manager:oidc_refresh_failed:' . hash('sha256', $refreshToken);
    if ($this->cache->get($retryPauseCid)) {
      $this->refreshFailed = TRUE;
      return NULL;
    }

    $client = $this->entityTypeManager->getStorage('openid_connect_client')->load($clientName);
    if (!$client instanceof OpenIDConnectClientEntityInterface) {
      return $this->refreshFailed('OpenID Connect client ' . $clientName . ' not found', $retryPauseCid);
    }
    $plugin = $client->getPlugin();
    $configuration = $plugin->getConfiguration();
    $tokenEndpoint = (string) ($plugin->getEndpoints()['token'] ?? '');
    if ($tokenEndpoint === '') {
      return $this->refreshFailed('client ' . $clientName . ' has no token endpoint', $retryPauseCid);
    }

    try {
      $response = $this->httpClient->request('POST', $tokenEndpoint, [
        'form_params' => [
          'grant_type' => 'refresh_token',
          'refresh_token' => $refreshToken,
          'client_id' => (string) ($configuration['client_id'] ?? ''),
          'client_secret' => (string) ($configuration['client_secret'] ?? ''),
        ],
        'headers' => ['Accept' => 'application/json'],
        'timeout' => self::REFRESH_TIMEOUT_SECONDS,
      ]);
      $tokens = json_decode((string) $response->getBody(), TRUE);
    }
    catch (\Throwable $e) {
      // Keycloak answers 400 invalid_grant once the SSO session has ended.
      return $this->refreshFailed('token endpoint: ' . $e->getMessage(), $retryPauseCid);
    }

    if (!is_array($tokens) || empty($tokens['access_token']) || !is_string($tokens['access_token'])) {
      return $this->refreshFailed('token endpoint answer has no access token', $retryPauseCid);
    }

    $this->session->saveAccessToken($tokens['access_token']);
    if (!empty($tokens['refresh_token']) && is_string($tokens['refresh_token'])) {
      $this->session->saveRefreshToken($tokens['refresh_token']);
    }
    if (!empty($tokens['id_token']) && is_string($tokens['id_token'])) {
      // The logout sends it as id_token_hint.
      $this->session->saveIdToken($tokens['id_token']);
    }
    if (isset($tokens['expires_in']) && is_numeric($tokens['expires_in'])) {
      $this->session->saveExpireToken($this->time->getCurrentTime() + (int) $tokens['expires_in']);
    }
    return $tokens['access_token'];
  }

  /**
   * Logs why the refresh failed and remembers it.
   *
   * @param string $reason
   *   The cause, without token values.
   * @param string|null $retryPauseCid
   *   Cache id that pauses further attempts with this refresh token.
   *
   * @return null
   *   Always NULL, for the caller to return.
   */
  protected function refreshFailed(string $reason, ?string $retryPauseCid = NULL): null {
    $this->refreshFailed = TRUE;
    if ($retryPauseCid !== NULL) {
      $this->cache->set($retryPauseCid, TRUE, $this->time->getCurrentTime() + self::REFRESH_RETRY_PAUSE_SECONDS);
    }
    $this->logger->notice('Could not refresh the expired OIDC access token of user @uid: @reason', [
      '@uid' => $this->currentUser->id(),
      '@reason' => $reason,
    ]);
    return NULL;
  }

}
