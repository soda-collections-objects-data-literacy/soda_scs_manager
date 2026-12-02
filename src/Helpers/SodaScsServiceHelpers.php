<?php

declare(strict_types=1);

namespace Drupal\soda_scs_manager\Helpers;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use GuzzleHttp\ClientInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\TypedData\Exception\MissingDataException;
use Drupal\soda_scs_manager\Entity\SodaScsComponent;
use Drupal\soda_scs_manager\Entity\SodaScsProjectInterface;
use Drupal\soda_scs_manager\Entity\SodaScsStack;
use Drupal\soda_scs_manager\Helpers\SodaScsJupyterHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsWebprotegeHelpers;
use Drupal\soda_scs_manager\Helpers\SodaScsDockerDns;
use Drupal\soda_scs_manager\RequestActions\SodaScsServiceRequestInterface;
use Drupal\soda_scs_manager\ServiceActions\SodaScsServiceActionsInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Helper functions for SCS components.
 *
 * @todo Use health check functions from the service actions.
 */
class SodaScsServiceHelpers {
  use StringTranslationTrait;

  /**
   * Seconds a WebProtégé SSO probe result is reused.
   */
  private const WEBPROTEGE_SSO_PROBE_CACHE_SECONDS = 60;

  /**
   * The HTTP client.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected ClientInterface $httpClient;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The logger factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected LoggerChannelFactoryInterface $loggerFactory;

  /**
   * The messenger service.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected MessengerInterface $messenger;

  /**
   * The settings.
   *
   * @var \Drupal\Core\Config
   */
  protected Config $settings;

  /**
   * The Docker Volumes service actions.
   *
   * @var \Drupal\soda_scs_manager\ServiceActions\SodaScsServiceRequestInterface
   */
  protected SodaScsServiceRequestInterface $dockerVolumesServiceActions;

  /**
   * The openGDB service actions.
   *
   * @var \Drupal\soda_scs_manager\ServiceActions\SodaScsServiceRequestInterface
   */
  protected SodaScsServiceRequestInterface $triplestoreServiceActions;

  /**
   * The Portainer service actions.
   *
   * @var \Drupal\soda_scs_manager\ServiceActions\SodaScsServiceRequestInterface
   */
  protected SodaScsServiceRequestInterface $portainerServiceActions;

  /**
   * The SQL service actions.
   *
   * @var \Drupal\soda_scs_manager\ServiceActions\SodaScsServiceActionsInterface
   */
  protected SodaScsServiceActionsInterface $sqlServiceActions;

  public function __construct(
    ConfigFactoryInterface $configFactory,
    ClientInterface $httpClient,
    EntityTypeManagerInterface $entityTypeManager,
    LoggerChannelFactoryInterface $loggerFactory,
    MessengerInterface $messenger,
    TranslationInterface $stringTranslation,
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
  ) {
    // Services from container.
    $this->settings = $configFactory
      ->getEditable('soda_scs_manager.settings');
    $this->entityTypeManager = $entityTypeManager;
    $this->httpClient = $httpClient;
    $this->loggerFactory = $loggerFactory;
    $this->messenger = $messenger;
    $this->stringTranslation = $stringTranslation;
  }

  /**
   * Initialize database settings.
   *
   * @return array
   *   The database settings.
   */
  public function initDatabaseServiceSettings() {
    $databaseSettings = [];
    $databaseSettings['host'] = $this->settings->get('dbHost');
    $databaseSettings['port'] = $this->settings->get('dbPort');
    $databaseSettings['rootPassword'] = $this->settings->get('dbRootPassword');
    $databaseSettings['managementHost'] = $this->settings->get('dbManagementHost');

    $this->checkSettings($databaseSettings);

    return $databaseSettings;
  }

  /**
   * Docker DNS hostname for in-container database clients (mariadb-dump, etc.).
   *
   * WissKI stacks use the shared `scs--database` service, not a `database`
   * service on the instance internal network.
   */
  public function getDatabaseDockerHost(): string {
    $host = SodaScsDockerDns::configOrEnv(
      $this->settings->get('dbHost'),
      'SCS_CONTAINER_DATABASE',
      'scs--database',
    );
    return str_replace(['https://', 'http://'], '', $host);
  }

  /**
   * Initialize docker api settings.
   *
   * @return array
   *   The docker api settings.
   */
  public function initDockerApiSettings() {
    $dockerApiSettings['name'] = 'Docker API';
    $dockerApiSettings['baseUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.baseUrl');

    $this->checkSettings($dockerApiSettings);

    return $dockerApiSettings;
  }

  /**
   * Initialize docker exec service settings.
   *
   * @return array
   *   The docker exec service settings.
   */
  public function initDockerExecServiceSettings() {
    $dockerExecServiceSettings['name'] = 'Docker exec service';
    $dockerExecServiceSettings['createUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.exec.createUrl');
    $dockerExecServiceSettings['startUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.exec.startUrl');
    $dockerExecServiceSettings['resizeUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.exec.resizeUrl');
    $dockerExecServiceSettings['inspectUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.exec.inspectUrl');

    $this->checkSettings($dockerExecServiceSettings);

    return $dockerExecServiceSettings;
  }

  /**
   * Initializes the Docker run service settings.
   *
   * @return array
   *   The Docker run service settings.
   */
  public function initDockerRunServiceSettings(): array {
    $dockerRunServiceSettings['name'] = 'Docker run service';
    $dockerRunServiceSettings['baseUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.containers.baseUrl');
    $dockerRunServiceSettings['createUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.containers.crussrdr.createUrl');
    $dockerRunServiceSettings['readOneUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.containers.crussrdr.readOneUrl');
    $dockerRunServiceSettings['readAllUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.containers.crussrdr.readAllUrl');
    $dockerRunServiceSettings['updateUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.containers.crussrdr.updateUrl');
    $dockerRunServiceSettings['startUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.containers.crussrdr.startUrl');
    $dockerRunServiceSettings['stopUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.containers.crussrdr.stopUrl');
    $dockerRunServiceSettings['restartUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.containers.crussrdr.restartUrl');
    $dockerRunServiceSettings['deleteUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.containers.crussrdr.deleteUrl');
    $dockerRunServiceSettings['removeUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.containers.crussrdr.deleteUrl');

    $this->checkSettings($dockerRunServiceSettings);

    return $dockerRunServiceSettings;
  }

  /**
   * Initialize docker volumes service settings.
   *
   * @return array
   *   The docker volumes service settings.
   */
  public function initDockerVolumesServiceSettings() {
    $dockerVolumeServiceSettings['name'] = 'Docker volumes service';
    $dockerVolumeServiceSettings['baseUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.volumes.baseUrl');
    $dockerVolumeServiceSettings['createUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.volumes.crud.createUrl');
    $dockerVolumeServiceSettings['readOneUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.volumes.crud.readOneUrl');
    $dockerVolumeServiceSettings['readAllUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.volumes.crud.readAllUrl');
    $dockerVolumeServiceSettings['updateUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.volumes.crud.updateUrl');
    $dockerVolumeServiceSettings['deleteUrl'] = $this->settings->get('portainer.routes.endpoints.dockerApi.volumes.crud.deleteUrl');

    $this->checkSettings($dockerVolumeServiceSettings);

    return $dockerVolumeServiceSettings;
  }

  /**
   * Initialize general settings.
   *
   * @return array
   *   The general settings.
   */
  public function initGeneralSettings() {
    $generalSettings['name'] = 'General';
    $generalSettings['scsHost'] = $this->settings->get('scsHost');

    $this->checkSettings($generalSettings);

    return $generalSettings;
  }

  /**
   * Initialize Access-Proxy settings.
   *
   * @return array
   *   The Access-Proxy settings.
   */
  public function initAccessProxySettings() {
    $accessProxySettings['name'] = 'Access-Proxy';
    $accessProxySettings['containerName'] = SodaScsDockerDns::configOrEnv(
      $this->settings->get('accessProxy.generalSettings.containerName'),
      'SCS_CONTAINER_ACCESS_PROXY',
      SodaScsDockerDns::accessProxy(),
    );

    $this->checkSettings($accessProxySettings);

    return $accessProxySettings;
  }

  /**
   * Initialize JupyterHub settings.
   *
   * @return array
   *   The JupyterHub settings.
   */
  public function initJupyterHubSettings() {
    $jupyterHubSettings['name'] = 'JupyterHub';
    $jupyterHubSettings['baseUrl'] = $this->settings->get('jupyterhub.generalSettings.baseUrl');

    $this->checkSettings($jupyterHubSettings);

    return $jupyterHubSettings;
  }

  /**
   * Initialize keycloak settings.
   *
   * @return array
   *   The keycloak settings.
   */
  public function initKeycloakGeneralSettings() {
    $keycloakSettings['name'] = 'Keycloak general';
    $keycloakSettings['url'] = $this->settings->get('keycloak.keycloakTabs.generalSettings.fields.keycloakUrl');
    $keycloakSettings['realm'] = $this->settings->get('keycloak.keycloakTabs.generalSettings.fields.keycloakRealm');
    $keycloakSettings['adminUsername'] = $this->settings->get('keycloak.keycloakTabs.generalSettings.fields.adminUsername');
    $keycloakSettings['adminPassword'] = $this->settings->get('keycloak.keycloakTabs.generalSettings.fields.adminPassword');
    $keycloakSettings['openIdConnectClientMachineName'] = $this->settings->get('keycloak.keycloakTabs.generalSettings.fields.OpenIdConnectClientMachineName');

    // Miscellaneous routes.
    $keycloakSettings['tokenUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.misc.fields.tokenUrl');

    $this->checkSettings($keycloakSettings);

    return $keycloakSettings;
  }

  /**
   * Initialize keycloak settings.
   *
   * @return array
   *   The keycloak settings.
   */
  public function initKeycloakClientsSettings() {
    $keycloakSettings['name'] = 'Keycloak clients';
    $keycloakSettings['baseUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.clients.fields.baseUrl');
    $keycloakSettings['createUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.clients.fields.crud.fields.createUrl');
    $keycloakSettings['readOneUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.clients.fields.crud.fields.readOneUrl');
    $keycloakSettings['readAllUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.clients.fields.crud.fields.readAllUrl');
    $keycloakSettings['updateUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.clients.fields.crud.fields.updateUrl');
    $keycloakSettings['deleteUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.clients.fields.crud.fields.deleteUrl');

    // Health check URL.
    $keycloakSettings['healthCheckUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.clients.fields.healthCheck.fields.url');

    $this->checkSettings($keycloakSettings);

    return $keycloakSettings;
  }

  /**
   * Initialize keycloak groups settings.
   *
   * @return array
   *   The keycloak groups settings.
   */
  public function initKeycloakGroupsSettings() {
    $keycloakSettings['name'] = 'Keycloak groups';
    $keycloakSettings['baseUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.groups.fields.baseUrl');
    $keycloakSettings['createUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.groups.fields.crud.fields.createUrl');
    $keycloakSettings['readOneUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.groups.fields.crud.fields.readOneUrl');
    $keycloakSettings['readAllUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.groups.fields.crud.fields.readAllUrl');
    $keycloakSettings['updateUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.groups.fields.crud.fields.updateUrl');
    $keycloakSettings['deleteUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.groups.fields.crud.fields.deleteUrl');
    $keycloakSettings['getMembersUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.groups.fields.crud.fields.getMembersUrl');

    $this->checkSettings($keycloakSettings);

    return $keycloakSettings;
  }

  /**
   * Initialize keycloak users settings.
   *
   * @return array
   *   The keycloak users settings.
   */
  public function initKeycloakUsersSettings() {
    $keycloakSettings['name'] = 'Keycloak users';
    $keycloakSettings['baseUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.users.fields.baseUrl');
    $keycloakSettings['createUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.users.fields.crud.fields.createUrl');
    $keycloakSettings['readOneUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.users.fields.crud.fields.readOneUrl');
    $keycloakSettings['readAllUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.users.fields.crud.fields.readAllUrl');
    $keycloakSettings['updateUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.users.fields.crud.fields.updateUrl');
    $keycloakSettings['deleteUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.users.fields.crud.fields.deleteUrl');
    $keycloakSettings['getGroupsOfUserUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.users.fields.crud.fields.getGroupsOfUserUrl');
    $keycloakSettings['addUserToGroupUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.users.fields.crud.fields.addUserToGroupUrl');
    $keycloakSettings['removeUserFromGroupUrl'] = $this->settings->get('keycloak.keycloakTabs.routes.fields.users.fields.crud.fields.removeUserFromGroupUrl');

    $this->checkSettings($keycloakSettings);

    return $keycloakSettings;
  }

  /**
   * Initialize nextcloud settings.
   *
   * @return array
   *   The nextcloud settings.
   */
  public function initNextcloudSettings() {
    $nextcloudSettings['name'] = 'Nextcloud';
    $nextcloudSettings['baseUrl'] = $this->settings->get('nextcloud.generalSettings.baseUrl');
    $nextcloudSettings['oidcUsernamePrefix'] = $this->settings->get('nextcloud.generalSettings.oidcUsernamePrefix') ?? 'keycloak-';
    $nextcloudSettings['useBearerToken'] = (bool) ($this->settings->get('nextcloud.generalSettings.useBearerToken') ?? SodaScsNextcloudHelpers::USE_BEARER_TOKEN_DEFAULT);
    $nextcloudSettings['adminUsername'] = $this->settings->get('nextcloud.generalSettings.adminUsername') ?: '{empty}';
    $nextcloudSettings['adminPassword'] = $this->settings->get('nextcloud.generalSettings.adminPassword') ?: '{empty}';

    $this->checkSettings($nextcloudSettings);

    return $nextcloudSettings;
  }

  /**
   * Initialize portainer service settings.
   *
   * @return array
   *   The portainer service settings.
   */
  public function initPortainerServiceSettings() {
    $portainerServiceSettings['name'] = 'Portainer';
    $portainerServiceSettings['host'] = $this->settings->get('portainer.portainerOptions.host');
    $portainerServiceSettings['authenticationToken'] = $this->settings->get('portainer.portainerOptions.authenticationToken');
    $portainerServiceSettings['endpointId'] = $this->settings->get('portainer.portainerOptions.endpointId');
    $portainerServiceSettings['baseUrl'] = $this->settings->get('portainer.routes.endpoints.baseUrl');
    $portainerServiceSettings['healthCheckUrl'] = $this->settings->get('portainer.routes.endpoints.healthCheck.url');

    $this->checkSettings($portainerServiceSettings);

    return $portainerServiceSettings;
  }

  /**
   * Initialize Portainer stacks settings.
   *
   * @return array
   *   The Portainer stacks settings.
   */
  public function initPortainerStacksSettings() {
    $portainerStacksSettings['name'] = 'Portainer stacks';
    $portainerStacksSettings['baseUrl'] = $this->settings->get('portainer.routes.stacks.baseUrl');
    $portainerStacksSettings['createUrl'] = $this->settings->get('portainer.routes.stacks.crud.createUrl');
    $portainerStacksSettings['readOneUrl'] = $this->settings->get('portainer.routes.stacks.crud.readOneUrl');
    $portainerStacksSettings['readAllUrl'] = $this->settings->get('portainer.routes.stacks.crud.readAllUrl');
    $portainerStacksSettings['updateUrl'] = $this->settings->get('portainer.routes.stacks.crud.updateUrl');
    $portainerStacksSettings['deleteUrl'] = $this->settings->get('portainer.routes.stacks.crud.deleteUrl');

    $this->checkSettings($portainerStacksSettings);

    return $portainerStacksSettings;
  }

  /**
   * Initialize Triplestore misc settings (triplestore misc).
   *
   * @return array
   *   The Triplestore misc settings.
   */
  public function initTriplestoreMiscSettings() {
    $triplestoreMiscSettings['name'] = 'Triplestore misc';
    $triplestoreMiscSettings['healthCheckUrl'] = $this->settings->get('triplestore.routes.misc.healthCheck.url');
    $triplestoreMiscSettings['tokenUrl'] = $this->settings->get('triplestore.routes.misc.token.tokenUrl');

    $this->checkSettings($triplestoreMiscSettings);

    return $triplestoreMiscSettings;
  }

  /**
   * Initialize docker volumes service settings.
   *
   * @return array
   *   The docker volumes service settings.
   */
  public function initTriplestoreRepositoriesSettings() {
    $triplestoreRepositoriesSettings['name'] = 'Triplestore repositories';
    $triplestoreRepositoriesSettings['baseUrl'] = $this->settings->get('triplestore.routes.repositories.baseUrl');
    $triplestoreRepositoriesSettings['createUrl'] = $this->settings->get('triplestore.routes.repositories.crud.createUrl');
    $triplestoreRepositoriesSettings['readOneUrl'] = $this->settings->get('triplestore.routes.repositories.crud.readOneUrl');
    $triplestoreRepositoriesSettings['readAllUrl'] = $this->settings->get('triplestore.routes.repositories.crud.readAllUrl');
    $triplestoreRepositoriesSettings['updateUrl'] = $this->settings->get('triplestore.routes.repositories.crud.updateUrl');
    $triplestoreRepositoriesSettings['deleteUrl'] = $this->settings->get('triplestore.routes.repositories.crud.deleteUrl');
    $triplestoreRepositoriesSettings['healthCheckUrl'] = $this->settings->get('triplestore.routes.repositories.healthCheck.url');

    $this->checkSettings($triplestoreRepositoriesSettings);

    return $triplestoreRepositoriesSettings;
  }

  /**
   * Initialize openGDB service settings.
   *
   * @return array
   *   The openGDB service settings.
   */
  public function initTriplestoreServiceSettings() {
    $triplestoreServiceSettings['name'] = 'Triplestore';
    $triplestoreServiceSettings['host'] = $this->settings->get('triplestore.generalSettings.host');
    $internalHost = trim((string) ($this->settings->get('triplestore.generalSettings.internalHost') ?? ''));
    $triplestoreServiceSettings['internalHost'] = ($internalHost !== '' && $internalHost !== '{empty}')
      ? $internalHost
      : SodaScsDockerDns::authproxyInternalBase();
    $triplestoreServiceSettings['port'] = $this->settings->get('triplestore.generalSettings.port');
    $triplestoreServiceSettings['adminUsername'] = $this->settings->get('triplestore.generalSettings.adminUsername');
    $triplestoreServiceSettings['adminPassword'] = $this->settings->get('triplestore.generalSettings.adminPassword');
    $triplestoreServiceSettings['healthCheckUrl'] = $this->settings->get('triplestore.routes.misc.healthCheck.url');

    $this->checkSettings($triplestoreServiceSettings);

    return $triplestoreServiceSettings;
  }

  /**
   * Initialize Triplestore user settings (triplestore users).
   *
   * @return array
   *   The Triplestore user settings.
   */
  public function initTriplestoreUserSettings() {
    $triplestoreUserSettings['name'] = 'Triplestore users';
    $triplestoreUserSettings['baseUrl'] = $this->settings->get('triplestore.routes.users.baseUrl');
    $triplestoreUserSettings['createUrl'] = $this->settings->get('triplestore.routes.users.crud.createUrl');
    $triplestoreUserSettings['readOneUrl'] = $this->settings->get('triplestore.routes.users.crud.readOneUrl');
    $triplestoreUserSettings['readAllUrl'] = $this->settings->get('triplestore.routes.users.crud.readAllUrl');
    $triplestoreUserSettings['updateUrl'] = $this->settings->get('triplestore.routes.users.crud.updateUrl');
    $triplestoreUserSettings['deleteUrl'] = $this->settings->get('triplestore.routes.users.crud.deleteUrl');

    $this->checkSettings($triplestoreUserSettings);

    return $triplestoreUserSettings;
  }

  /**
   * Initialize Webprotege instance settings.
   *
   * @return array
   *   The Webprotege instance settings.
   */
  public function initWebprotegeInstanceSettings() {
    $webprotegeInstanceSettings['name'] = 'Webprotege instance';
    $webprotegeInstanceSettings['host'] = $this->settings->get('webprotege.generalSettings.host');

    $this->checkSettings($webprotegeInstanceSettings);

    $apiBaseUrl = trim((string) ($this->settings->get('webprotege.generalSettings.apiBaseUrl') ?? ''));
    $apiKey = (string) ($this->settings->get('webprotege.generalSettings.apiKey') ?? '');
    $webprotegeInstanceSettings['apiBaseUrl'] = $apiBaseUrl !== '' && $apiBaseUrl !== '{empty}'
      ? $apiBaseUrl
      : $webprotegeInstanceSettings['host'];
    $webprotegeInstanceSettings['apiKey'] = $apiKey === '{empty}' ? '' : $apiKey;

    return $webprotegeInstanceSettings;
  }

  /**
   * Initialize WissKI instance settings.
   *
   * @return array
   *   The WissKI instance settings.
   */
  public function initWisskiInstanceSettings() {
    $wisskiInstanceSettings['name'] = 'WissKI instance';
    $wisskiInstanceSettings['baseUrl'] = $this->settings->get('wisski.instances.baseUrl');
    $wisskiInstanceSettings['healthCheckUrl'] = $this->settings->get('wisski.instances.misc.healthCheck.url');
    $wisskiInstanceSettings['proxyAddresses'] = $this->settings->get('wisski.instances.proxyAddresses') ?: 'auto';

    // Load versions from entities.
    $versionStorage = $this->entityTypeManager->getStorage('soda_scs_wisski_component_ver');
    $versionEntities = $versionStorage->loadMultiple();
    $versions = [];
    foreach ($versionEntities as $versionEntity) {
      /** @var \Drupal\soda_scs_manager\Entity\SodaScsWisskiComponentVersionInterface $versionEntity */
      $versions[] = [
        'version' => $versionEntity->getVersion(),
        'wisskiStack' => $versionEntity->getWisskiStack(),
        'wisskiImage' => $versionEntity->getWisskiImage(),
        'packageEnvironment' => $versionEntity->getPackageEnvironment(),
      ];
    }

    // Get default version from settings or use first available.
    $defaultVersionId = $this->settings->get('wisski.instances.versions.defaultVersion') ?? '';
    $defaultVersion = NULL;
    if ($defaultVersionId && isset($versionEntities[$defaultVersionId])) {
      $defaultVersion = $versionEntities[$defaultVersionId];
    }
    elseif (!empty($versions)) {
      // Use first version as default if no default is set.
      $defaultVersion = reset($versionEntities);
    }

    if ($defaultVersion) {
      /** @var \Drupal\soda_scs_manager\Entity\SodaScsWisskiComponentVersionInterface $defaultVersion */
      $wisskiInstanceSettings['wisskiStackProductionVersion'] = $defaultVersion->getWisskiStack();
      $wisskiInstanceSettings['wisskiBaseImageProductionVersion'] = $defaultVersion->getWisskiImage();
      $wisskiInstanceSettings['defaultVersion'] = $defaultVersion->getVersion();
      $wisskiInstanceSettings['productionVersion'] = $defaultVersion->getVersion();
      // Used by WissKI create when the component has no version field set (same
      // values as the version entity row used for production defaults).
      // checkSettings() rejects empty strings; use {empty} for optional blanks.
      $wisskiInstanceSettings['starterRecipeProductionVersion'] = $defaultVersion->getWisskiStarterRecipe() ?: '{empty}';
      $wisskiInstanceSettings['defaultDataModelRecipeProductionVersion'] = $defaultVersion->getWisskiDefaultDataModelRecipe() ?: '{empty}';
      $wisskiInstanceSettings['packageEnvironmentProductionVersion'] = $defaultVersion->getPackageEnvironment() ?: '{empty}';
    }
    else {
      $wisskiInstanceSettings['wisskiStackProductionVersion'] = '';
      $wisskiInstanceSettings['wisskiBaseImageProductionVersion'] = '';
      $wisskiInstanceSettings['defaultVersion'] = '';
      $wisskiInstanceSettings['productionVersion'] = '';
      $wisskiInstanceSettings['starterRecipeProductionVersion'] = '{empty}';
      $wisskiInstanceSettings['defaultDataModelRecipeProductionVersion'] = '{empty}';
      $wisskiInstanceSettings['packageEnvironmentProductionVersion'] = '{empty}';
    }

    // Collect all package environments.
    $packageEnvironments = [];
    foreach ($versions as $version) {
      if (!empty($version['packageEnvironment'])) {
        $packageEnvironments[] = $version['packageEnvironment'];
      }
    }
    $wisskiInstanceSettings['packageEnvironments'] = implode(',', $packageEnvironments);

    // Production versions are hardcoded as defaults in docker-compose.yml in
    // stack repository.
    $developmentVersions = $this->settings->get('wisski.instances.versions.development') ?? [];
    $wisskiInstanceSettings['componentDevelopmentVersion'] = $developmentVersions['componentVersion'] ?? '';
    $wisskiInstanceSettings['stackDevelopmentVersion'] = $developmentVersions['composeStack'] ?? '';
    $wisskiInstanceSettings['imageDevelopmentVersion'] = $developmentVersions['image'] ?? '';
    $wisskiInstanceSettings['starterRecipeDevelopmentVersion'] = $developmentVersions['starterRecipe'] ?? '';
    $wisskiInstanceSettings['defaultDataModelRecipeDevelopmentVersion'] = $developmentVersions['defaultDataModelRecipe'] ?? '';
    $wisskiInstanceSettings['varnishImageDevelopmentVersion'] = $developmentVersions['varnishImage'] ?? '';

    $this->checkSettings($wisskiInstanceSettings);

    // No need to check.
    // @todo Clean this up.
    $wisskiInstanceSettings['versions'] = $versions;

    return $wisskiInstanceSettings;
  }

  /**
   * Get WissKI version configuration by version number.
   *
   * @param string $versionNumber
   *   The version number to look up (e.g., "1.0.0").
   *
   * @return array|null
   *   The version configuration array or NULL if not found.
   */
  public function getWisskiVersionConfig(string $versionNumber): ?array {
    $versionStorage = $this->entityTypeManager->getStorage('soda_scs_wisski_component_ver');
    $versionEntities = $versionStorage->loadMultiple();

    // Search for the version by version number.
    foreach ($versionEntities as $versionEntity) {
      /** @var \Drupal\soda_scs_manager\Entity\SodaScsWisskiComponentVersionInterface $versionEntity */
      if ($versionEntity->getVersion() === $versionNumber) {
        return [
          'version' => $versionEntity->getVersion(),
          'wisskiStack' => $versionEntity->getWisskiStack(),
          'wisskiImage' => $versionEntity->getWisskiImage(),
          'packageEnvironment' => $versionEntity->getPackageEnvironment(),
        ];
      }
    }

    return NULL;
  }

  /**
   * Resolves the public service base URL and a login (or entry) URL for a component.
   *
   * WebProtégé opens the ontology project of $project, or of the project the
   * component belongs to when $project is not set.
   *
   * @return array{url: string, loginUrl: string}|null
   *   URLs for known component bundles, or NULL for unknown types.
   */
  public function getComponentServiceAndLoginUrls(SodaScsComponent $component, ?SodaScsProjectInterface $project = NULL): ?array {
    $databaseSettings = $this->initDatabaseServiceSettings();
    $triplestoreSettings = $this->initTriplestoreServiceSettings();
    $webprotegeSettings = $this->initWebprotegeInstanceSettings();
    $bundle = $component->bundle();

    switch ($bundle) {
      case 'soda_scs_sql_component':
        $url = (string) $databaseSettings['managementHost'];
        // A bare host would be a relative redirect target.
        if ($url !== '' && !preg_match('#^https?://#i', $url)) {
          $url = 'https://' . $url;
        }
        $loginUrl = rtrim($url, '/') . '/';
        return ['url' => $url, 'loginUrl' => $loginUrl];

      case 'soda_scs_triplestore_component':
        $url = $triplestoreSettings['host'];
        $loginUrl = rtrim($url, '/') . '/';
        return ['url' => $url, 'loginUrl' => $loginUrl];

      case 'soda_scs_webprotege_component':
        $host = (string) $webprotegeSettings['host'];
        $project ??= $this->loadPartOfProject($component);
        $projectUuid = NULL;
        if ($project !== NULL && $project->hasField('webprotegeProjectId')) {
          $projectUuid = (string) ($project->get('webprotegeProjectId')->value ?? '');
        }
        $projectUuid = $projectUuid !== '' ? $projectUuid : NULL;
        // Without OIDC in WebProtégé the login endpoint is a 404; its own
        // login page is the way in then. An unclear answer keeps SSO.
        $probeUrl = (string) ($webprotegeSettings['apiBaseUrl'] ?? '') ?: $host;
        $url = $this->isWebprotegeSsoOff($probeUrl)
          ? SodaScsWebprotegeHelpers::buildProjectHashUrl($host, $projectUuid)
          : SodaScsWebprotegeHelpers::buildProjectLoginUrl($host, $projectUuid);
        $loginUrl = rtrim($host, '/') . '/';
        return ['url' => $url, 'loginUrl' => $loginUrl];

      case 'soda_scs_wisski_component':
        $machineName = (string) $component->get('machineName')->value;
        $url = $this->wisskiInstanceBaseUrl($machineName);
        $base = rtrim($url, '/');
        $loginUrl = $base . '/user/login';
        return ['url' => $url, 'loginUrl' => $loginUrl];

      default:
        return NULL;
    }
  }

  /**
   * Whether WebProtégé answered that its OIDC login does not exist.
   *
   * Cached for a minute: component pages build the link on every view.
   *
   * @param string $baseUrl
   *   A WebProtégé base URL the Manager can reach.
   */
  protected function isWebprotegeSsoOff(string $baseUrl): bool {
    $cid = 'soda_scs_manager:webprotege_oidc_login:' . $baseUrl;
    if (($cached = $this->cache->get($cid)) !== FALSE) {
      return (bool) $cached->data;
    }
    $probe = SodaScsWebprotegeHelpers::probeOidcLogin($this->httpClient, $baseUrl);
    if ($probe['enabled'] === NULL) {
      $this->loggerFactory->get('soda_scs_manager')->notice('Could not tell whether WebProtégé at @url has its OIDC login, so its link keeps single sign-on: @reason.', [
        '@url' => $baseUrl,
        '@reason' => $probe['reason'],
      ]);
    }
    $isOff = $probe['enabled'] === FALSE;
    $this->cache->set($cid, $isOff, time() + self::WEBPROTEGE_SSO_PROBE_CACHE_SECONDS);
    return $isOff;
  }

  /**
   * Resolves the public service base URL and a login (or entry) URL for a stack.
   *
   * JupyterHub opens the project's shared Lab through the hub launcher. The
   * project is $project, or the project the stack belongs to when $project is
   * not set.
   *
   * @return array{url: string, loginUrl: string}|null
   *   URLs for known stack bundles, or NULL for unknown types.
   */
  public function getStackServiceAndLoginUrls(SodaScsStack $stack, ?SodaScsProjectInterface $project = NULL): ?array {
    $jupyterSettings = $this->initJupyterHubSettings();
    $bundle = $stack->bundle();

    switch ($bundle) {
      case 'soda_scs_wisski_stack':
        $machineName = (string) $stack->get('machineName')->value;
        $url = $this->wisskiInstanceBaseUrl($machineName);
        $base = rtrim($url, '/');
        $loginUrl = $base . '/user/login';
        return ['url' => $url, 'loginUrl' => $loginUrl];

      case 'soda_scs_jupyter_stack':
        $url = $jupyterSettings['baseUrl'];
        $base = rtrim((string) $url, '/');
        $loginUrl = $base . '/hub/login';
        // The hub launcher opens the project's shared Lab for every member.
        $project ??= $this->loadPartOfProject($stack);
        if ($project !== NULL) {
          $url = SodaScsJupyterHelpers::buildProjectLauncherUrl((string) $url, $project);
        }
        return ['url' => $url, 'loginUrl' => $loginUrl];

      default:
        return NULL;
    }
  }

  /**
   * Public host label for a WissKI instance.
   *
   * Component machine names keep a leading "wisski-" and stack machine names
   * a leading "stack-". The public host is already under ".wisski", so that
   * prefix is not part of the hostname. Exactly one leading prefix is removed.
   *
   * @param string $machineName
   *   Stored machine name, or the name as entered when it has no prefix yet.
   *
   * @return string
   *   The label substituted for {instanceId}.
   */
  public static function wisskiPublicInstanceId(string $machineName): string {
    $publicId = preg_replace('/^(?:wisski-|stack-)/', '', $machineName, 1);
    if (!is_string($publicId) || $publicId === '') {
      return $machineName;
    }
    return $publicId;
  }

  /**
   * Public base URL of a WissKI instance.
   *
   * @param string $machineName
   *   Stored machine name (wisski-… or stack-…).
   *
   * @return string
   *   Base URL from settings, with {instanceId} replaced by the public label.
   *
   * @throws \Drupal\Core\TypedData\Exception\MissingDataException
   *   When WissKI instance settings are incomplete.
   */
  public function wisskiInstanceBaseUrl(string $machineName): string {
    $wisskiInstanceSettings = $this->initWisskiInstanceSettings();
    return str_replace(
      '{instanceId}',
      self::wisskiPublicInstanceId($machineName),
      (string) $wisskiInstanceSettings['baseUrl'],
    );
  }

  /**
   * Loads the project a component or stack belongs to.
   */
  private function loadPartOfProject(SodaScsComponent|SodaScsStack $entity): ?SodaScsProjectInterface {
    if (!$entity->hasField('partOfProjects') || $entity->get('partOfProjects')->isEmpty()) {
      return NULL;
    }
    $project = $entity->get('partOfProjects')->entity;
    return $project instanceof SodaScsProjectInterface ? $project : NULL;
  }

  /**
   * Check if the settings are valid, replace {empty} with empty string.
   *
   * @param array $settings
   *   The settings to check.
   */
  private function checkSettings(array &$settings) {
    foreach ($settings as $key => &$value) {
      if (is_array($value)) {
        foreach ($value as $key2 => &$value2) {
          if (is_bool($value2)) {
            continue;
          }
          if (empty($value2)) {
            throw new MissingDataException($settings['name'] . ' ' . $key . ' ' . $key2 . ' setting is not set.');
          }
          $value2 = str_replace('{empty}', '', $value2);
        }
      }
      if (is_bool($value)) {
        continue;
      }
      if (empty($value)) {
        throw new MissingDataException($settings['name'] . ' ' . $key . ' setting is not set.');
      }
      $value = str_replace('{empty}', '', $value);
    }
  }

}
