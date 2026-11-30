<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\Helpers;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\openid_connect\OpenIDConnectSessionInterface;
use Drupal\soda_scs_manager\Helpers\SodaScsContainerHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsKeycloakHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsNextcloudHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsProjectHelpers;
use Drupal\soda_scs_manager\RequestActions\SodaScsNextcloudServiceActions;
use Drupal\soda_scs_manager\Service\NextcloudMountCredentialsStore;
use Drupal\soda_scs_manager\Service\SodaScsOidcAccessToken;
use Drupal\soda_scs_manager\ValueObject\SodaScsResult;
use Drupal\Tests\UnitTestCase;
use Drupal\user\UserInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Tests SodaScsNextcloudHelpers.
 */
#[CoversMethod(SodaScsNextcloudHelpers::class, 'addUserToGroup')]
#[CoversMethod(SodaScsNextcloudHelpers::class, 'expectedNextcloudUsernameForKeycloakId')]
#[CoversMethod(SodaScsNextcloudHelpers::class, 'storedUsernameMatchesKeycloakSub')]
#[CoversMethod(SodaScsNextcloudHelpers::class, 'buildProjectFilesUrl')]
#[CoversMethod(SodaScsNextcloudHelpers::class, 'isKeycloakUserMissing')]
#[CoversMethod(SodaScsNextcloudHelpers::class, 'canEnsureCredentials')]
#[CoversMethod(SodaScsNextcloudHelpers::class, 'ensureAccountViaOcc')]
#[CoversMethod(SodaScsNextcloudHelpers::class, 'ensureCredentials')]
#[CoversMethod(SodaScsNextcloudHelpers::class, 'testStoredCredentials')]
#[CoversMethod(SodaScsNextcloudHelpers::class, 'getValidatedStoredNextcloudCredentials')]
#[Group('soda_scs_manager')]
class SodaScsNextcloudHelpersTest extends UnitTestCase {

  /**
   * Builds a helper with a fixed OIDC username prefix.
   */
  private function createHelper(
    string $prefix = 'keycloak-',
    ?SodaScsNextcloudServiceActions $nextcloudActions = NULL,
    ?SodaScsProjectHelpers $projectHelpers = NULL,
    ?SodaScsKeycloakHelpers $keycloakHelpers = NULL,
    ?AccountProxyInterface $currentUser = NULL,
    ?OpenIDConnectSessionInterface $openIdConnectSession = NULL,
    ?SodaScsContainerHelpers $containerHelpers = NULL,
    ?NextcloudMountCredentialsStore $credentialsStore = NULL,
    ?LoggerChannelInterface $logger = NULL,
    ?CacheBackendInterface $cache = NULL,
  ): SodaScsNextcloudHelpers {
    $nextcloudActions ??= $this->createMock(SodaScsNextcloudServiceActions::class);
    $nextcloudActions->method('getOidcUsernamePrefix')->willReturn($prefix);

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static function (string $key) {
      return match ($key) {
        'nextcloud.generalSettings.keycloakUsernameAttr' => 'nextcloud_login_name',
        'nextcloud.generalSettings.keycloakAppPasswordAttr' => 'nextcloud_app_password',
        default => NULL,
      };
    });

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('soda_scs_manager.settings')->willReturn($config);

    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($logger ?? $this->createMock(LoggerChannelInterface::class));

    return new SodaScsNextcloudHelpers(
      $nextcloudActions,
      $configFactory,
      $currentUser ?? $this->createMock(AccountProxyInterface::class),
      $this->createMock(MessengerInterface::class),
      $openIdConnectSession ?? $this->createMock(OpenIDConnectSessionInterface::class),
      $keycloakHelpers ?? $this->createMock(SodaScsKeycloakHelpers::class),
      $projectHelpers ?? $this->createMock(SodaScsProjectHelpers::class),
      $loggerFactory,
      $containerHelpers ?? $this->createMock(SodaScsContainerHelpers::class),
      $credentialsStore ?? $this->createMock(NextcloudMountCredentialsStore::class),
      $cache ?? $this->createMock(CacheBackendInterface::class),
      $this->oidcAccessTokenFromSession($openIdConnectSession),
    );
  }

  /**
   * An OIDC token service that hands out the session's token unchanged.
   */
  private function oidcAccessTokenFromSession(?OpenIDConnectSessionInterface $session): SodaScsOidcAccessToken {
    $oidcAccessToken = $this->createMock(SodaScsOidcAccessToken::class);
    $oidcAccessToken->method('current')->willReturnCallback(
      static fn (): ?string => $session?->retrieveAccessToken(FALSE),
    );
    return $oidcAccessToken;
  }

  /**
   * Builds Nextcloud actions whose group request answers an OCS status.
   */
  private function createGroupActions(int $ocsStatus): SodaScsNextcloudServiceActions {
    $actions = $this->createMock(SodaScsNextcloudServiceActions::class);
    $actions->method('buildAddUserToGroupRequest')
      ->with(['groupId' => '10069', 'userId' => 'sub-1'])
      ->willReturn(['success' => TRUE, 'method' => 'POST', 'route' => 'https://drive.test', 'headers' => []]);
    $actions->method('makeRequest')->willReturn([
      'success' => TRUE,
      'data' => [
        'nextcloudResponse' => new Response(200, [], json_encode([
          'ocs' => ['meta' => ['statuscode' => $ocsStatus], 'data' => []],
        ])),
      ],
    ]);
    return $actions;
  }

  /**
   * Builds project helpers that resolve the given SSO UUID.
   */
  private function createProjectHelpers(?string $ssoUuid): SodaScsProjectHelpers {
    $projectHelpers = $this->createMock(SodaScsProjectHelpers::class);
    $projectHelpers->method('getUserSsoUuid')->willReturn($ssoUuid);
    return $projectHelpers;
  }

  /**
   * Tests that addUserToGroup() follows OCS status.
   */
  #[DataProvider('groupStatusProvider')]
  public function testAddUserToGroupFollowsOcsStatus(int $ocsStatus, bool $expected): void {
    $helper = $this->createHelper('', $this->createGroupActions($ocsStatus), $this->createProjectHelpers('sub-1'));
    $this->assertSame($expected, $helper->addUserToGroup('10069', $this->createMock(UserInterface::class)));
  }

  /**
   * @return array<string, array{0: int, 1: bool}>
   */
  public static function groupStatusProvider(): array {
    return [
      'added' => [100, TRUE],
      'no Drive account yet' => [103, FALSE],
      'unknown group' => [102, FALSE],
    ];
  }

  /**
   * Tests that addUserToGroup() skips users without SSO.
   */
  public function testAddUserToGroupSkipsUsersWithoutSso(): void {
    $actions = $this->createMock(SodaScsNextcloudServiceActions::class);
    $actions->expects($this->never())->method('makeRequest');
    $helper = $this->createHelper('', $actions, $this->createProjectHelpers(NULL));
    $this->assertFalse($helper->addUserToGroup('10069', $this->createMock(UserInterface::class)));
  }

  /**
   * Tests expectedNextcloudUsernameForKeycloakId().
   */
  public function testExpectedNextcloudUsernameForKeycloakId(): void {
    $helper = $this->createHelper();
    $sub = '4e25a3ff-b955-4731-9c56-9e67a858828d';
    $this->assertSame(
      'keycloak-4e25a3ff-b955-4731-9c56-9e67a858828d',
      $helper->expectedNextcloudUsernameForKeycloakId($sub)
    );
  }

  /**
   * Tests storedUsernameMatchesKeycloakSub().
   */
  public function testStoredUsernameMatchesKeycloakSub(): void {
    $helper = $this->createHelper();
    $sub = '4e25a3ff-b955-4731-9c56-9e67a858828d';

    $this->assertTrue($helper->storedUsernameMatchesKeycloakSub(
      $sub,
      'keycloak-4e25a3ff-b955-4731-9c56-9e67a858828d'
    ));
    $this->assertTrue($helper->storedUsernameMatchesKeycloakSub(
      $sub,
      '4e25a3ff-b955-4731-9c56-9e67a858828d'
    ));
    $this->assertFalse($helper->storedUsernameMatchesKeycloakSub(
      $sub,
      'keycloak-c51612d0-52db-40b4-bc33-5141e8e99d45'
    ));
  }

  /**
   * Tests buildProjectFilesUrl().
   */
  public function testBuildProjectFilesUrl(): void {
    $this->assertSame(
      'https://drive.dev-scs.sammlungen.io/apps/files/files?dir=/rnsrk%20default%20project',
      SodaScsNextcloudHelpers::buildProjectFilesUrl(
        'https://drive.dev-scs.sammlungen.io/',
        'rnsrk default project',
      ),
    );
  }

  /**
   * A user whose Keycloak account answers "not found" is missing.
   */
  public function testIsKeycloakUserMissingAsksKeycloakWithTheSsoUuid(): void {
    $keycloakHelpers = $this->createMock(SodaScsKeycloakHelpers::class);
    $keycloakHelpers->expects($this->once())->method('isKeycloakUserMissing')->with('sub-1')->willReturn(TRUE);
    $helper = $this->createHelper('', NULL, $this->createProjectHelpers('sub-1'), $keycloakHelpers);

    $this->assertTrue($helper->isKeycloakUserMissing($this->createMock(UserInterface::class)));
  }

  /**
   * Keycloak that still knows the user means the user is not missing.
   */
  public function testIsKeycloakUserMissingIsFalseWhenKeycloakKnowsTheUser(): void {
    $keycloakHelpers = $this->createMock(SodaScsKeycloakHelpers::class);
    $keycloakHelpers->method('isKeycloakUserMissing')->willReturn(FALSE);
    $helper = $this->createHelper('', NULL, $this->createProjectHelpers('sub-1'), $keycloakHelpers);

    $this->assertFalse($helper->isKeycloakUserMissing($this->createMock(UserInterface::class)));
  }

  /**
   * Without an SSO link nothing is asked and the user is not called missing.
   */
  #[DataProvider('provideNoSsoUuid')]
  public function testIsKeycloakUserMissingIsFalseWithoutSsoLink(?string $ssoUuid): void {
    $keycloakHelpers = $this->createMock(SodaScsKeycloakHelpers::class);
    $keycloakHelpers->expects($this->never())->method('isKeycloakUserMissing');
    $helper = $this->createHelper('', NULL, $this->createProjectHelpers($ssoUuid), $keycloakHelpers);

    $this->assertFalse($helper->isKeycloakUserMissing($this->createMock(UserInterface::class)));
  }

  /**
   * SSO UUIDs that count as no link.
   *
   * @return array<string, array{0: string|null}>
   *   The values.
   */
  public static function provideNoSsoUuid(): array {
    return [
      'null' => [NULL],
      'empty string' => [''],
    ];
  }

  /**
   * Only Flow B with the owner's own token counts; nothing is requested.
   *
   * The owner has no stored credentials (no SSO link), so the result depends
   * on the Bearer setting, the current user and the session token alone.
   */
  #[DataProvider('provideBearerSituations')]
  public function testCanEnsureCredentialsCreatesNothing(bool $useBearer, int $currentUserId, ?string $token, bool $expected): void {
    $nextcloudActions = $this->createMock(SodaScsNextcloudServiceActions::class);
    $nextcloudActions->method('getUseBearerToken')->willReturn($useBearer);
    $nextcloudActions->expects($this->never())->method('makeRequest');

    $currentUser = $this->createMock(AccountProxyInterface::class);
    $currentUser->method('id')->willReturn($currentUserId);
    $session = $this->createMock(OpenIDConnectSessionInterface::class);
    $session->method('retrieveAccessToken')->willReturn($token);

    $owner = $this->createMock(UserInterface::class);
    $owner->method('id')->willReturn(5);

    $helper = $this->createHelper(
      nextcloudActions: $nextcloudActions,
      projectHelpers: $this->createProjectHelpers(NULL),
      currentUser: $currentUser,
      openIdConnectSession: $session,
    );

    $this->assertSame($expected, $helper->canEnsureCredentials($owner));
  }

  /**
   * Bearer setting, current user ID, session token, expected result.
   */
  public static function provideBearerSituations(): array {
    return [
      'Bearer disabled' => [FALSE, 5, 'token', FALSE],
      'another user' => [TRUE, 6, 'token', FALSE],
      'no token' => [TRUE, 5, NULL, FALSE],
      'own token' => [TRUE, 5, 'token', TRUE],
    ];
  }

  /**
   * The Nextcloud account of a service account is created with its password.
   *
   * Issue 3640913. The occ exec in the Nextcloud container is a double.
   */
  public function testEnsureAccountViaOccCreatesMissingAccountAndStoresAppPassword(): void {
    $calls = [];
    $containerHelpers = $this->occHelpers($calls, [
      'user:list' => SodaScsResult::success(['output' => '{"other-id":"Other"}'], 'ok'),
      'user:add' => SodaScsResult::success(['output' => 'The account "sub-1" was created successfully'], 'ok'),
      'user:add-app-password' => SodaScsResult::success(['output' => "app password:\n  mount-secret"], 'ok'),
    ]);
    $credentialsStore = $this->createMock(NextcloudMountCredentialsStore::class);
    $user = $this->createMock(UserInterface::class);
    $user->method('getAccountName')->willReturn('scs_demo');
    $credentialsStore->expects($this->once())->method('setAppPassword')->with($user, 'mount-secret');
    $keycloakHelpers = $this->createMock(SodaScsKeycloakHelpers::class);
    $keycloakHelpers->expects($this->once())->method('setKeycloakUserAttributes')
      ->with('sub-1', ['nextcloud_login_name' => ['sub-1']])->willReturn(TRUE);
    $helper = $this->createHelper('', NULL, $this->createProjectHelpers('sub-1'), $keycloakHelpers, NULL, NULL, $containerHelpers, $credentialsStore);

    $this->assertTrue($helper->ensureAccountViaOcc($user, 'login-secret'));

    $this->assertSame(['user:list', 'user:add', 'user:add-app-password'], array_column($calls, 'command'));
    $add = $calls[1]['request'];
    $this->assertSame('www-data', $add['user']);
    $this->assertSame(
      [
        'php',
        '/var/www/html/occ',
        'user:add',
        '--password-from-env',
        '--display-name=scs_demo',
        'sub-1',
        '-n',
        '--no-warnings',
      ],
      $add['cmd'],
    );
    $this->assertSame(['OC_PASS=login-secret'], $add['env']);
    $this->assertStringNotContainsString('login-secret', implode(' ', $add['cmd']));
    $this->assertSame('sub-1', $calls[2]['request']['cmd'][3]);
  }

  /**
   * An account that exists is not created again.
   */
  public function testEnsureAccountViaOccKeepsExistingAccount(): void {
    $calls = [];
    $containerHelpers = $this->occHelpers($calls, [
      'user:list' => SodaScsResult::success(['output' => '{"sub-1":"scs_demo"}'], 'ok'),
      'user:add-app-password' => SodaScsResult::success(['output' => 'app password: mount-secret'], 'ok'),
    ]);
    $keycloakHelpers = $this->createMock(SodaScsKeycloakHelpers::class);
    $keycloakHelpers->method('setKeycloakUserAttributes')->willReturn(TRUE);
    $helper = $this->createHelper('', NULL, $this->createProjectHelpers('sub-1'), $keycloakHelpers, NULL, NULL, $containerHelpers);

    $this->assertTrue($helper->ensureAccountViaOcc($this->createMock(UserInterface::class), 'login-secret'));

    $this->assertSame(['user:list', 'user:add-app-password'], array_column($calls, 'command'));
  }

  /**
   * Stored mount credentials are kept: no second app password is created.
   */
  public function testEnsureAccountViaOccKeepsStoredMountCredentials(): void {
    $calls = [];
    $containerHelpers = $this->occHelpers($calls, [
      'user:list' => SodaScsResult::success(['output' => '{"sub-1":"scs_demo"}'], 'ok'),
    ]);
    $keycloakHelpers = $this->createMock(SodaScsKeycloakHelpers::class);
    $keycloakHelpers->method('getKeycloakUserAttributes')->willReturn(['nextcloud_login_name' => ['sub-1']]);
    $keycloakHelpers->expects($this->never())->method('setKeycloakUserAttributes');
    $credentialsStore = $this->createMock(NextcloudMountCredentialsStore::class);
    $credentialsStore->method('getAppPassword')->willReturn('mount-secret');
    $credentialsStore->expects($this->never())->method('setAppPassword');
    $helper = $this->createHelper('', NULL, $this->createProjectHelpers('sub-1'), $keycloakHelpers, NULL, NULL, $containerHelpers, $credentialsStore);

    $this->assertTrue($helper->ensureAccountViaOcc($this->createMock(UserInterface::class), 'login-secret'));

    $this->assertSame(['user:list'], array_column($calls, 'command'));
  }

  /**
   * The occ user is the Keycloak sub without the OIDC username prefix.
   */
  public function testEnsureAccountViaOccStripsTheOidcPrefixOfTheSub(): void {
    $sub = '4e25a3ff-b955-4731-9c56-9e67a858828d';
    $calls = [];
    $containerHelpers = $this->occHelpers($calls, [
      'user:list' => SodaScsResult::success(['output' => '[]'], 'ok'),
      'user:add' => SodaScsResult::success(['output' => 'ok'], 'ok'),
      'user:add-app-password' => SodaScsResult::success(['output' => 'app password: mount-secret'], 'ok'),
    ]);
    $keycloakHelpers = $this->createMock(SodaScsKeycloakHelpers::class);
    $keycloakHelpers->method('setKeycloakUserAttributes')->willReturn(TRUE);
    $helper = $this->createHelper('keycloak-', NULL, $this->createProjectHelpers('keycloak-' . $sub), $keycloakHelpers, NULL, NULL, $containerHelpers);

    $this->assertTrue($helper->ensureAccountViaOcc($this->createMock(UserInterface::class), 'login-secret'));

    $this->assertContains($sub, $calls[1]['request']['cmd']);
  }

  /**
   * A failing or unreadable user list creates nothing.
   */
  #[DataProvider('unreadableUserListProvider')]
  public function testEnsureAccountViaOccCreatesNothingWhenUserListFails(SodaScsResult $listAnswer): void {
    $calls = [];
    $containerHelpers = $this->occHelpers($calls, ['user:list' => $listAnswer]);
    $credentialsStore = $this->createMock(NextcloudMountCredentialsStore::class);
    $credentialsStore->expects($this->never())->method('setAppPassword');
    $helper = $this->createHelper('', NULL, $this->createProjectHelpers('sub-1'), NULL, NULL, NULL, $containerHelpers, $credentialsStore);

    $this->assertFalse($helper->ensureAccountViaOcc($this->createMock(UserInterface::class), 'login-secret'));

    $this->assertSame(['user:list'], array_column($calls, 'command'));
  }

  /**
   * Answers of the user list that the helper cannot read.
   *
   * @return array<string, array{0: \Drupal\soda_scs_manager\ValueObject\SodaScsResult}>
   *   The data sets, by the way the answer is unusable.
   */
  public static function unreadableUserListProvider(): array {
    return [
      'exec failed' => [new SodaScsResult(FALSE, NULL, 'container is not running', 'failed')],
      'not json' => [SodaScsResult::success(['output' => 'Nextcloud is in maintenance mode'], 'ok')],
      'empty output' => [SodaScsResult::success(['output' => ''], 'ok')],
    ];
  }

  /**
   * A failing account creation stops before any app password exists.
   */
  public function testEnsureAccountViaOccStopsWhenUserAddFails(): void {
    $calls = [];
    $containerHelpers = $this->occHelpers($calls, [
      'user:list' => SodaScsResult::success(['output' => '[]'], 'ok'),
      'user:add' => new SodaScsResult(FALSE, NULL, 'password rejected', 'failed'),
    ]);
    $credentialsStore = $this->createMock(NextcloudMountCredentialsStore::class);
    $credentialsStore->expects($this->never())->method('setAppPassword');
    $helper = $this->createHelper('', NULL, $this->createProjectHelpers('sub-1'), NULL, NULL, NULL, $containerHelpers, $credentialsStore);

    $this->assertFalse($helper->ensureAccountViaOcc($this->createMock(UserInterface::class), 'login-secret'));

    $this->assertSame(['user:list', 'user:add'], array_column($calls, 'command'));
  }

  /**
   * An app password that occ does not print is a failure, nothing is stored.
   */
  public function testEnsureAccountViaOccFailsWhenAppPasswordIsMissing(): void {
    $calls = [];
    $containerHelpers = $this->occHelpers($calls, [
      'user:list' => SodaScsResult::success(['output' => '{"sub-1":"scs_demo"}'], 'ok'),
      'user:add-app-password' => SodaScsResult::success(['output' => 'Something else'], 'ok'),
    ]);
    $credentialsStore = $this->createMock(NextcloudMountCredentialsStore::class);
    $credentialsStore->expects($this->never())->method('setAppPassword');
    $helper = $this->createHelper('', NULL, $this->createProjectHelpers('sub-1'), NULL, NULL, NULL, $containerHelpers, $credentialsStore);

    $this->assertFalse($helper->ensureAccountViaOcc($this->createMock(UserInterface::class), 'login-secret'));
  }

  /**
   * Without a Keycloak link or without a password nothing runs in Nextcloud.
   */
  public function testEnsureAccountViaOccNeedsSsoLinkAndPassword(): void {
    $containerHelpers = $this->createMock(SodaScsContainerHelpers::class);
    $containerHelpers->expects($this->never())->method('executeDockerExecCommand');

    $withoutLink = $this->createHelper('', NULL, $this->createProjectHelpers(NULL), NULL, NULL, NULL, $containerHelpers);
    $this->assertFalse($withoutLink->ensureAccountViaOcc($this->createMock(UserInterface::class), 'login-secret'));

    $withoutPassword = $this->createHelper('', NULL, $this->createProjectHelpers('sub-1'), NULL, NULL, NULL, $containerHelpers);
    $this->assertFalse($withoutPassword->ensureAccountViaOcc($this->createMock(UserInterface::class), ''));
  }

  /**
   * A failing app password creation is logged once, then paused.
   *
   * Flow B is possible (Bearer on, the owner is the current user with a
   * token), but Nextcloud rejects the user lookup, so createAppPassword()
   * throws. The cause is logged once with the user, the user-facing text is
   * not logged again, and a second call within the pause does not ask
   * Nextcloud again.
   */
  public function testEnsureCredentialsLogsCauseOnceAndPausesRetries(): void {
    $nextcloudActions = $this->createMock(SodaScsNextcloudServiceActions::class);
    $nextcloudActions->method('getUseBearerToken')->willReturn(TRUE);
    $nextcloudActions->method('buildGetRequest')->willReturn(['success' => TRUE]);
    $nextcloudActions->expects($this->once())->method('makeRequest')->willReturn([
      'success' => FALSE,
      'error'   => 'HTTP 401',
    ]);
    $nextcloudActions->expects($this->never())->method('buildCreateRequest');

    $currentUser = $this->createMock(AccountProxyInterface::class);
    $currentUser->method('id')->willReturn(5);
    $session = $this->createMock(OpenIDConnectSessionInterface::class);
    $session->method('retrieveAccessToken')->willReturn('token');
    $owner = $this->createMock(UserInterface::class);
    $owner->method('id')->willReturn(5);
    $owner->method('getAccountName')->willReturn('owner');

    $keycloakHelpers = $this->createMock(SodaScsKeycloakHelpers::class);
    $keycloakHelpers->expects($this->never())->method('setKeycloakUserAttributes');

    $warnings = [];
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->method('warning')->willReturnCallback(static function (string|\Stringable $message, array $context = []) use (&$warnings): void {
      $warnings[] = ['message' => (string) $message, 'context' => $context];
    });

    $cached = [];
    $cache = $this->createMock(CacheBackendInterface::class);
    $cache->method('get')->willReturnCallback(static function (string $cid) use (&$cached): object|false {
      return isset($cached[$cid]) ? (object) ['data' => $cached[$cid]] : FALSE;
    });
    $cache->method('set')->willReturnCallback(static function (string $cid, mixed $data, int $expire) use (&$cached): void {
      $cached[$cid] = $data;
    });

    $helper = $this->createHelper(
      nextcloudActions: $nextcloudActions,
      projectHelpers: $this->createProjectHelpers(NULL),
      keycloakHelpers: $keycloakHelpers,
      currentUser: $currentUser,
      openIdConnectSession: $session,
      logger: $logger,
      cache: $cache,
    );
    $helper->setStringTranslation($this->getStringTranslationStub());

    $this->assertNull($helper->ensureCredentials($owner));
    $this->assertNull($helper->ensureCredentials($owner), 'The second call within the pause returns NULL without asking Nextcloud.');

    $this->assertCount(1, $warnings);
    $this->assertSame('Nextcloud SSO @operation failed (current user @uid): @detail', $warnings[0]['message']);
    $this->assertSame(5, $warnings[0]['context']['@uid']);
    $this->assertSame('HTTP 401', $warnings[0]['context']['@detail']);
    $this->assertArrayHasKey('soda_scs_manager:nextcloud_app_password_failed:5', $cached);
  }

  /**
   * The Keycloak sub of the user whose stored app password is checked.
   */
  private const STORED_SUB = '4e25a3ff-b955-4731-9c56-9e67a858828d';

  /**
   * Nextcloud answers to the stored-credentials check and the expected state.
   *
   * @return array<string, array{0: array<string, mixed>, 1: string}>
   *   makeRequest() answer and the CREDENTIALS_* state.
   */
  public static function storedCredentialsAnswerProvider(): array {
    return [
      '200 valid' => [
        ['success' => TRUE, 'statusCode' => 200],
        SodaScsNextcloudHelpers::CREDENTIALS_VALID,
      ],
      '401 invalid' => [
        ['success' => FALSE, 'statusCode' => 401, 'error' => 'HTTP 401'],
        SodaScsNextcloudHelpers::CREDENTIALS_INVALID,
      ],
      '403 invalid' => [
        ['success' => FALSE, 'statusCode' => 403, 'error' => 'HTTP 403'],
        SodaScsNextcloudHelpers::CREDENTIALS_INVALID,
      ],
      '503 maintenance unknown' => [
        ['success' => FALSE, 'statusCode' => 503, 'error' => 'HTTP 503'],
        SodaScsNextcloudHelpers::CREDENTIALS_UNKNOWN,
      ],
      '500 unknown' => [
        ['success' => FALSE, 'statusCode' => 500, 'error' => 'HTTP 500'],
        SodaScsNextcloudHelpers::CREDENTIALS_UNKNOWN,
      ],
      'timeout unknown' => [
        ['success' => FALSE, 'statusCode' => 0, 'error' => 'cURL error 28'],
        SodaScsNextcloudHelpers::CREDENTIALS_UNKNOWN,
      ],
      'no status code unknown' => [
        ['success' => FALSE, 'error' => 'Connection refused'],
        SodaScsNextcloudHelpers::CREDENTIALS_UNKNOWN,
      ],
    ];
  }

  /**
   * Only 401 and 403 make a stored app password invalid.
   *
   * Issue 3642751: a 503 during maintenance, a timeout or a connection error
   * was taken for a revoked password.
   */
  #[DataProvider('storedCredentialsAnswerProvider')]
  public function testStoredCredentialsMapsStatusCodeToThreeStates(array $answer, string $expected): void {
    $nextcloudActions = $this->createMock(SodaScsNextcloudServiceActions::class);
    $nextcloudActions->expects($this->once())->method('buildGetRequest')
      ->with(['appName' => 'test', 'username' => 'keycloak-user', 'password' => 'app-pw'])
      ->willReturn([
        'success' => TRUE,
        'method' => 'GET',
        'route' => 'https://drive.example.invalid/ocs/v1.php/cloud/user?format=json',
      ]);
    $nextcloudActions->expects($this->once())->method('makeRequest')
      ->with($this->callback(static fn (array $request): bool => $request['timeout'] === 10 && $request['method'] === 'GET'))
      ->willReturn($answer);

    $helper = $this->createHelper(nextcloudActions: $nextcloudActions);

    $this->assertSame($expected, $helper->testStoredCredentials('keycloak-user', 'app-pw'));
  }

  /**
   * A stored app password is kept when Nextcloud is in maintenance (503).
   *
   * Issue 3642751: the password was cleared and the user could not connect
   * after the upgrade.
   */
  public function testValidatedCredentialsKeepsPasswordWhenNextcloudAnswers503(): void {
    $credentialsStore = $this->storedCredentialsStore();
    $credentialsStore->expects($this->never())->method('clearAppPassword');
    $credentialsStore->expects($this->never())->method('clearMountStatus');
    $keycloakHelpers = $this->storedCredentialsKeycloak();
    $keycloakHelpers->expects($this->never())->method('removeKeycloakUserAttributes');

    $helper = $this->createHelper(
      nextcloudActions: $this->storedCredentialsCheck(['success' => FALSE, 'statusCode' => 503, 'error' => 'HTTP 503']),
      projectHelpers: $this->createProjectHelpers(self::STORED_SUB),
      keycloakHelpers: $keycloakHelpers,
      credentialsStore: $credentialsStore,
    );

    $this->assertSame(
      ['username' => 'keycloak-' . self::STORED_SUB, 'appPassword' => 'app-pw'],
      $helper->getValidatedStoredNextcloudCredentials($this->createMock(UserInterface::class)),
    );
  }

  /**
   * A stored app password is kept when Nextcloud cannot be reached.
   */
  public function testValidatedCredentialsKeepsPasswordOnConnectionError(): void {
    $credentialsStore = $this->storedCredentialsStore();
    $credentialsStore->expects($this->never())->method('clearAppPassword');

    $helper = $this->createHelper(
      nextcloudActions: $this->storedCredentialsCheck([
        'success' => FALSE,
        'statusCode' => 0,
        'error' => 'cURL error 28',
      ]),
      projectHelpers: $this->createProjectHelpers(self::STORED_SUB),
      keycloakHelpers: $this->storedCredentialsKeycloak(),
      credentialsStore: $credentialsStore,
    );

    $this->assertNotNull($helper->getValidatedStoredNextcloudCredentials($this->createMock(UserInterface::class)));
  }

  /**
   * A stored app password that Nextcloud rejects with 401 is cleared.
   */
  public function testValidatedCredentialsClearsPasswordWhenNextcloudAnswers401(): void {
    $credentialsStore = $this->storedCredentialsStore();
    $credentialsStore->expects($this->once())->method('clearAppPassword');
    $credentialsStore->expects($this->once())->method('clearMountStatus');

    $helper = $this->createHelper(
      nextcloudActions: $this->storedCredentialsCheck(['success' => FALSE, 'statusCode' => 401, 'error' => 'HTTP 401']),
      projectHelpers: $this->createProjectHelpers(self::STORED_SUB),
      keycloakHelpers: $this->storedCredentialsKeycloak(),
      credentialsStore: $credentialsStore,
    );

    $this->assertNull($helper->getValidatedStoredNextcloudCredentials($this->createMock(UserInterface::class)));
  }

  /**
   * Nextcloud actions whose stored-credentials check answers as given.
   */
  private function storedCredentialsCheck(array $answer): SodaScsNextcloudServiceActions {
    $nextcloudActions = $this->createMock(SodaScsNextcloudServiceActions::class);
    $nextcloudActions->method('buildGetRequest')->willReturn(['success' => TRUE, 'method' => 'GET']);
    $nextcloudActions->expects($this->once())->method('makeRequest')->willReturn($answer);
    return $nextcloudActions;
  }

  /**
   * A credentials store that holds an app password.
   */
  private function storedCredentialsStore(): NextcloudMountCredentialsStore&MockObject {
    $credentialsStore = $this->createMock(NextcloudMountCredentialsStore::class);
    $credentialsStore->method('getAppPassword')->willReturn('app-pw');
    return $credentialsStore;
  }

  /**
   * Keycloak helpers that return the stored Nextcloud login name.
   */
  private function storedCredentialsKeycloak(): SodaScsKeycloakHelpers&MockObject {
    $keycloakHelpers = $this->createMock(SodaScsKeycloakHelpers::class);
    $keycloakHelpers->method('getKeycloakUserAttributes')->with(self::STORED_SUB)
      ->willReturn(['nextcloud_login_name' => ['keycloak-' . self::STORED_SUB]]);
    return $keycloakHelpers;
  }

  /**
   * Container helpers that answer occ commands by name and record them.
   *
   * @param array<int, array{command: string, request: array<string, mixed>}> $calls
   *   Filled with the commands that were executed, in order.
   * @param array<string, \Drupal\soda_scs_manager\ValueObject\SodaScsResult> $answers
   *   The answers by occ command; a missing command fails the test.
   */
  private function occHelpers(array &$calls, array $answers): SodaScsContainerHelpers {
    $containerHelpers = $this->createMock(SodaScsContainerHelpers::class);
    $containerHelpers->method('executeDockerExecCommand')->willReturnCallback(function (array $request) use (&$calls, $answers): SodaScsResult {
      $this->assertSame(['php', '/var/www/html/occ'], array_slice($request['cmd'], 0, 2));
      $command = $request['cmd'][2];
      $calls[] = ['command' => $command, 'request' => $request];
      $this->assertArrayHasKey($command, $answers, "Unexpected occ command $command.");
      return $answers[$command];
    });
    return $containerHelpers;
  }

}
