<?php

declare(strict_types=1);

namespace Drupal\soda_scs_manager\ComponentActions;

use Drupal\soda_scs_manager\Helpers\SodaScsMachineNameHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\DependencySerializationTrait;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\TypedData\Exception\MissingDataException;
use Drupal\Core\Utility\Error;
use Drupal\soda_scs_manager\Entity\SodaScsComponentInterface;
use Drupal\soda_scs_manager\Entity\SodaScsSnapshotInterface;
use Drupal\soda_scs_manager\Exception\SodaScsSqlServiceException;
use Drupal\soda_scs_manager\Exception\SodaScsUserFacingException;
use Drupal\soda_scs_manager\Helpers\SodaScsComponentHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsContainerHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsDatabaseHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsDockerDns;
use Drupal\soda_scs_manager\Helpers\SodaScsHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsKeycloakHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsProjectHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsSnapshotHelpers;
use Drupal\soda_scs_manager\RequestActions\SodaScsDockerExecServiceActions;
use Drupal\soda_scs_manager\RequestActions\SodaScsDockerRunServiceActions;
use Drupal\soda_scs_manager\ServiceActions\SodaScsServiceActionsInterface;
use Drupal\soda_scs_manager\ServiceKeyActions\SodaScsServiceKeyActionsInterface;
use Drupal\soda_scs_manager\ValueObject\SodaScsResult;
use Drupal\soda_scs_manager\ValueObject\SodaScsSnapshotData;
use Drupal\user\EntityOwnerTrait;
use GuzzleHttp\ClientInterface;
use Psr\Log\LogLevel;

/**
 * Handles the communication with the SCS user manager daemon.
 */
class SodaScsSqlComponentActions implements SodaScsComponentActionsInterface {

  use EntityOwnerTrait;
  use DependencySerializationTrait;
  use StringTranslationTrait;

  /**
   * The entity type bundle info.
   *
   * @var \Drupal\Core\Entity\EntityTypeBundleInfoInterface
   */
  protected EntityTypeBundleInfoInterface $entityTypeBundleInfo;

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
   * The logger factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected LoggerChannelInterface $logger;

  /**
   * The messenger service.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected MessengerInterface $messenger;

  /**
   * The settings config.
   *
   * @var \Drupal\Core\Config\Config
   */
  protected Config $settings;

  /**
   * The SCS Component Helpers service.
   *
   * @var \Drupal\soda_scs_manager\Helpers\SodaScsComponentHelpers
   */
  protected SodaScsComponentHelpers $sodaScsComponentHelpers;

  /**
   * The SCS Container Helpers service.
   *
   * @var \Drupal\soda_scs_manager\Helpers\SodaScsContainerHelpers
   */
  protected SodaScsContainerHelpers $sodaScsContainerHelpers;

  /**
   * The SCS Helpers service.
   *
   * @var \Drupal\soda_scs_manager\Helpers\SodaScsHelpers
   */
  protected SodaScsHelpers $sodaScsHelpers;

  /**
   * The SCS Keycloak Helpers service.
   *
   * @var \Drupal\soda_scs_manager\Helpers\SodaScsKeycloakHelpers
   */
  protected SodaScsKeycloakHelpers $sodaScsKeycloakHelpers;

  /**
   * The SCS Project Helpers service.
   *
   * @var \Drupal\soda_scs_manager\Helpers\SodaScsProjectHelpers
   */
  protected SodaScsProjectHelpers $sodaScsProjectHelpers;

  /**
   * The SCS Snapshot Helpers service.
   *
   * @var \Drupal\soda_scs_manager\Helpers\SodaScsSnapshotHelpers
   */
  protected SodaScsSnapshotHelpers $sodaScsSnapshotHelpers;

  /**
   * The SCS Docker Exec service actions.
   *
   * @var \Drupal\soda_scs_manager\RequestActions\SodaScsDockerExecServiceActions
   */
  protected SodaScsDockerExecServiceActions $sodaScsDockerExecServiceActions;

  /**
   * The SCS Docker Run service actions.
   *
   * @var \Drupal\soda_scs_manager\RequestActions\SodaScsDockerRunServiceActions
   */
  protected SodaScsDockerRunServiceActions $sodaScsDockerRunServiceActions;


  /**
   * The SCS database actions service.
   *
   * @var \Drupal\soda_scs_manager\ServiceActions\SodaScsServiceActionsInterface
   */
  protected SodaScsServiceActionsInterface $sodaScsMysqlServiceActions;

  /**
   * The SCS Service Key actions service.
   *
   * @var \Drupal\soda_scs_manager\ServiceKeyActions\SodaScsServiceKeyActionsInterface
   */
  protected SodaScsServiceKeyActionsInterface $sodaScsServiceKeyActions;

  /**
   * Class constructor.
   */
  public function __construct(
    EntityTypeBundleInfoInterface $entityTypeBundleInfo,
    ConfigFactoryInterface $configFactory,
    Connection $database,
    EntityTypeManagerInterface $entityTypeManager,
    ClientInterface $httpClient,
    LoggerChannelFactoryInterface $loggerFactory,
    MessengerInterface $messenger,
    #[Autowire(service: 'soda_scs_manager.component.helpers')]
    SodaScsComponentHelpers $sodaScsComponentHelpers,
    #[Autowire(service: 'soda_scs_manager.container.helpers')]
    SodaScsContainerHelpers $sodaScsContainerHelpers,
    #[Autowire(service: 'soda_scs_manager.helpers')]
    SodaScsHelpers $sodaScsHelpers,
    #[Autowire(service: 'soda_scs_manager.keycloak_service.helpers')]
    SodaScsKeycloakHelpers $sodaScsKeycloakHelpers,
    #[Autowire(service: 'soda_scs_manager.project.helpers')]
    SodaScsProjectHelpers $sodaScsProjectHelpers,
    #[Autowire(service: 'soda_scs_manager.snapshot.helpers')]
    SodaScsSnapshotHelpers $sodaScsSnapshotHelpers,
    #[Autowire(service: 'soda_scs_manager.docker_exec_service.actions')]
    SodaScsDockerExecServiceActions $sodaScsDockerExecServiceActions,
    #[Autowire(service: 'soda_scs_manager.docker_run_service.actions')]
    SodaScsDockerRunServiceActions $sodaScsDockerRunServiceActions,
    #[Autowire(service: 'soda_scs_manager.sql_service.actions')]
    SodaScsServiceActionsInterface $sodaScsMysqlServiceActions,
    #[Autowire(service: 'soda_scs_manager.service_key.actions')]
    SodaScsServiceKeyActionsInterface $sodaScsServiceKeyActions,
    TranslationInterface $stringTranslation,
    #[Autowire(service: 'soda_scs_manager.database.helpers')]
    protected SodaScsDatabaseHelpers $sodaScsDatabaseHelpers,
  ) {
    // Services from container.
    $this->entityTypeBundleInfo = $entityTypeBundleInfo;
    $settings = $configFactory
      ->getEditable('soda_scs_manager.settings');
    $this->database = $database;
    $this->entityTypeManager = $entityTypeManager;
    $this->httpClient = $httpClient;
    $this->logger = $loggerFactory->get('soda_scs_manager');
    $this->messenger = $messenger;
    $this->settings = $settings;
    $this->sodaScsComponentHelpers = $sodaScsComponentHelpers;
    $this->sodaScsContainerHelpers = $sodaScsContainerHelpers;
    $this->sodaScsHelpers = $sodaScsHelpers;
    $this->sodaScsKeycloakHelpers = $sodaScsKeycloakHelpers;
    $this->sodaScsProjectHelpers = $sodaScsProjectHelpers;
    $this->sodaScsSnapshotHelpers = $sodaScsSnapshotHelpers;
    $this->sodaScsDockerExecServiceActions = $sodaScsDockerExecServiceActions;
    $this->sodaScsDockerRunServiceActions = $sodaScsDockerRunServiceActions;
    $this->sodaScsMysqlServiceActions = $sodaScsMysqlServiceActions;
    $this->sodaScsServiceKeyActions = $sodaScsServiceKeyActions;
    $this->stringTranslation = $stringTranslation;
  }

  /**
   * Create SQL.
   *
   * @param \Drupal\soda_scs_manager\Entity\SodaScsComponentInterface $entity
   *   The entity to create.
   *
   * @return array
   *   The result array with the created component.
   */
  public function createComponent(SodaScsComponentInterface $entity): array {
    // Set once this call created the database; only then a later failure
    // removes it again. An existing database is never touched here.
    $createdDatabaseOf = NULL;
    try {
      $sqlComponentBundleInfo = $this->entityTypeBundleInfo->getBundleInfo('soda_scs_component')['soda_scs_sql_component'];

      if (!$sqlComponentBundleInfo) {
        throw new \Exception('SQL component bundle info not found');
      }

      $machineName = SodaScsMachineNameHelper::SQL_PREFIX . $entity->get('machineName')->value;
      // @todo We have the entity here already, so we should not create a new one.
      $sqlComponent = $this->entityTypeManager->getStorage('soda_scs_component')->create(
        [
          'bundle' => 'soda_scs_sql_component',
          'label' => $entity->get('label')->value,
          'machineName' => $machineName,
          'owner'  => $entity->getOwnerId(),
          'description' => $sqlComponentBundleInfo['description'],
          'imageUrl' => $sqlComponentBundleInfo['imageUrl'],
          'health' => 'Unknown',
          'partOfProjects' => $entity->get('partOfProjects'),
        ]
      );

      $keyProps = [
        'bundle'    => $sqlComponent->bundle(),
        'bundleLabel' => $sqlComponentBundleInfo['label'],
        'type'      => 'password',
        'userId'    => $entity->getOwnerId(),
        'username'  => $entity->getOwner()->getDisplayName(),
      ];

      // Create service key if it does not exist.
      $sqlServiceKeyEntity = $this->sodaScsServiceKeyActions->getServiceKey($keyProps) ?? $this->sodaScsServiceKeyActions->createServiceKey($keyProps);

      /** @var \Drupal\soda_scs_manager\Entity\SodaScsComponentInterface $sqlComponent */
      $sqlComponent->set('serviceKey', $sqlServiceKeyEntity);

      // All settings available?
      // Username.
      $dbUserName = $entity->getOwner()->getDisplayName();
      if (!$dbUserName) {
        throw new MissingDataException('User name not found');
      }

      // Database host.
      $dbHost = $this->settings->get('dbHost');
      if (empty($dbHost)) {
        throw new MissingDataException('Database Host setting missing');
      }

      // Database root password.
      $dbRootPassword = $this->settings->get('dbRootPassword');
      if (empty($dbRootPassword)) {
        throw new MissingDataException('Database root password setting missing');
      }

      $dbName = $machineName;
      // Check if the database exists.
      $checkDbExistsResult = $this->sodaScsMysqlServiceActions->existService($dbName);

      // Command failed.
      if ($checkDbExistsResult['execStatus'] != 0) {
        throw new SodaScsSqlServiceException(
          "Cannot check if database $dbName exists.",
          $checkDbExistsResult['command'],
          'check if database',
          $dbName,
          $checkDbExistsResult['output']
        );
      }

      if ($checkDbExistsResult['result']) {
        // The translated text is the separate user message; the exception
        // message stays English for the log.
        // phpcs:ignore DrupalPractice.General.ExceptionT.ExceptionT
        throw new SodaScsUserFacingException(
          "Database $dbName already exists.",
          $this->t('A database with this application name already exists. Choose another name.'),
        );
      }

      // Check if the user exists.
      $checkDbUserExistsResult = $this->sodaScsMysqlServiceActions->existServiceUser($dbUserName);

      // Command failed.
      if ($checkDbUserExistsResult['execStatus'] != 0) {
        throw new SodaScsSqlServiceException(
          "Cannot check if user $dbName exists.",
          $checkDbUserExistsResult['command'],
          'check if user',
          $dbUserName,
          $checkDbUserExistsResult['output']
        );
      }

      /** @var \Drupal\soda_scs_manager\Entity\SodaScsServiceKeyInterface $sqlServiceKeyEntity */
      $userPassword = $sqlServiceKeyEntity->get('servicePassword')->value;

      if ($checkDbUserExistsResult['result'] == 0) {
        // Database user does not exist — create it with the service key password.
        $createDbUserResult = $this->sodaScsMysqlServiceActions->createServiceUser($dbUserName, $userPassword);

        // Command failed.
        if ($createDbUserResult['execStatus'] != 0) {
          throw new SodaScsSqlServiceException(
            "Cannot create user $dbName.",
            $createDbUserResult['command'],
            'create user',
            $dbUserName,
            $createDbUserResult['output']
          );
        }
      }

      // Sync the service key password to the Keycloak user attribute so that
      // phpMyAdmin signon.php can read it from the JWT (mariadb_password claim).
      $keycloakUserId = $this->sodaScsProjectHelpers->getUserSsoUuid($entity->getOwner());
      if ($keycloakUserId) {
        $this->sodaScsKeycloakHelpers->setKeycloakUserAttributes(
          $keycloakUserId,
          ['mariadb_password' => [$userPassword]]
        );
      }

      // Grant rights to the database user.
      $grantRights2DbResult = $this->sodaScsMysqlServiceActions->grantServiceRights($dbUserName, $dbName, ['ALL PRIVILEGES']);

      // Command failed.
      if ($grantRights2DbResult['execStatus'] != 0) {
        throw new SodaScsSqlServiceException(
          "Cannot grant rights to user $dbName.",
          $grantRights2DbResult['command'],
          'grant rights to user',
          $dbUserName,
          $grantRights2DbResult['output']
        );
      }

      // Create Drupal database.
      $createDatabaseServiceResult = $this->sodaScsMysqlServiceActions->createService($sqlComponent);

      if ($createDatabaseServiceResult['execStatus'] != 0) {
        throw new SodaScsSqlServiceException(
          "Cannot create database $dbName.",
          $createDatabaseServiceResult['command'],
          'create database',
          $dbName,
          $createDatabaseServiceResult['output']
        );
      }
      $createdDatabaseOf = $sqlComponent;

      // Keycloak access groups: {machineName}-admin / {machineName}-user.
      $memberSsoUuids = [];
      foreach ($sqlComponent->get('partOfProjects')->referencedEntities() as $linkedProject) {
        foreach ($linkedProject->get('members')->referencedEntities() as $member) {
          $memberSsoUuid = $this->sodaScsProjectHelpers->getUserSsoUuid($member);
          if ($memberSsoUuid) {
            $memberSsoUuids[] = $memberSsoUuid;
          }
        }
      }
      $this->sodaScsKeycloakHelpers->createAndPopulateComponentAccessGroups(
        $machineName,
        $keycloakUserId,
        array_values(array_unique($memberSsoUuids)),
      );

      // Create database component.
      $sqlComponent->save();

      // Save service key.
      $sqlServiceKeyEntity->scsComponent[] = $sqlComponent->id();
      $sqlServiceKeyEntity->save();

      return [
        'message' => 'Create database component.',
        'data' => [
          'sqlComponent' => $sqlComponent,
        ],
        'success' => TRUE,
        'error' => FALSE,
      ];
    }
    // Service exceptions used to escape this method and reach the stack with
    // no error at all; every failure now returns a complete result.
    catch (\Exception $e) {
      Error::logException(
        $this->logger,
        $e,
        'Cannot create database: @message',
        ['@message' => $e->getMessage()],
        LogLevel::ERROR
      );
      if ($createdDatabaseOf !== NULL) {
        $this->rollBackCreateComponent($createdDatabaseOf);
      }
      return [
        'message' => $e instanceof SodaScsUserFacingException
          ? $e->getUserMessage()
          : $this->t('The database could not be created.'),
        'data' => NULL,
        'success' => FALSE,
        'error' => $e,
      ];
    }
  }

  /**
   * Create SODa SCS Snapshot.
   *
   * @param \Drupal\soda_scs_manager\Entity\SodaScsComponentInterface $component
   *   The SODa SCS Component.
   * @param string $snapshotMachineName
   *   The machine name of the snapshot.
   * @param int $timestamp
   *   The timestamp of the snapshot.
   *
   * @return \Drupal\soda_scs_manager\ValueObject\SodaScsResult
   *   Result information with the created snapshot.
   */
  public function createSnapshot(SodaScsComponentInterface $component, string $snapshotMachineName, int $timestamp): SodaScsResult {
    try {
      $snapshotPaths = $this->sodaScsSnapshotHelpers->constructSnapshotPaths($component, $snapshotMachineName, (string) $timestamp);

      // Create the backup directory (type-specific path).
      $dirCreateResult = $this->sodaScsSnapshotHelpers->createDir($snapshotPaths['backupPathWithType']);
      if (!$dirCreateResult['success']) {
        return SodaScsResult::failure(
          error: $dirCreateResult['error'],
          message: 'Snapshot creation failed: Could not create backup directory.',
        );
      }

      // Dump the database into the backup
      // directory using the database container.
      $dbName = $component->get('machineName')->value;
      $dbRootPassword = $this->settings->get('dbRootPassword');
      if (empty($dbRootPassword)) {
        return SodaScsResult::failure(
          error: 'Database root password setting missing',
          message: 'Snapshot creation failed: Missing root password.',
        );
      }
      $dumpFilePath = $snapshotPaths['backupPathWithType'] . '/' . $dbName . '.sql';

      // Create the dump execcreate request and execute it.
      $createDumpExecRequest = $this->sodaScsDockerExecServiceActions->buildCreateRequest([
        'cmd' => [
          'bash',
          '-c',
          'mariadb-dump -uroot -p' . $dbRootPassword . ' "' . $dbName . '" > ' . $dumpFilePath,
        ],
        'containerName' => $this->getDatabaseContainerName(),
        'user' => SodaScsSnapshotHelpers::snapshotDockerExecUser(),
      ]);
      $createDumpExecResponse = $this->sodaScsDockerExecServiceActions->makeRequest($createDumpExecRequest);

      // Create the dump execcreate request and execute it.
      // Create the dump exex start request and execut it.
      $execId = json_decode($createDumpExecResponse['data']['portainerResponse']->getBody()->getContents(), TRUE)['Id'];
      $startDumpExecRequest = $this->sodaScsDockerExecServiceActions->buildStartRequest(['execId' => $execId]);
      $startDumpExecResponse = $this->sodaScsDockerExecServiceActions->makeRequest($startDumpExecRequest);
      // Check if the dump exec start request was successful.
      if (!$startDumpExecResponse['success']) {
        return SodaScsResult::failure(
          error: $startDumpExecResponse['error'],
          message: 'Snapshot creation failed: Could not start database dump exec request.',
        );
      }

      // Check if the dump file is ready.
      $fileIsReady = FALSE;
      $attempts = 0;
      $maxAttempts = $this->sodaScsHelpers->adjustMaxAttempts();
      if ($maxAttempts === FALSE) {
        Error::logException(
          $this->logger,
          new \Exception(''),
          (string) $this->t('The PHP request timeout is less than the required sleep interval of 5 seconds. Please increase your max_execution_time setting.'),
          [],
          LogLevel::ERROR
        );
        $this->messenger->addError($this->t('Could not create snapshot. See logs for more details.'));
        return SodaScsResult::failure(
          error: 'PHP request timeout is less than the required sleep interval of 5 seconds. Please increase your max_execution_time setting.',
          message: 'Snapshot creation failed: Could not create snapshot.',
        );
      }

      // Check if the dump file size does not change,
      // then set fileIsReady to TRUE.
      $previousFileSize = 0;
      while (!$fileIsReady && $attempts < $maxAttempts) {
        clearstatcache(TRUE, $dumpFilePath);
        $currentFileSize = file_exists($dumpFilePath) ? filesize($dumpFilePath) : 0;
        if ($currentFileSize > 0 && $currentFileSize === $previousFileSize) {
          $fileIsReady = TRUE;
        }
        elseif ($attempts == 5 && $currentFileSize === $previousFileSize) {
          Error::logException(
          $this->logger,
          new \Exception('Database dump file error'),
          'Failed to create snapshot. Database dump file size not changed Container is still running.',
          [],
          LogLevel::ERROR
          );
          $this->messenger->addError($this->t('Failed to create snapshot. See logs for more details.'));
          return SodaScsResult::failure(
            error: 'Database dump file error',
            message: 'Snapshot creation failed: Maximum number of attempts to check if the container is running reached. Container is still running.',
          );
        }
        else {
          $previousFileSize = $currentFileSize;
          sleep(5);
          $attempts++;
        }
      }

      // Exit if timeout is reached.
      if ($attempts === $maxAttempts) {
        Error::logException(
          $this->logger,
          new \Exception('Container timeout'),
          'Failed to create snapshot. Maximum number of attempts to check if the container is running reached. Container is still running.',
          [],
          LogLevel::ERROR
        );
        $this->messenger->addError($this->t('Failed to create snapshot. See logs for more details.'));
        return SodaScsResult::failure(
          error: 'Container timeout',
          message: 'Snapshot creation failed: Maximum number of attempts to check if the container is running reached. Container is still running.',
        );
      }

      $randomInt = $this->sodaScsSnapshotHelpers->generateRandomSuffix();
      $containerName = 'snapshot--' . $randomInt . '--' . $snapshotMachineName . '--database';
      // @todo Abstract this to own function.
      // Create and run a short-lived container to tar and sign the SQL dump.
      // Convert container path to host path for bind mount.
      $hostBackupPath = $this->sodaScsSnapshotHelpers
        ->convertContainerPathToHostPath($snapshotPaths['backupPathWithType']);

      $createContainerRequest = $this->sodaScsDockerRunServiceActions->buildCreateRequest([
        'name' => $containerName,
        'volumes' => NULL,
        'image' => SodaScsContainerHelpers::HELPER_IMAGE,
        'user' => SodaScsSnapshotHelpers::snapshotDockerRunUser(),
        'cmd' => [
          'sh',
          '-c',
          'tar czf /backup/' . $snapshotPaths['tarFileName'] . ' -C /source . && cd /backup && sha256sum ' . $snapshotPaths['tarFileName'] . ' > ' . $snapshotPaths['sha256FileName'],
        ],
        'hostConfig' => [
          'Binds' => [
            $hostBackupPath . ':/source',
            $hostBackupPath . ':/backup',
          ],
          'AutoRemove' => TRUE,
        ],
      ]);
      $createContainerResponse = $this->sodaScsDockerRunServiceActions->makeRequest($createContainerRequest);
      if (!$createContainerResponse['success']) {
        return SodaScsResult::failure(
          error: $createContainerResponse['error'],
          message: 'Snapshot creation failed: Could not create snapshot container.',
        );
      }

      $containerId = json_decode($createContainerResponse['data']['portainerResponse']->getBody()->getContents(), TRUE)['Id'];
      $startContainerRequest = $this->sodaScsDockerRunServiceActions->buildStartRequest([
        'routeParams' => [
          'containerId' => $containerId,
        ],
      ]);
      $startContainerResponse = $this->sodaScsDockerRunServiceActions->makeRequest($startContainerRequest);
      if (!$startContainerResponse['success']) {
        return SodaScsResult::failure(
          error: $startContainerResponse['error'],
          message: 'Snapshot creation failed: Could not start snapshot container.',
        );
      }
      // @todo This should be a centralized value object.
      $componentData = [
        'componentBundle' => $component->bundle(),
        'componentId' => $component->id(),
        'componentMachineName' => $component->get('machineName')->value,
        'snapshotContainerId' => $containerId,
        'snapshotContainerName' => $containerName,
        'createSnapshotContainerResponse' => $createContainerResponse,
        'metadata' => [
          'backupPath' => $snapshotPaths['backupPath'],
          'relativeUrlBackupPath' => $snapshotPaths['relativeUrlBackupPath'],
          'contentFilePaths' => [
            'tarFilePath' => $snapshotPaths['absoluteTarFilePath'],
            'sha256FilePath' => $snapshotPaths['absoluteSha256FilePath'],
          ],
          'contentFileNames' => [
            'tarFileName' => $snapshotPaths['tarFileName'],
            'sha256FileName' => $snapshotPaths['sha256FileName'],
          ],
          'snapshotDirectory' => $snapshotPaths['snapshotDirectory'],
          'snapshotFilesystemRoot' => $snapshotPaths['snapshotFilesystemRoot'],
          'snapshotMachineName' => $snapshotMachineName,
          'timestamp' => $timestamp,
        ],
        'startSnapshotContainerResponse' => $startContainerResponse,
      ];

      return SodaScsResult::success(
        data: [
          $component->bundle() => SodaScsSnapshotData::fromArray($componentData),
        ],
        message: 'Created and started snapshot container successfully.',
      );
    }
    catch (\Exception $e) {
      Error::logException(
        $this->logger,
        $e,
        'Snapshot creation failed: @message',
        ['@message' => $e->getMessage()],
        LogLevel::ERROR
      );
      return SodaScsResult::failure(
        error: $e->getMessage(),
        message: 'Snapshot creation failed.',
      );
    }
  }

  /**
   * Get all SQL Components.
   *
   * @return array
   *   The result array with the SQL components.
   */
  public function getComponents(): array {
    return [];
  }

  /**
   * Retrieves a SQL component.
   *
   * @param \Drupal\soda_scs_manager\Entity\SodaScsComponentInterface $component
   *   The SQL component to retrieve.
   *
   * @return array
   *   The result array with the SQL component.
   */
  public function getComponent(SodaScsComponentInterface $component): array {
    return [];
  }

  /**
   * Updates a SQL component.
   *
   * @param \Drupal\soda_scs_manager\Entity\SodaScsComponentInterface $component
   *   The SQL component to update.
   *
   * @return array
   *   The result array with the updated SQL component.
   */
  public function updateComponent(SodaScsComponentInterface $component): array {
    return [];
  }

  /**
   * Deletes a SQL component.
   *
   * @param \Drupal\soda_scs_manager\Entity\SodaScsComponentInterface $component
   *   The SQL component to delete.
   *
   * @return array
   *   The result array with the deleted SQL component.
   */
  public function deleteComponent(SodaScsComponentInterface $component): array {
    try {
      $deleteDbResult = $this->sodaScsMysqlServiceActions->deleteService($component);
      if (empty($deleteDbResult['success'])) {
        throw new \RuntimeException(sprintf('Database of component %s could not be deleted: %s', $component->id() ?? 'new', $deleteDbResult['error'] ?? 'no details'));
      }
      $keycloakGroupsDeleteResult = $this->sodaScsKeycloakHelpers->deleteComponentAccessGroups(
        $component->get('machineName')->value,
      );
      $component->delete();
    }
    catch (\Exception $e) {
      Error::logException(
        $this->logger,
        $e,
        'Cannot delete database: @message',
        ['@message' => $e->getMessage()],
        LogLevel::ERROR
      );
      $this->messenger->addError($this->t("Cannot delete database. See logs for more details."));

      return [
        'message' => 'Cannot delete database.',
        'data' => [
          'deleteDbResult' => NULL,
          'cleanDatabaseUsers' => NULL,
          'keycloakGroupsDeleteResult' => NULL,
        ],
        'success' => FALSE,
        'error' => $e->getMessage(),
      ];
    }

    return [
      'message' => 'SQL component deleted, users cleaned',
      'data' => [
        'deleteDbResult' => $deleteDbResult,
        'keycloakGroupsDeleteResult' => $keycloakGroupsDeleteResult,
      ],
      'success' => TRUE,
      'error' => NULL,
    ];
  }

  /**
   * Restore Component from Snapshot.
   *
   * @param \Drupal\soda_scs_manager\Entity\SodaScsSnapshotInterface $snapshot
   *   The SODa SCS Snapshot.
   * @param string|null $tempDirPath
   *   The path to the temporary directory.
   *
   * @return \Drupal\soda_scs_manager\ValueObject\SodaScsResult
   *   Result information with restored component.
   *
   *  @todo Are rollback really working?
   */
  public function restoreFromSnapshot(SodaScsSnapshotInterface $snapshot, ?string $tempDirPath): SodaScsResult {
    try {
      //
      // Collect information about the snapshot's SQL component.
      //
      /** @var \Drupal\soda_scs_manager\Entity\SodaScsComponentInterface|null $component */
      $component = $snapshot->get('snapshotOfComponent')->entity ?? NULL;
      if (!$component) {
        return SodaScsResult::failure(
          message: 'Snapshot is not linked to a component.',
          error: 'Missing component on snapshot.',
        );
      }

      $databaseName = $component->get('machineName')->value;
      // @todo Should use the initDatabaseServiceSettings function.
      $dbRootPassword = $this->settings->get('dbRootPassword');

      //
      // Backup current database to rollback tar.
      //
      $rollbackSqlName = 'rollback--' . $databaseName . '--' . date('Ymd-His') . '.sql';
      $rollbackSqlPath = $tempDirPath . '/' . $rollbackSqlName;

      $rollbackDatabaseExecRequestCommand = [
        'bash',
        '-c',
        'mariadb-dump -uroot -p' . $dbRootPassword . ' "' . $databaseName . '" > ' . $rollbackSqlPath,
      ];

      $rollbackDatabaseExecRequestParams = [
        'cmd' => $rollbackDatabaseExecRequestCommand,
        'containerName' => $this->getDatabaseContainerName(),
        'user' => 'root',
      ];

      $rollbackDatabaseExecRequest = $this->sodaScsDockerExecServiceActions->buildCreateRequest($rollbackDatabaseExecRequestParams);
      $rollbackDatabaseExecResponse = $this->sodaScsDockerExecServiceActions->makeRequest($rollbackDatabaseExecRequest);
      if (!$rollbackDatabaseExecResponse['success']) {
        return SodaScsResult::failure(
          error: $rollbackDatabaseExecResponse['error'],
          message: 'Snapshot restoration failed: Could not backup database.',
        );
      }
      $rollbackDatabaseExecId = json_decode($rollbackDatabaseExecResponse['data']['portainerResponse']->getBody()->getContents(), TRUE)['Id'];
      $rollbackDatabaseExecStartRequest = $this->sodaScsDockerExecServiceActions->buildStartRequest(['execId' => $rollbackDatabaseExecId]);
      $rollbackDatabaseExecStartResponse = $this->sodaScsDockerExecServiceActions->makeRequest($rollbackDatabaseExecStartRequest);
      if (!$rollbackDatabaseExecStartResponse['success']) {
        return SodaScsResult::failure(
          error: $rollbackDatabaseExecStartResponse['error'],
          message: 'Snapshot restoration failed: Could not start database rollback exec request.',
        );
      }

      // Wait for the rollback database exec to finish.
      $waitForRollbackDatabaseExecStateResponse = $this->sodaScsContainerHelpers->waitForContainerExecState($rollbackDatabaseExecId, 0);
      if (!$waitForRollbackDatabaseExecStateResponse->success) {
        return SodaScsResult::failure(
          error: $waitForRollbackDatabaseExecStateResponse->error,
          message: 'Snapshot restoration failed: Could not wait for database rollback exec to finish.',
        );
      }

      //
      // Restore database from snapshot.
      //
      // Its already unpacked and validated within the
      // SodaScsSnapshotActions::restoreFromSnapshot logic.
      //
      $snapshotSqlPath = $tempDirPath . '/sql/' . $databaseName . '.sql';
      $restoreFromSnapshotResponse = $this->sodaScsDatabaseHelpers->importDatabaseFromFile($databaseName, $snapshotSqlPath);
      if (!$restoreFromSnapshotResponse->success) {
        return SodaScsResult::failure(
          error: $restoreFromSnapshotResponse->error,
          message: 'Snapshot restoration failed: ' . $restoreFromSnapshotResponse->message,
        );
      }
    }
    catch (\Exception $e) {
      Error::logException(
        $this->logger,
        $e,
        'Snapshot restoration failed: @message',
        ['@message' => $e->getMessage()],
        LogLevel::ERROR
      );
      return SodaScsResult::failure(
        error: $e->getMessage(),
        message: 'Snapshot restoration failed.',
      );
    }
    return SodaScsResult::success(
      message: 'Component restored from snapshot successfully.',
      data: [],
    );
  }

  /**
   * Docker container name for the shared MariaDB service (dbHost setting).
   */
  protected function getDatabaseContainerName(): string {
    // Portainer needs the container name. dbHost may be only the DNS alias.
    return SodaScsDockerDns::database();
  }

  /**
   * Removes the database, groups and entity of a failed createComponent().
   *
   * Runs deleteComponent() on the component, which may still be unsaved. A
   * failure is logged; the caller returns its original error either way.
   *
   * @param \Drupal\soda_scs_manager\Entity\SodaScsComponentInterface $component
   *   The component whose database this call created.
   */
  private function rollBackCreateComponent(SodaScsComponentInterface $component): void {
    $result = $this->deleteComponent($component);
    if (empty($result['success'])) {
      $this->logger->error('Could not remove the database @machineName of a failed SQL component: @error', [
        '@error'       => $result['error'] ?? 'no details',
        '@machineName' => $component->get('machineName')->value,
      ]);
    }
  }

}
