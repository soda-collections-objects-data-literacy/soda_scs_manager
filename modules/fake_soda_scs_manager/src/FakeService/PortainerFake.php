<?php

declare(strict_types=1);

namespace Drupal\fake_soda_scs_manager\FakeService;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Portainer: stacks, and the Docker API of the endpoint.
 *
 * Containers are addressed by name or id. A name the module asks for is a
 * running, healthy container from then on; stop and start change that. Exec
 * commands succeed without output.
 */
final class PortainerFake extends FakeServiceBase {

  /**
   * {@inheritdoc}
   */
  public function routes(): array {
    $id = self::ID;
    $stack = '/api/stacks/(\d+)';
    $docker = '/api/endpoints/\d+/docker';
    $containers = "$docker/containers";
    return [
      self::route('GET', '/api/endpoints/(\d+)', fn($r, $e) => self::json([
        'Id' => (int) $e,
        'Name' => 'local',
        'Status' => 1,
        'Type' => 1,
      ])),
      self::route('GET', '/api/system/status', fn() => self::json(['Version' => '2.0.0-fake'])),
      // Stacks.
      self::route('GET', '/api/stacks', fn() => self::json($this->all('portainer.stacks'))),
      self::route('POST', '/api/stacks/create/standalone/(?:repository|string|file)', fn($r) => $this->createStack($r)),
      self::route('GET', $stack, fn($r, $s) => $this->read('portainer.stacks', $s)),
      self::route('PUT', "$stack(?:/git(?:/redeploy)?)?", fn($r, $s) => $this->updateStack($s, $r)),
      self::route('POST', "$stack/git(?:/redeploy)?", fn($r, $s) => $this->updateStack($s, $r)),
      self::route('POST', "$stack/(start|stop)", fn($r, $s, $action) => $this->setStackStatus($s, $action === 'start')),
      self::route('DELETE', $stack, fn($r, $s) => $this->delete('portainer.stacks', $s)),
      // Containers.
      self::route('GET', "$containers/json", fn($r) => self::json($this->listContainers($r))),
      self::route('POST', "$containers/create", fn($r) => $this->createContainer($r)),
      self::route('GET', "$containers/$id/json", fn($r, $c) => self::json($this->inspect($this->container(urldecode($c))))),
      self::route('POST', "$containers/$id/(?:start|restart|unpause)", fn($r, $c) => $this->setRunning(urldecode($c), TRUE)),
      self::route('POST', "$containers/$id/(?:stop|kill|pause)", fn($r, $c) => $this->setRunning(urldecode($c), FALSE)),
      self::route('POST', "$containers/$id/(?:update|rename|wait)", fn() => self::json([
        'StatusCode' => 0,
        'Warnings' => [],
      ])),
      self::route('GET', "$containers/$id/logs", fn() => self::text('')),
      self::route('DELETE', "$containers/$id", fn($r, $c) => $this->deleteContainer(urldecode($c))),
      self::route('POST', "$containers/prune", fn() => self::json(['ContainersDeleted' => [], 'SpaceReclaimed' => 0])),
      // Exec.
      self::route('POST', "$containers/$id/exec", fn() => self::json(['Id' => 'exec-' . $this->uuid->generate()])),
      self::route('POST', "$docker/exec/$id/start", fn() => self::text('', 'application/vnd.docker.raw-stream')),
      self::route('POST', "$docker/exec/$id/resize", fn() => new Response(200)),
      self::route('GET', "$docker/exec/$id/json", fn($r, $e) => self::json([
        'ID' => $e,
        'Running' => FALSE,
        'ExitCode' => 0,
      ])),
      // Images and volumes.
      self::route('POST', "$docker/images/create", fn() => self::json(['status' => 'Downloaded newer image (fake)'])),
      self::route('GET', "$docker/images/$id/json", fn($r, $i) => self::json([
        'Id' => 'sha256:fake',
        'RepoTags' => [urldecode($i)],
      ])),
      self::route('GET', "$docker/volumes", fn() => self::json([
        'Volumes' => $this->all('portainer.volumes'),
        'Warnings' => [],
      ])),
      self::route('POST', "$docker/volumes/create", fn($r) => $this->createVolume($r)),
      self::route('GET', "$docker/volumes/$id", fn($r, $v) => $this->read('portainer.volumes', urldecode($v))),
      self::route('DELETE', "$docker/volumes/$id", fn($r, $v) => $this->delete('portainer.volumes', urldecode($v))),
    ];
  }

  /**
   * Creates a stack: the JSON Portainer answers with.
   */
  private function createStack(RequestInterface $request): ResponseInterface {
    $body = self::body($request);
    $id = $this->nextId('portainer.stacks');
    $stack = [
      'Id' => $id,
      'Name' => (string) ($body['Name'] ?? $body['name'] ?? 'stack' . $id),
      'Type' => 2,
      'EndpointId' => 1,
      'Status' => 1,
      'Env' => array_values((array) ($body['Env'] ?? $body['env'] ?? [])),
      'GitConfig' => [
        'URL' => (string) ($body['RepositoryURL'] ?? $body['repositoryURL'] ?? ''),
        'ReferenceName' => (string) ($body['RepositoryReferenceName'] ?? $body['repositoryReferenceName'] ?? ''),
        'ConfigFilePath' => (string) ($body['ComposeFile'] ?? $body['composeFile'] ?? 'docker-compose.yml'),
      ],
      'CreationDate' => time(),
    ];
    $this->store('portainer.stacks')->set((string) $id, $stack);
    return self::json($stack);
  }

  /**
   * Updates the environment or git reference of a stack and returns it.
   */
  private function updateStack(string $id, RequestInterface $request): ResponseInterface {
    $stacks = $this->store('portainer.stacks');
    $stack = $stacks->get($id);
    if ($stack === NULL) {
      return self::notFound('Stack not found');
    }
    $body = self::body($request);
    if (isset($body['Env']) || isset($body['env'])) {
      $stack['Env'] = array_values((array) ($body['Env'] ?? $body['env']));
    }
    if (isset($body['RepositoryReferenceName'])) {
      $stack['GitConfig']['ReferenceName'] = (string) $body['RepositoryReferenceName'];
    }
    $stacks->set($id, $stack);
    return self::json($stack);
  }

  /**
   * Starts (status 1) or stops (status 2) a stack.
   */
  private function setStackStatus(string $id, bool $start): ResponseInterface {
    $stacks = $this->store('portainer.stacks');
    $stack = $stacks->get($id);
    if ($stack === NULL) {
      return self::notFound('Stack not found');
    }
    $stack['Status'] = $start ? 1 : 2;
    $stacks->set($id, $stack);
    return self::json($stack);
  }

  /**
   * A container by name or id; an unknown name becomes a running container.
   */
  private function container(string $nameOrId): array {
    $name = ltrim($nameOrId, '/');
    $containers = $this->store('portainer.containers');
    foreach ($containers->getAll() as $container) {
      if ($container['Id'] === $nameOrId || $container['Name'] === $name) {
        return $container;
      }
    }
    $container = [
      'Id' => hash('sha256', $name),
      'Name' => $name,
      'Image' => 'fake/image:latest',
      'Running' => TRUE,
      'Created' => time(),
      'Labels' => [],
      'Env' => [],
    ];
    $containers->set($container['Id'], $container);
    return $container;
  }

  /**
   * Containers for "containers/json", by the name filter if there is one.
   */
  private function listContainers(RequestInterface $request): array {
    $filters = json_decode((string) (self::query($request)['filters'] ?? ''), TRUE) ?: [];
    $containers = empty($filters['name'])
      ? $this->all('portainer.containers')
      : array_map(fn($name): array => $this->container((string) $name), (array) $filters['name']);
    return array_map(fn(array $c): array => [
      'Id' => $c['Id'],
      'Names' => ['/' . $c['Name']],
      'Image' => $c['Image'],
      'ImageID' => 'sha256:fake',
      'Created' => $c['Created'],
      'State' => $c['Running'] ? 'running' : 'exited',
      'Status' => $c['Running'] ? 'Up (healthy)' : 'Exited (0)',
      'Labels' => (object) $c['Labels'],
    ], $containers);
  }

  /**
   * The inspect JSON of a container.
   */
  private function inspect(array $c): array {
    return [
      'Id' => $c['Id'],
      'Name' => '/' . $c['Name'],
      'Image' => 'sha256:fake',
      'Created' => date('c', $c['Created']),
      'State' => [
        'Status' => $c['Running'] ? 'running' : 'exited',
        'Running' => $c['Running'],
        'Paused' => FALSE,
        'Restarting' => FALSE,
        'ExitCode' => 0,
        'Health' => ['Status' => $c['Running'] ? 'healthy' : 'unhealthy'],
      ],
      'Config' => [
        'Image' => $c['Image'],
        'Env' => $c['Env'],
        'Labels' => (object) $c['Labels'],
      ],
      'HostConfig' => ['Binds' => [], 'RestartPolicy' => ['Name' => 'unless-stopped']],
      'Mounts' => [],
      'NetworkSettings' => ['Networks' => (object) []],
    ];
  }

  /**
   * Creates a container ("docker run").
   */
  private function createContainer(RequestInterface $request): ResponseInterface {
    $body = self::body($request);
    $container = $this->container((string) (self::query($request)['name'] ?? 'run-' . $this->uuid->generate()));
    $container['Image'] = (string) ($body['Image'] ?? $container['Image']);
    $container['Env'] = array_values((array) ($body['Env'] ?? []));
    $container['Labels'] = (array) ($body['Labels'] ?? []);
    $this->store('portainer.containers')->set($container['Id'], $container);
    return self::json(['Id' => $container['Id'], 'Warnings' => []], 201);
  }

  /**
   * Starts or stops a container.
   */
  private function setRunning(string $nameOrId, bool $running): ResponseInterface {
    $container = $this->container($nameOrId);
    $container['Running'] = $running;
    $this->store('portainer.containers')->set($container['Id'], $container);
    return self::noContent();
  }

  /**
   * Removes a container.
   */
  private function deleteContainer(string $nameOrId): ResponseInterface {
    $this->store('portainer.containers')->delete($this->container($nameOrId)['Id']);
    return self::noContent();
  }

  /**
   * Creates a Docker volume.
   */
  private function createVolume(RequestInterface $request): ResponseInterface {
    $body = self::body($request);
    $name = (string) ($body['Name'] ?? 'volume-' . $this->uuid->generate());
    $volume = [
      'Name' => $name,
      'Driver' => 'local',
      'Mountpoint' => '/var/lib/docker/volumes/' . $name . '/_data',
      'Labels' => (object) ($body['Labels'] ?? []),
      'Scope' => 'local',
      'CreatedAt' => date('c'),
    ];
    $this->store('portainer.volumes')->set($name, $volume);
    return self::json($volume, 201);
  }

}
