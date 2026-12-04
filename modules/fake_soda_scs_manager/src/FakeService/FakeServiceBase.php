<?php

declare(strict_types=1);

namespace Drupal\fake_soda_scs_manager\FakeService;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * One fake service: its routes and the helpers they share.
 *
 * Objects a service creates and reads back live in key-value collections
 * named "fake_soda_scs_manager.<service>.<type>".
 */
abstract class FakeServiceBase {

  /**
   * One path segment, for route patterns.
   */
  protected const ID = '([^/]+)';

  /**
   * Mount root of the Drive mounter.
   */
  protected const MOUNTER_ROOT = '/mnt/nextcloud';

  /**
   * The mounter's root in Drupal's container, with the project folders.
   */
  protected const MOUNTS_ROOT = '/mnt/nextcloud-mounts';

  public function __construct(
    protected readonly KeyValueFactoryInterface $keyValueFactory,
    protected readonly UuidInterface $uuid,
  ) {}

  /**
   * The routes of the service.
   *
   * @return list<array{0: string, 1: string, 2: callable}>
   *   Method ("*" for any), path regex and answer. The answer gets the
   *   request and the capture groups of the regex.
   */
  abstract public function routes(): array;

  /**
   * One route.
   */
  protected static function route(string $method, string $pattern, callable $answer): array {
    return [$method, $pattern, $answer];
  }

  /**
   * A collection of the fake state, e.g. "keycloak.groups".
   */
  protected function store(string $collection): KeyValueStoreInterface {
    return $this->keyValueFactory->get('fake_soda_scs_manager.' . $collection);
  }

  /**
   * The next number of a counter, for services with numeric ids.
   */
  protected function nextId(string $counter): int {
    $counters = $this->store('counters');
    $id = (int) $counters->get($counter, 0) + 1;
    $counters->set($counter, $id);
    return $id;
  }

  /**
   * The JSON body of a request, or its form fields, as an array.
   */
  protected static function body(RequestInterface $request): array {
    $raw = (string) $request->getBody();
    $data = json_decode($raw, TRUE);
    if (is_array($data)) {
      return $data;
    }
    parse_str($raw, $form);
    return $form;
  }

  /**
   * The query parameters of a request.
   */
  protected static function query(RequestInterface $request): array {
    parse_str($request->getUri()->getQuery(), $query);
    return $query;
  }

  /**
   * A JSON response.
   */
  protected static function json(mixed $data, int $status = 200): ResponseInterface {
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
  }

  /**
   * A text or HTML response.
   */
  protected static function text(string $body, string $type = 'text/plain', int $status = 200): ResponseInterface {
    return new Response($status, ['Content-Type' => $type], $body);
  }

  /**
   * An empty 204 response.
   */
  protected static function noContent(): ResponseInterface {
    return new Response(204);
  }

  /**
   * A 404 response.
   */
  protected static function notFound(string $message = 'Not found'): ResponseInterface {
    return self::json(['error' => $message, 'message' => $message], 404);
  }

  /**
   * All objects of a collection, as a list.
   */
  protected function all(string $collection): array {
    return array_values($this->store($collection)->getAll());
  }

  /**
   * One object as JSON, or 404.
   */
  protected function read(string $collection, string $id): ResponseInterface {
    $item = $this->store($collection)->get($id);
    return $item === NULL ? self::notFound() : self::json($item);
  }

  /**
   * Merges the request body into an object: 204, or 404.
   */
  protected function update(string $collection, string $id, RequestInterface $request): ResponseInterface {
    $item = $this->store($collection)->get($id);
    if ($item === NULL) {
      return self::notFound();
    }
    $this->store($collection)->set($id, self::body($request) + $item);
    return self::noContent();
  }

  /**
   * Deletes an object: 204, also when it was gone already.
   */
  protected function delete(string $collection, string $id): ResponseInterface {
    $this->store($collection)->delete($id);
    return self::noContent();
  }

  /**
   * Shows every Team Folder as a directory under every fake Drive mount.
   *
   * The mounter's mount point /mnt/nextcloud/<path> is
   * /mnt/nextcloud-mounts/<path> in Drupal's container; the dev-manager
   * mounts a tmpfs there. Called when a mount or a Team Folder is created,
   * and on every mount listing, since a container recreate empties the tmpfs.
   */
  protected function showTeamFolders(): void {
    $names = array_map(
      fn(array $folder): string => ltrim((string) $folder['path'], '/'),
      $this->all('nextcloud.folders'),
    );
    foreach (array_keys($this->store('mounter.mounts')->getAll()) as $point) {
      $local = self::MOUNTS_ROOT . substr((string) $point, strlen(self::MOUNTER_ROOT));
      foreach (['', ...$names] as $name) {
        $dir = $name === '' ? $local : $local . '/' . $name;
        if (!is_dir($dir)) {
          @mkdir($dir, 0775, TRUE);
        }
      }
    }
  }

}
