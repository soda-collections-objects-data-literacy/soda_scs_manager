<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\openid_connect\OpenIDConnectSessionInterface;
use Drupal\openid_connect\Plugin\OpenIDConnectClientInterface;
use Drupal\soda_scs_manager\Service\SodaScsOidcAccessToken;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * The session's OIDC access token is refreshed before it is handed out.
 *
 * Issue 3642752: the Nextcloud bearer flow sent the expired access token of
 * a days-old session, and Nextcloud answered 401.
 */
#[CoversMethod(SodaScsOidcAccessToken::class, 'current')]
#[CoversMethod(SodaScsOidcAccessToken::class, 'hasExpiredLogin')]
#[Group('soda_scs_manager')]
class SodaScsOidcAccessTokenTest extends UnitTestCase {

  /**
   * The fixed "now" of the tests.
   */
  private const NOW = 1_800_000_000;

  /**
   * The token endpoint of the OpenID Connect client double.
   */
  private const TOKEN_ENDPOINT = 'https://sso.example.invalid/realms/test/protocol/openid-connect/token';

  /**
   * The session double.
   */
  private OpenIDConnectSessionInterface&MockObject $session;

  /**
   * The HTTP client double.
   */
  private ClientInterface&MockObject $httpClient;

  /**
   * The logger double.
   */
  private LoggerInterface&MockObject $logger;

  /**
   * The cache double that holds the refresh retry pause.
   */
  private CacheBackendInterface&MockObject $cache;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->session = $this->createMock(OpenIDConnectSessionInterface::class);
    $this->httpClient = $this->createMock(ClientInterface::class);
    $this->logger = $this->createMock(LoggerInterface::class);
    $this->cache = $this->createMock(CacheBackendInterface::class);
  }

  /**
   * A token that is still valid is returned without asking Keycloak.
   */
  public function testCurrentReturnsValidTokenWithoutRefresh(): void {
    $this->sessionHolds('old-access', self::NOW + 300, 'refresh-1');
    $this->httpClient->expects($this->never())->method('request');
    $this->session->expects($this->never())->method('saveAccessToken');

    $this->assertSame('old-access', $this->service()->current());
  }

  /**
   * A session without expiry time (older logins) counts as valid.
   */
  public function testCurrentReturnsTokenWithoutExpiryTime(): void {
    $this->sessionHolds('old-access', NULL, 'refresh-1');
    $this->httpClient->expects($this->never())->method('request');

    $this->assertSame('old-access', $this->service()->current());
  }

  /**
   * A session without access token gives NULL and no refresh.
   */
  public function testCurrentIsNullWithoutToken(): void {
    $this->sessionHolds(NULL, self::NOW - 60, 'refresh-1');
    $this->httpClient->expects($this->never())->method('request');

    $service = $this->service();
    $this->assertNull($service->current());
    $this->assertFalse($service->hasExpiredLogin(), 'No token at all is not an expired login.');
  }

  /**
   * An expired token is refreshed with the refresh token and saved back.
   */
  public function testCurrentRefreshesExpiredTokenAndSavesTokens(): void {
    $this->sessionHolds('old-access', self::NOW - 60, 'refresh-1');
    $this->httpClient->expects($this->once())->method('request')
      ->with('POST', self::TOKEN_ENDPOINT, $this->callback(function (array $options): bool {
        $this->assertSame([
          'grant_type' => 'refresh_token',
          'refresh_token' => 'refresh-1',
          'client_id' => 'scs-manager',
          'client_secret' => 'client-secret',
        ], $options['form_params']);
        $this->assertSame(10, $options['timeout']);
        return TRUE;
      }))
      ->willReturn(new Response(200, [], json_encode([
        'access_token' => 'new-access',
        'refresh_token' => 'refresh-2',
        'id_token' => 'id-2',
        'expires_in' => 300,
      ])));
    $this->session->expects($this->once())->method('saveAccessToken')->with('new-access');
    $this->session->expects($this->once())->method('saveRefreshToken')->with('refresh-2');
    $this->session->expects($this->once())->method('saveIdToken')->with('id-2');
    $this->session->expects($this->once())->method('saveExpireToken')->with(self::NOW + 300);
    $this->logger->expects($this->never())->method('notice');

    $this->assertSame('new-access', $this->service()->current());
  }

  /**
   * A token that expires within the margin is refreshed too.
   */
  public function testCurrentRefreshesTokenWithinExpiryMargin(): void {
    $this->sessionHolds('old-access', self::NOW + SodaScsOidcAccessToken::EXPIRY_MARGIN_SECONDS - 1, 'refresh-1');
    $this->httpClient->expects($this->once())->method('request')
      ->willReturn(new Response(200, [], json_encode(['access_token' => 'new-access'])));

    $this->assertSame('new-access', $this->service()->current());
  }

  /**
   * Without a refresh token the expired token is not handed out.
   */
  public function testCurrentIsNullWhenExpiredWithoutRefreshToken(): void {
    $this->sessionHolds('old-access', self::NOW - 60, NULL);
    $this->httpClient->expects($this->never())->method('request');
    $this->session->expects($this->never())->method('saveAccessToken');
    $this->logger->expects($this->once())->method('notice')
      ->with($this->stringContains('Could not refresh the expired OIDC access token'), $this->callback(
        static fn (array $context): bool => $context['@uid'] === 7 && !str_contains((string) $context['@reason'], 'old-access'),
      ));

    $this->assertNull($this->service()->current());
  }

  /**
   * A rejected refresh (Keycloak session ended) saves nothing.
   */
  public function testCurrentIsNullWhenKeycloakRejectsRefresh(): void {
    $this->sessionHolds('old-access', self::NOW - 60, 'refresh-1');
    $this->httpClient->method('request')->willThrowException(new ClientException(
      'invalid_grant',
      new Request('POST', self::TOKEN_ENDPOINT),
      new Response(400, [], '{"error":"invalid_grant"}'),
    ));
    $this->session->expects($this->never())->method('saveAccessToken');
    $this->session->expects($this->never())->method('saveRefreshToken');
    $this->session->expects($this->never())->method('saveExpireToken');
    $this->logger->expects($this->once())->method('notice');

    $this->assertNull($this->service()->current());
  }

  /**
   * A token endpoint answer without access token saves nothing.
   */
  public function testCurrentIsNullOnMalformedTokenAnswer(): void {
    $this->sessionHolds('old-access', self::NOW - 60, 'refresh-1');
    $this->httpClient->method('request')->willReturn(new Response(200, [], 'not json'));
    $this->session->expects($this->never())->method('saveAccessToken');
    $this->session->expects($this->never())->method('saveRefreshToken');

    $this->assertNull($this->service()->current());
  }

  /**
   * A failed refresh is not repeated within the same request.
   */
  public function testFailedRefreshAsksKeycloakOnlyOnce(): void {
    $this->sessionHolds('old-access', self::NOW - 60, 'refresh-1');
    $this->httpClient->expects($this->once())->method('request')
      ->willReturn(new Response(200, [], '{}'));
    $this->logger->expects($this->once())->method('notice');

    $service = $this->service();
    $this->assertNull($service->current());
    $this->assertNull($service->current());
  }

  /**
   * A failed refresh pauses this refresh token for the retry pause.
   */
  public function testFailedRefreshSetsRetryPauseForRefreshToken(): void {
    $this->sessionHolds('old-access', self::NOW - 60, 'refresh-1');
    $this->httpClient->method('request')->willThrowException(new ClientException(
      'invalid_grant',
      new Request('POST', self::TOKEN_ENDPOINT),
      new Response(400, [], '{"error":"invalid_grant"}'),
    ));
    $this->cache->method('get')->willReturn(FALSE);
    $this->cache->expects($this->once())->method('set')->with(
      'soda_scs_manager:oidc_refresh_failed:' . hash('sha256', 'refresh-1'),
      TRUE,
      self::NOW + SodaScsOidcAccessToken::REFRESH_RETRY_PAUSE_SECONDS,
    );

    $this->assertNull($this->service()->current());
  }

  /**
   * A paused refresh token is not sent to Keycloak again.
   */
  public function testCachedRetryPauseSkipsRefreshRequest(): void {
    $this->sessionHolds('old-access', self::NOW - 60, 'refresh-1');
    $this->cache->expects($this->once())->method('get')
      ->with('soda_scs_manager:oidc_refresh_failed:' . hash('sha256', 'refresh-1'))
      ->willReturn((object) ['data' => TRUE]);
    $this->httpClient->expects($this->never())->method('request');
    $this->session->expects($this->never())->method('saveAccessToken');
    $this->cache->expects($this->never())->method('set');

    $service = $this->service();
    $this->assertNull($service->current());
    $this->assertTrue($service->hasExpiredLogin());
  }

  /**
   * Without a refresh token no pause is stored (there is nothing to key it by).
   */
  public function testNoRetryPauseWithoutRefreshToken(): void {
    $this->sessionHolds('old-access', self::NOW - 60, NULL);
    $this->cache->expects($this->never())->method('get');
    $this->cache->expects($this->never())->method('set');

    $this->assertNull($this->service()->current());
  }

  /**
   * An expired token that cannot be refreshed is an expired login.
   */
  public function testHasExpiredLoginWhenRefreshFails(): void {
    $this->sessionHolds('old-access', self::NOW - 60, NULL);

    $this->assertTrue($this->service()->hasExpiredLogin());
  }

  /**
   * A valid token is not an expired login.
   */
  public function testHasExpiredLoginIsFalseForValidToken(): void {
    $this->sessionHolds('old-access', self::NOW + 300, 'refresh-1');

    $this->assertFalse($this->service()->hasExpiredLogin());
  }

  /**
   * Sets what the session double holds.
   */
  private function sessionHolds(?string $accessToken, ?int $expire, ?string $refreshToken): void {
    $this->session->method('retrieveAccessToken')->willReturn($accessToken);
    $this->session->method('retrieveExpireToken')->willReturn($expire);
    $this->session->method('retrieveRefreshToken')->willReturn($refreshToken);
    $this->session->method('retrieveClientName')->willReturn('keycloak');
  }

  /**
   * Builds the service with a "keycloak" client that has a token endpoint.
   */
  private function service(): SodaScsOidcAccessToken {
    $plugin = $this->createMock(OpenIDConnectClientInterface::class);
    $plugin->method('getConfiguration')->willReturn(['client_id' => 'scs-manager', 'client_secret' => 'client-secret']);
    $plugin->method('getEndpoints')->willReturn(['token' => self::TOKEN_ENDPOINT]);
    $client = $this->createMock(OpenIDConnectClientEntityInterface::class);
    $client->method('getPlugin')->willReturn($plugin);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->with('keycloak')->willReturn($client);
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->with('openid_connect_client')->willReturn($storage);

    $currentUser = $this->createMock(AccountProxyInterface::class);
    $currentUser->method('id')->willReturn(7);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(self::NOW);

    return new SodaScsOidcAccessToken(
      $this->cache,
      $currentUser,
      $entityTypeManager,
      $this->httpClient,
      $this->logger,
      $this->session,
      $time,
    );
  }

}
