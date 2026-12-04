<?php

declare(strict_types=1);

namespace Drupal\fake_soda_scs_manager\FakeService;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The triplestore: RDF4J behind the OpenGDB proxy.
 *
 * Users (kept by name) and repositories are stored; SPARQL queries return
 * no rows, updates and statement uploads succeed.
 */
final class TriplestoreFake extends FakeServiceBase {

  /**
   * {@inheritdoc}
   */
  public function routes(): array {
    $id = self::ID;
    $users = '/rest/security/users';
    $repos = '/rest/repositories';
    $noRows = fn() => self::json(['head' => ['vars' => []], 'results' => ['bindings' => []]]);
    return [
      self::route('POST', '/api-token-auth/?', fn() => self::json(['token' => 'fake-triplestore-token'])),
      self::route('GET', '/protocol', fn() => self::text('12')),
      // Users.
      self::route('GET', $users, fn() => self::json($this->all('triplestore.users'))),
      self::route('GET', "$users/$id", fn($r, $u) => $this->read('triplestore.users', urldecode($u))),
      self::route('POST', "$users/$id", fn($r, $u) => $this->putUser(urldecode($u), $r, 201)),
      self::route('PUT', "$users/$id", fn($r, $u) => $this->putUser(urldecode($u), $r, 200)),
      self::route('PATCH', "$users/$id", fn($r, $u) => $this->putUser(urldecode($u), $r, 200)),
      self::route('DELETE', "$users/$id", fn($r, $u) => $this->delete('triplestore.users', urldecode($u))),
      // Repositories.
      self::route('GET', $repos, fn() => self::json($this->all('triplestore.repositories'))),
      self::route('POST', $repos, fn($r) => $this->createRepository($r)),
      self::route('GET', "$repos/$id", fn($r, $repo) => $this->read('triplestore.repositories', $repo)),
      self::route('PUT', "$repos/$id", fn($r, $repo) => $this->update('triplestore.repositories', $repo, $r)),
      self::route('DELETE', "$repos/$id", fn($r, $repo) => $this->delete('triplestore.repositories', $repo)),
      self::route('GET', "$repos/$id/size", fn() => self::json(['inferred' => 0, 'explicit' => 0, 'total' => 0])),
      // SPARQL.
      self::route('GET', "/repositories/$id", $noRows),
      self::route('POST', "/repositories/$id", $noRows),
      self::route('GET', "/repositories/$id/size", fn() => self::text('0')),
      self::route('*', "/repositories/$id/statements", fn() => self::noContent()),
    ];
  }

  /**
   * Creates or replaces a user.
   */
  private function putUser(string $username, RequestInterface $request, int $status): ResponseInterface {
    $users = $this->store('triplestore.users');
    $user = ['username' => $username] + self::body($request) + ($users->get($username) ?? []) + [
      'grantedAuthorities' => ['ROLE_USER'],
      'appSettings' => [],
    ];
    unset($user['password']);
    $users->set($username, $user);
    return new Response($status);
  }

  /**
   * Creates a repository from its config (JSON or an uploaded config file).
   */
  private function createRepository(RequestInterface $request): ResponseInterface {
    $body = self::body($request);
    $id = (string) ($body['id'] ?? '');
    $pattern = '/(?:rep:repositoryID|"id")\s*[:"]?\s*"([^"]+)"/';
    if ($id === '' && preg_match($pattern, (string) $request->getBody(), $matches)) {
      $id = $matches[1];
    }
    if ($id === '') {
      $id = 'repo' . $this->uuid->generate();
    }
    $this->store('triplestore.repositories')->set($id, [
      'id' => $id,
      'title' => (string) ($body['title'] ?? $id),
      'type' => 'native',
      'readable' => TRUE,
      'writable' => TRUE,
      'state' => 'RUNNING',
    ]);
    return new Response(201);
  }

}
