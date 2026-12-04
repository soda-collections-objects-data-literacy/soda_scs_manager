<?php

declare(strict_types=1);

namespace Drupal\fake_soda_scs_manager\FakeService;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Nextcloud: Team Folders, OCS, app passwords, activity and WebDAV.
 *
 * The Team Folders come from the SCS integration app; OCS covers users and
 * groups.
 */
final class NextcloudFake extends FakeServiceBase {

  /**
   * {@inheritdoc}
   */
  public function routes(): array {
    $id = self::ID;
    $api = '/ocs/v2\.php/apps/scs_manager_integration/api/v1';
    $cloud = '/ocs/v[12]\.php/cloud';
    $ok = fn($r) => self::ocs([], request: $r);
    return [
      self::route('GET', "$api/folders", fn() => self::ocs(['folders' => $this->all('nextcloud.folders')])),
      self::route('POST', "$api/folders", fn($r) => self::ocs(['folder' => $this->createFolder($r)])),
      self::route('GET', "$api/folders/(\d+)", fn($r, $f) => $this->folder($f)),
      self::route('PATCH', "$api/folders/(\d+)", fn($r, $f) => $this->updateFolder($f, $r)),
      self::route('PUT', "$api/folders/(\d+)", fn($r, $f) => $this->updateFolder($f, $r)),
      self::route('DELETE', "$api/folders/(\d+)", fn($r, $f) => $this->deleteFolder($f)),
      self::route('GET', "$api/folders/(\d+)/feed", fn($r, $f) => $this->feed($f)),
      // The account the Manager connects with, and the users it manages.
      self::route('GET', "$cloud/user", fn($r) => self::ocs($this->user('fake', ['admin']), request: $r)),
      self::route('GET', "$cloud/users", fn($r) => self::ocs(['users' => []], request: $r)),
      self::route('POST', "$cloud/users", fn($r) => self::ocs([
        'id' => (string) (self::body($r)['userid'] ?? 'fake'),
      ], request: $r)),
      self::route('GET', "$cloud/users/$id", fn($r, $u) => self::ocs($this->user(urldecode($u)), request: $r)),
      self::route('PUT', "$cloud/users/$id", $ok),
      self::route('DELETE', "$cloud/users/$id", $ok),
      self::route('GET', "$cloud/users/$id/groups", fn($r) => self::ocs(['groups' => []], request: $r)),
      self::route('POST', "$cloud/users/$id/groups", $ok),
      self::route('DELETE', "$cloud/users/$id/groups", $ok),
      self::route('GET', "$cloud/groups(?:/details)?", fn($r) => self::ocs(['groups' => []], request: $r)),
      self::route('POST', "$cloud/groups", $ok),
      self::route('DELETE', "$cloud/groups/$id", $ok),
      self::route('GET', '/ocs/v2\.php/core/getapppassword', fn() => self::ocs(['apppassword' => 'fake-app-password'])),
      self::route('DELETE', '/ocs/v2\.php/core/apppassword', $ok),
      self::route('GET', '/ocs/v2\.php/apps/activity/api/v2/activity(?:/.*)?', $ok),
      // WebDAV: every write succeeds, a folder listing is empty.
      self::route('PROPFIND', '/remote\.php/dav/.*', fn() => self::text(
        '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:"/>',
        'application/xml; charset=utf-8',
        207,
      )),
      self::route('*', '/remote\.php/dav/.*', fn() => new Response(201)),
    ];
  }

  /**
   * A Nextcloud user as OCS returns it.
   */
  private function user(string $name, array $groups = []): array {
    return [
      'id' => $name,
      'enabled' => TRUE,
      'displayname' => $name,
      'email' => $name . '@example.invalid',
      'groups' => $groups,
      'quota' => ['used' => 0],
    ];
  }

  /**
   * Creates a Team Folder like the integration app (createOrRegister).
   */
  private function createFolder(RequestInterface $request): array {
    $body = self::body($request);
    $id = $this->nextId('nextcloud.folders');
    $name = (string) ($body['label'] ?? $body['name'] ?? 'Folder ' . $id);
    $folder = [
      'id' => $id,
      'groupFolderId' => $id,
      'name' => $name,
      'label' => $name,
      'machineName' => (string) ($body['machineName'] ?? ''),
      'path' => '/' . $name,
      'externalProjectId' => (string) ($body['externalProjectId'] ?? ''),
      'rootFileId' => 1000 + $id,
      'createdBy' => 'fake',
      'createdAt' => time(),
      'managed' => TRUE,
      'groups' => array_values((array) ($body['groups'] ?? [])),
      'accessible' => TRUE,
    ];
    $this->store('nextcloud.folders')->set((string) $id, $folder);
    $this->showTeamFolders();
    return $folder;
  }

  /**
   * One Team Folder, or 404.
   */
  private function folder(string $id): ResponseInterface {
    $folder = $this->store('nextcloud.folders')->get($id);
    return $folder === NULL ? self::folderNotFound() : self::ocs(['folder' => $folder]);
  }

  /**
   * Renames a Team Folder or changes its groups.
   */
  private function updateFolder(string $id, RequestInterface $request): ResponseInterface {
    $folders = $this->store('nextcloud.folders');
    $folder = $folders->get($id);
    if ($folder === NULL) {
      return self::folderNotFound();
    }
    $body = self::body($request);
    if (isset($body['label']) || isset($body['name'])) {
      $folder['label'] = $folder['name'] = (string) ($body['label'] ?? $body['name']);
      $folder['path'] = '/' . $folder['name'];
    }
    if (isset($body['groups'])) {
      $folder['groups'] = array_values((array) $body['groups']);
    }
    $folders->set($id, $folder);
    return self::ocs(['folder' => $folder]);
  }

  /**
   * Deletes a Team Folder.
   */
  private function deleteFolder(string $id): ResponseInterface {
    $folders = $this->store('nextcloud.folders');
    if (!$folders->has($id)) {
      return self::folderNotFound();
    }
    $folders->delete($id);
    return self::ocs(['deleted' => TRUE, 'folderId' => (int) $id]);
  }

  /**
   * The activity feed of a Team Folder: empty.
   */
  private function feed(string $id): ResponseInterface {
    $folder = $this->store('nextcloud.folders')->get($id);
    if ($folder === NULL) {
      return self::folderNotFound();
    }
    return self::ocs([
      'folderId' => (int) $id,
      'externalProjectId' => $folder['externalProjectId'],
      'machineName' => $folder['machineName'],
      'name' => $folder['name'],
      'label' => $folder['label'],
      'items' => [],
    ]);
  }

  /**
   * The integration app's answer for an unknown Team Folder.
   */
  private static function folderNotFound(): ResponseInterface {
    return self::ocs(NULL, 404, 'Managed folder not found');
  }

  /**
   * An OCS response: JSON envelope with meta and data.
   *
   * OCS v1 reports success as statuscode 100, v2 as the HTTP status; pass
   * the request where both versions share a route.
   */
  private static function ocs(
    mixed $data,
    int $status = 200,
    string $message = 'OK',
    ?RequestInterface $request = NULL,
  ): ResponseInterface {
    $v1 = $request !== NULL && str_contains($request->getUri()->getPath(), '/ocs/v1.php/');
    return self::json([
      'ocs' => [
        'meta' => [
          'status' => $status < 300 ? 'ok' : 'failure',
          'statuscode' => $v1 && $status < 300 ? 100 : $status,
          'message' => $message,
        ],
        'data' => $data ?? [],
      ],
    ], $status);
  }

}
