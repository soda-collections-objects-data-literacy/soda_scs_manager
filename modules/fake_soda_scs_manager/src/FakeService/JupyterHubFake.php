<?php

declare(strict_types=1);

namespace Drupal\fake_soda_scs_manager\FakeService;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * JupyterHub: hub users and their default server, which is ready at once.
 */
final class JupyterHubFake extends FakeServiceBase {

  /**
   * {@inheritdoc}
   */
  public function routes(): array {
    $user = '/hub/api/users/' . self::ID;
    return [
      self::route('GET', '/hub/api/?', fn() => self::json(['version' => '5.0.0-fake'])),
      self::route('GET', $user, fn($r, $u) => $this->read('jupyterhub.users', urldecode($u))),
      self::route('POST', $user, fn($r, $u) => $this->createUser(urldecode($u))),
      self::route('DELETE', $user, fn($r, $u) => $this->delete('jupyterhub.users', urldecode($u))),
      self::route('POST', "$user/server", fn($r, $u) => $this->setServer(urldecode($u), TRUE)),
      self::route('DELETE', "$user/server", fn($r, $u) => $this->setServer(urldecode($u), FALSE)),
    ];
  }

  /**
   * Creates a hub user: 201, or 409 when it exists.
   */
  private function createUser(string $name): ResponseInterface {
    $users = $this->store('jupyterhub.users');
    if ($users->has($name)) {
      return self::json(['status' => 409, 'message' => 'User exists'], 409);
    }
    $user = [
      'kind' => 'user',
      'name' => $name,
      'admin' => FALSE,
      'groups' => [],
      'servers' => (object) [],
    ];
    $users->set($name, $user);
    return self::json($user, 201);
  }

  /**
   * Starts or stops the default server of a user.
   */
  private function setServer(string $name, bool $running): ResponseInterface {
    $users = $this->store('jupyterhub.users');
    $user = $users->get($name);
    if ($user === NULL) {
      return self::notFound();
    }
    $server = [
      'name' => '',
      'ready' => TRUE,
      'pending' => NULL,
      'url' => '/user/' . rawurlencode($name) . '/',
    ];
    $user['servers'] = $running ? ['' => $server] : (object) [];
    $users->set($name, $user);
    return $running ? new Response(201) : self::noContent();
  }

}
