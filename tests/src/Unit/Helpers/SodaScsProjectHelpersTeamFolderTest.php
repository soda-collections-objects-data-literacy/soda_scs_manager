<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\Helpers;

use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\externalauth\AuthmapInterface;
use Drupal\soda_scs_manager\Entity\SodaScsProjectInterface;
use Drupal\soda_scs_manager\Helpers\SodaScsNextcloudGroupHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsProjectApplicationHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsProjectHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsServiceHelpers;
use Drupal\soda_scs_manager\RequestActions\SodaScsNextcloudServiceActions;
use Drupal\soda_scs_manager\RequestActions\SodaScsServiceRequestInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\user\UserInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * A missing Team Folder is created on use, never on an unreadable list.
 *
 * Issue 3642753: a project created while Nextcloud was unavailable stayed
 * without Team Folder, and nothing created it later.
 */
#[CoversMethod(SodaScsProjectHelpers::class, 'createProjectTeamFolder')]
#[CoversMethod(SodaScsProjectHelpers::class, 'ensureProjectTeamFolder')]
#[CoversMethod(SodaScsProjectHelpers::class, 'syncProjectTeamFolderGroups')]
#[CoversMethod(SodaScsProjectHelpers::class, 'listManagedFoldersByExternalProjectId')]
#[CoversMethod(SodaScsProjectHelpers::class, 'grantTeamFolderAccess')]
#[Group('soda_scs_manager')]
class SodaScsProjectHelpersTeamFolderTest extends UnitTestCase {

  /**
   * The Drupal project id of the test project.
   */
  private const PROJECT_ID = '42';

  /**
   * The Nextcloud actions double.
   */
  private SodaScsNextcloudServiceActions&MockObject $nextcloudActions;

  /**
   * The routes makeRequest() was called with, in order.
   *
   * @var list<string>
   */
  private array $requests = [];

  /**
   * The canned makeRequest() answers by route.
   *
   * @var array<string, array<string, mixed>>
   */
  private array $answers = [];

  /**
   * Notices logged on the module channel.
   *
   * @var list<array{message: string, context: array<string, mixed>}>
   */
  private array $notices = [];

  /**
   * Other log entries (level, message, context) on the module channel.
   *
   * @var list<array{level: string, message: string, context: array<string, mixed>}>
   */
  private array $logs = [];

  /**
   * The add-user-to-group calls: Nextcloud user id => group id, in order.
   *
   * @var list<array{userId: string, groupId: string}>
   */
  private array $groupAdds = [];

  /**
   * OCS status the add-user-to-group answer carries, by Nextcloud user id.
   *
   * @var array<string, int>
   */
  private array $addUserStatus = [];

  /**
   * Drupal user ids that have no Keycloak authmap entry.
   *
   * @var list<int>
   */
  private array $usersWithoutSso = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // SodaScsResult::failure() logs through \Drupal::logger().
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $container = new ContainerBuilder();
    $container->set('logger.factory', $loggerFactory);
    \Drupal::setContainer($container);

    $this->nextcloudActions = $this->createMock(SodaScsNextcloudServiceActions::class);
    $this->nextcloudActions->method('buildAdminProjectFoldersRequest')
      ->willReturn(['success' => TRUE, 'method' => 'GET', 'route' => 'list']);
    $this->nextcloudActions->method('buildUpdateProjectFolderRequest')
      ->willReturnCallback(static fn (array $params): array => [
        'success' => TRUE,
        'method' => 'PUT',
        'route' => 'update',
        'params' => $params,
      ]);
    $this->nextcloudActions->method('buildAddUserToGroupRequest')
      ->willReturnCallback(function (array $params): array {
        $this->groupAdds[] = ['userId' => $params['userId'], 'groupId' => $params['groupId']];
        return ['success' => TRUE, 'method' => 'POST', 'route' => 'addUser:' . $params['userId']];
      });
    $this->nextcloudActions->method('makeRequest')->willReturnCallback(function (array $request): array {
      $this->requests[] = $request['route'];
      if (str_starts_with($request['route'], 'addUser:')) {
        return $this->addUserAnswer($this->addUserStatus[substr($request['route'], 8)] ?? 100);
      }
      $this->assertArrayHasKey($request['route'], $this->answers, 'Unexpected Nextcloud request ' . $request['route']);
      return $this->answers[$request['route']];
    });
  }

  /**
   * Unreadable folder lists: Nextcloud down, error body, malformed body.
   *
   * @return array<string, array{0: array<string, mixed>}>
   *   The answer to the folder list request.
   */
  public static function unreadableListProvider(): array {
    return [
      '503 maintenance' => [['success' => FALSE, 'statusCode' => 503, 'error' => 'HTTP 503']],
      'connection error' => [['success' => FALSE, 'statusCode' => 0, 'error' => 'cURL error 7']],
      'malformed body' => [['success' => TRUE, 'statusCode' => 200, 'data' => ['body' => 'not json']]],
      'empty body' => [['success' => TRUE, 'statusCode' => 200, 'data' => ['body' => '']]],
      'no ocs data' => [
        ['success' => TRUE, 'statusCode' => 200, 'data' => ['body' => '{"ocs":{"meta":{"statuscode":200}}}']],
      ],
    ];
  }

  /**
   * An unreadable folder list is not taken for an empty one.
   */
  #[DataProvider('unreadableListProvider')]
  public function testCreateProjectTeamFolderCreatesNothingWhenListIsUnreadable(array $listAnswer): void {
    $this->answers['list'] = $listAnswer;
    $this->nextcloudActions->expects($this->never())->method('buildCreateProjectFolderRequest');

    $result = $this->helpers()->createProjectTeamFolder($this->project());

    $this->assertFalse($result->success);
    $this->assertSame('Nextcloud Team Folder list could not be read.', $result->error);
    $this->assertSame(['list'], $this->requests);
  }

  /**
   * A list request that cannot be built creates nothing either.
   */
  public function testCreateProjectTeamFolderCreatesNothingWhenListRequestFails(): void {
    $nextcloudActions = $this->createMock(SodaScsNextcloudServiceActions::class);
    $nextcloudActions->method('buildAdminProjectFoldersRequest')
      ->willReturn(['success' => FALSE, 'error' => 'No admin credentials.']);
    $nextcloudActions->expects($this->never())->method('makeRequest');
    $nextcloudActions->expects($this->never())->method('buildCreateProjectFolderRequest');
    $this->nextcloudActions = $nextcloudActions;

    $this->assertFalse($this->helpers()->createProjectTeamFolder($this->project())->success);
  }

  /**
   * An existing folder is returned as not created; nothing is sent.
   */
  public function testCreateProjectTeamFolderReturnsExistingFolder(): void {
    $this->answers['list'] = $this->folderList([self::PROJECT_ID => 17]);
    $this->nextcloudActions->expects($this->never())->method('buildCreateProjectFolderRequest');

    $result = $this->helpers()->createProjectTeamFolder($this->project());

    $this->assertTrue($result->success);
    $this->assertSame(17, $result->data['folderId']);
    $this->assertFalse($result->data['created']);
  }

  /**
   * A missing folder is created with label, gid and project id.
   */
  public function testCreateProjectTeamFolderCreatesMissingFolder(): void {
    $this->answers['list'] = $this->folderList(['7' => 3]);
    $this->expectCreate($this->ocs(['folder' => ['id' => 23]]));

    $result = $this->helpers()->createProjectTeamFolder($this->project());

    $this->assertTrue($result->success);
    $this->assertSame(23, $result->data['folderId']);
    $this->assertTrue($result->data['created']);
    $this->assertSame(['list', 'create'], $this->requests);
  }

  /**
   * Other callers still get an empty list when Nextcloud fails.
   */
  public function testListManagedFoldersStaysEmptyArrayOnFailure(): void {
    $this->answers['list'] = ['success' => FALSE, 'statusCode' => 503, 'error' => 'HTTP 503'];

    $this->assertSame([], $this->helpers()->listManagedFoldersByExternalProjectId());
  }

  /**
   * Ensuring an existing folder touches nothing and logs no creation.
   */
  public function testEnsureProjectTeamFolderKeepsExistingFolder(): void {
    $this->answers['list'] = $this->folderList([self::PROJECT_ID => 17]);
    $this->nextcloudActions->expects($this->never())->method('buildCreateProjectFolderRequest');

    $result = $this->helpers()->ensureProjectTeamFolder($this->project());

    $this->assertTrue($result->success);
    $this->assertFalse($result->data['created']);
    $this->assertSame([], $this->notices);
    $this->assertSame([], $this->groupAdds, 'An existing folder grants no access again.');
  }

  /**
   * A missing folder is created and the creation is logged.
   */
  public function testEnsureProjectTeamFolderCreatesMissingFolderAndLogs(): void {
    $this->answers['list'] = $this->folderList([]);
    $this->expectCreate($this->ocs(['folder' => ['id' => 23]]));

    $result = $this->helpers()->ensureProjectTeamFolder($this->project());

    $this->assertTrue($result->success);
    $this->assertSame(23, $result->data['folderId']);
    $this->assertCount(1, $this->notices);
    $this->assertSame('Created the missing Nextcloud Team Folder of project @id.', $this->notices[0]['message']);
    $this->assertSame(self::PROJECT_ID, $this->notices[0]['context']['@id']);
    $this->assertSame([
      ['userId' => 'sub-8', 'groupId' => '10119'],
      ['userId' => 'sub-7', 'groupId' => '10119'],
    ], $this->groupAdds, 'Members and owner join the group of the new folder.');
  }

  /**
   * A failed creation says the folder is missing, not "not ready yet".
   */
  public function testEnsureProjectTeamFolderReportsMissingFolderWhenCreateFails(): void {
    $this->answers['list'] = $this->folderList([]);
    $this->expectCreate(['success' => FALSE, 'statusCode' => 503, 'error' => 'HTTP 503']);

    $result = $this->helpers()->ensureProjectTeamFolder($this->project());

    $this->assertFalse($result->success);
    $this->assertSame('HTTP 503', $result->error);
    $this->assertStringContainsString('is missing and could not be created in Nextcloud', $result->message);
    $this->assertSame([], $this->notices);
    $this->assertSame([], $this->groupAdds);
  }

  /**
   * A name conflict is passed on, so callers can still tell it apart.
   */
  public function testEnsureProjectTeamFolderPassesOnNameConflict(): void {
    $this->answers['list'] = $this->folderList([]);
    $this->expectCreate(['success' => FALSE, 'statusCode' => 409, 'error' => 'HTTP 409']);

    $result = $this->helpers()->ensureProjectTeamFolder($this->project());

    $this->assertFalse($result->success);
    $this->assertTrue($result->data['conflict']);
  }

  /**
   * Syncing the groups creates a missing folder first, then updates it.
   */
  public function testSyncProjectTeamFolderGroupsCreatesMissingFolder(): void {
    $this->answers['list'] = $this->folderList([]);
    $this->expectCreate($this->ocs(['folder' => ['id' => 23]]));
    $this->answers['update'] = $this->ocs(['folder' => ['id' => 23]]);

    $result = $this->helpers()->syncProjectTeamFolderGroups($this->project(), FALSE);

    $this->assertTrue($result->success);
    $this->assertSame(23, $result->data['folderId']);
    $this->assertSame(['list', 'create', 'addUser:sub-8', 'addUser:sub-7', 'update'], $this->requests);
  }

  /**
   * Syncing on an unreadable list neither creates nor updates a folder.
   */
  public function testSyncProjectTeamFolderGroupsChangesNothingWhenListIsUnreadable(): void {
    $this->answers['list'] = ['success' => FALSE, 'statusCode' => 503, 'error' => 'HTTP 503'];
    $this->nextcloudActions->expects($this->never())->method('buildCreateProjectFolderRequest');
    $this->nextcloudActions->expects($this->never())->method('buildUpdateProjectFolderRequest');

    $result = $this->helpers()->syncProjectTeamFolderGroups($this->project(), FALSE);

    $this->assertFalse($result->success);
    $this->assertSame(['list'], $this->requests);
  }

  /**
   * Owner and members are added to the project group with their SSO ids.
   */
  public function testGrantTeamFolderAccessAddsMembersAndOwner(): void {
    $this->helpers()->grantTeamFolderAccess($this->project());

    $this->assertSame([
      ['userId' => 'sub-8', 'groupId' => '10119'],
      ['userId' => 'sub-7', 'groupId' => '10119'],
    ], $this->groupAdds);
    $this->assertSame(['addUser:sub-8', 'addUser:sub-7'], $this->requests);
    $this->assertSame([], $this->logs, 'OCS status 100 logs nothing.');
  }

  /**
   * A project without group id sends nothing.
   */
  public function testGrantTeamFolderAccessSendsNothingWithoutGroupId(): void {
    $this->nextcloudActions->expects($this->never())->method('buildAddUserToGroupRequest');

    $this->helpers()->grantTeamFolderAccess($this->project(''));

    $this->assertSame([], $this->requests);
  }

  /**
   * A user Nextcloud does not know yet is a notice; the others still join.
   */
  public function testGrantTeamFolderAccessLogsUnknownUserAsNotice(): void {
    $this->addUserStatus['sub-8'] = 103;

    $this->helpers()->grantTeamFolderAccess($this->project());

    $this->assertSame(['addUser:sub-8', 'addUser:sub-7'], $this->requests);
    $this->assertCount(1, $this->logs);
    $this->assertSame('notice', $this->logs[0]['level']);
    $this->assertSame(['@group' => '10119', '@user' => 8, '@status' => 103], $this->logs[0]['context']);
  }

  /**
   * Any other OCS status is a warning.
   */
  public function testGrantTeamFolderAccessLogsOtherOcsStatusAsWarning(): void {
    $this->addUserStatus['sub-7'] = 102;

    $this->helpers()->grantTeamFolderAccess($this->project());

    $this->assertCount(1, $this->logs);
    $this->assertSame('warning', $this->logs[0]['level']);
    $this->assertSame(7, $this->logs[0]['context']['@user']);
    $this->assertSame(102, $this->logs[0]['context']['@status']);
  }

  /**
   * A failed HTTP answer is a warning without status.
   */
  public function testGrantTeamFolderAccessLogsHttpFailureAsWarning(): void {
    $this->addUserStatus['sub-8'] = 0;

    $this->helpers()->grantTeamFolderAccess($this->project());

    $this->assertCount(1, $this->logs);
    $this->assertSame('warning', $this->logs[0]['level']);
    $this->assertSame('none', $this->logs[0]['context']['@status']);
  }

  /**
   * A malformed OCS body is a warning without status.
   */
  public function testGrantTeamFolderAccessLogsMalformedBodyAsWarning(): void {
    $this->addUserStatus['sub-8'] = -1;

    $this->helpers()->grantTeamFolderAccess($this->project());

    $this->assertCount(1, $this->logs);
    $this->assertSame('warning', $this->logs[0]['level']);
    $this->assertSame('none', $this->logs[0]['context']['@status']);
  }

  /**
   * A user without Keycloak link is skipped without request.
   */
  public function testGrantTeamFolderAccessSkipsUserWithoutSsoId(): void {
    $this->usersWithoutSso = [8];

    $this->helpers()->grantTeamFolderAccess($this->project());

    $this->assertSame(['addUser:sub-7'], $this->requests);
    $this->assertSame([], $this->logs);
  }

  /**
   * A request that cannot be built is a warning and sends nothing.
   */
  public function testGrantTeamFolderAccessWarnsWhenRequestCannotBeBuilt(): void {
    $nextcloudActions = $this->createMock(SodaScsNextcloudServiceActions::class);
    $nextcloudActions->method('buildAddUserToGroupRequest')
      ->willReturn(['success' => FALSE, 'error' => 'Nextcloud admin credentials are not configured.']);
    $nextcloudActions->expects($this->never())->method('makeRequest');
    $this->nextcloudActions = $nextcloudActions;

    $this->helpers()->grantTeamFolderAccess($this->project());

    $this->assertCount(2, $this->logs);
    $this->assertSame('warning', $this->logs[0]['level']);
    $this->assertSame('Nextcloud admin credentials are not configured.', $this->logs[0]['context']['@error']);
  }

  /**
   * Expects one create request with the project's data; answers as given.
   */
  private function expectCreate(array $answer): void {
    $this->nextcloudActions->expects($this->once())->method('buildCreateProjectFolderRequest')
      ->with($this->callback(function (array $params): bool {
        $this->assertSame('Test project', $params['label']);
        $this->assertSame('Test project', $params['name']);
        $this->assertSame('10119', $params['machineName']);
        $this->assertSame(self::PROJECT_ID, $params['externalProjectId']);
        $this->assertTrue($params['createGroupFolder']);
        return TRUE;
      }))
      ->willReturn(['success' => TRUE, 'method' => 'POST', 'route' => 'create']);
    $this->answers['create'] = $answer;
  }

  /**
   * A folder list answer: Drupal project id => Team Folder id.
   */
  private function folderList(array $folders): array {
    $payload = [['id' => 1, 'externalProjectId' => 'scs-platform-share']];
    foreach ($folders as $projectId => $folderId) {
      $payload[] = ['id' => $folderId, 'externalProjectId' => (string) $projectId];
    }
    return $this->ocs(['folders' => $payload]);
  }

  /**
   * A makeRequest() answer to add-user-to-group with the given OCS status.
   *
   * 0 is a failed HTTP request, -1 a malformed body.
   */
  private function addUserAnswer(int $ocsStatus): array {
    if ($ocsStatus === 0) {
      return ['success' => FALSE, 'statusCode' => 500, 'error' => 'HTTP 500', 'data' => []];
    }
    $body = $ocsStatus === -1
      ? 'not json'
      : json_encode(['ocs' => ['meta' => ['statuscode' => $ocsStatus], 'data' => []]]);
    return ['success' => TRUE, 'statusCode' => 200, 'data' => ['nextcloudResponse' => new Response(200, [], $body)]];
  }

  /**
   * A successful OCS answer with the given data.
   */
  private function ocs(array $data): array {
    return [
      'success' => TRUE,
      'statusCode' => 200,
      'data' => ['body' => json_encode(['ocs' => ['meta' => ['statuscode' => 200], 'data' => $data]])],
    ];
  }

  /**
   * Builds the helpers; the Team Folder groups are canned.
   */
  private function helpers(): SodaScsProjectHelpers {
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('getEditable')->willReturn($this->createMock(Config::class));
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->method('notice')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
      $this->notices[] = ['message' => (string) $message, 'context' => $context];
    });
    $logger->method('warning')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
      $this->logs[] = ['level' => 'warning', 'message' => (string) $message, 'context' => $context];
    });
    $logger->method('log')->willReturnCallback(function ($level, string|\Stringable $message, array $context = []): void {
      $this->logs[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    });
    $serviceHelpers = $this->createMock(SodaScsServiceHelpers::class);
    $serviceHelpers->method('initKeycloakGeneralSettings')->willReturn(['openIdConnectClientMachineName' => 'keycloak']);
    $authmap = $this->createMock(AuthmapInterface::class);
    $authmap->method('get')->willReturnCallback(function (int $uid, string $provider): string|false {
      $this->assertSame('openid_connect.keycloak', $provider);
      return in_array($uid, $this->usersWithoutSso, TRUE) ? FALSE : 'sub-' . $uid;
    });
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($logger);

    $helpers = $this->getMockBuilder(SodaScsProjectHelpers::class)
      ->setConstructorArgs([
        $configFactory,
        $this->createMock(EntityTypeManagerInterface::class),
        $authmap,
        $serviceHelpers,
        $this->createMock(SodaScsServiceRequestInterface::class),
        $this->createMock(SodaScsServiceRequestInterface::class),
        $this->createMock(SodaScsServiceRequestInterface::class),
        $this->nextcloudActions,
        $loggerFactory,
        $this->createMock(SodaScsProjectApplicationHelpers::class),
        $this->createMock(SodaScsNextcloudGroupHelpers::class),
      ])
      ->onlyMethods(['buildTeamFolderGroups'])
      ->getMock();
    $helpers->method('buildTeamFolderGroups')->willReturn(['10119' => 31]);
    $helpers->setStringTranslation($this->getStringTranslationStub());
    return $helpers;
  }

  /**
   * A project double with id 42, a label, owner 7 and member 8.
   */
  private function project(string $gid = '10119'): SodaScsProjectInterface {
    $groupId = $this->createMock(FieldItemListInterface::class);
    $groupId->method('__isset')->with('value')->willReturn(TRUE);
    $groupId->method('__get')->with('value')->willReturn($gid);
    $members = $this->createMock(EntityReferenceFieldItemListInterface::class);
    $members->method('referencedEntities')->willReturn([$this->user(8)]);
    $owner = $this->createMock(EntityReferenceFieldItemListInterface::class);
    $owner->method('__get')->with('entity')->willReturn($this->user(7));
    $fields = ['groupId' => $groupId, 'members' => $members, 'owner' => $owner];
    $project = $this->createMock(SodaScsProjectInterface::class);
    $project->method('get')->willReturnCallback(fn (string $name) => $fields[$name] ?? $this->fail('Unexpected field ' . $name));
    $project->method('id')->willReturn(self::PROJECT_ID);
    $project->method('label')->willReturn('Test project');
    return $project;
  }

  /**
   * A user double with the given id.
   */
  private function user(int $uid): UserInterface {
    $user = $this->createMock(UserInterface::class);
    $user->method('id')->willReturn($uid);
    return $user;
  }

}
