<?php

declare(strict_types=1);

namespace Drupal\fake_soda_scs_manager\FakeService;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Keycloak: token, groups, users, clients and group memberships.
 *
 * The module creates an object and then searches for it, so groups, users
 * and clients are kept. A user looked up by an unknown exact username is
 * created on the fly: every account of the site exists in Keycloak, as on a
 * real site where the accounts come from there.
 */
final class KeycloakFake extends FakeServiceBase {

  /**
   * {@inheritdoc}
   */
  public function routes(): array {
    $id = self::ID;
    $realm = '/admin/realms/[^/]+';
    $secret = fn() => self::json(['type' => 'secret', 'value' => 'fake-client-secret']);
    return [
      self::route('POST', '/realms/[^/]+/protocol/openid-connect/token', fn() => self::json([
        'access_token' => 'fake-access-token',
        'expires_in' => 3600,
        'refresh_expires_in' => 3600,
        'token_type' => 'Bearer',
      ])),
      // Groups.
      self::route('GET', "$realm/groups", fn($r) => self::json($this->search('groups', $r, ['name']))),
      self::route('POST', "$realm/groups", fn($r) => $this->create('groups', $r, [
        'subGroups' => [],
        'attributes' => [],
      ])),
      self::route('GET', "$realm/groups/$id", fn($r, $g) => $this->read('keycloak.groups', $g)),
      self::route('PUT', "$realm/groups/$id", fn($r, $g) => $this->update('keycloak.groups', $g, $r)),
      self::route('DELETE', "$realm/groups/$id", fn($r, $g) => $this->delete('keycloak.groups', $g)),
      self::route('GET', "$realm/groups/$id/members", fn($r, $g) => self::json($this->members($g))),
      self::route('POST', "$realm/groups/$id/children", fn($r, $g) => $this->create('groups', $r, [
        'subGroups' => [],
        'attributes' => [],
        'parentId' => $g,
      ])),
      // Users.
      self::route('GET', "$realm/users", fn($r) => self::json($this->users($r))),
      self::route('POST', "$realm/users", fn($r) => $this->create('users', $r, ['enabled' => TRUE, 'groups' => []])),
      self::route('GET', "$realm/users/$id", fn($r, $u) => $this->read('keycloak.users', $u)),
      self::route('PUT', "$realm/users/$id", fn($r, $u) => $this->update('keycloak.users', $u, $r)),
      self::route('DELETE', "$realm/users/$id", fn($r, $u) => $this->delete('keycloak.users', $u)),
      self::route('GET', "$realm/users/$id/groups", fn($r, $u) => self::json($this->groupsOf($u))),
      self::route('PUT', "$realm/users/$id/groups/$id", fn($r, $u, $g) => $this->setMember($u, $g, TRUE)),
      self::route('DELETE', "$realm/users/$id/groups/$id", fn($r, $u, $g) => $this->setMember($u, $g, FALSE)),
      self::route('PUT', "$realm/users/$id/(?:reset-password|execute-actions-email|send-verify-email)", fn() => self::noContent()),
      self::route('GET', "$realm/users/$id/sessions", fn() => self::json([])),
      self::route('POST', "$realm/users/$id/logout", fn() => self::noContent()),
      // Clients.
      self::route('GET', "$realm/clients", fn($r) => self::json($this->search('clients', $r, ['clientId']))),
      self::route('POST', "$realm/clients", fn($r) => $this->create('clients', $r, [])),
      self::route('GET', "$realm/clients/$id", fn($r, $c) => $this->read('keycloak.clients', $c)),
      self::route('PUT', "$realm/clients/$id", fn($r, $c) => $this->update('keycloak.clients', $c, $r)),
      self::route('DELETE', "$realm/clients/$id", fn($r, $c) => $this->delete('keycloak.clients', $c)),
      self::route('GET', "$realm/clients/$id/client-secret", $secret),
      self::route('POST', "$realm/clients/$id/client-secret", $secret),
    ];
  }

  /**
   * Objects of a type, filtered by the query as Keycloak does.
   *
   * "search" matches a substring of the given fields; a field name as query
   * key (?name=, ?clientId=) matches its value exactly.
   */
  private function search(string $type, RequestInterface $request, array $fields): array {
    $query = self::query($request);
    $search = strtolower((string) ($query['search'] ?? ''));
    return array_values(array_filter($this->all('keycloak.' . $type), function (array $item) use ($query, $fields, $search): bool {
      foreach ($fields as $field) {
        $value = (string) ($item[$field] ?? '');
        if (isset($query[$field]) && $value !== (string) $query[$field]) {
          return FALSE;
        }
        if ($search !== '' && !str_contains(strtolower($value), $search)) {
          return FALSE;
        }
      }
      return TRUE;
    }));
  }

  /**
   * Creates an object: 201 with its URL in Location, as Keycloak does.
   */
  private function create(string $type, RequestInterface $request, array $defaults): ResponseInterface {
    $id = $this->uuid->generate();
    $this->store('keycloak.' . $type)->set($id, ['id' => $id] + self::body($request) + $defaults);
    return new Response(201, ['Location' => $request->getUri()->withQuery('') . '/' . $id]);
  }

  /**
   * Users by query; an unknown exact username is created.
   */
  private function users(RequestInterface $request): array {
    $users = $this->search('users', $request, ['username', 'email']);
    $username = self::query($request)['username'] ?? NULL;
    if ($users === [] && is_string($username) && $username !== '') {
      $user = [
        'id' => $this->uuid->generate(),
        'username' => $username,
        'email' => $username . '@example.invalid',
        'enabled' => TRUE,
        'groups' => [],
      ];
      $this->store('keycloak.users')->set($user['id'], $user);
      $users = [$user];
    }
    return $users;
  }

  /**
   * The groups of a user.
   */
  private function groupsOf(string $userId): array {
    $user = $this->store('keycloak.users')->get($userId) ?? [];
    return array_values($this->store('keycloak.groups')->getMultiple($user['groups'] ?? []));
  }

  /**
   * The members of a group.
   */
  private function members(string $groupId): array {
    return array_values(array_filter(
      $this->all('keycloak.users'),
      fn(array $user): bool => in_array($groupId, $user['groups'] ?? [], TRUE),
    ));
  }

  /**
   * Adds a user to a group or removes them.
   */
  private function setMember(string $userId, string $groupId, bool $member): ResponseInterface {
    $users = $this->store('keycloak.users');
    $user = $users->get($userId);
    if ($user === NULL) {
      return self::notFound('User not found');
    }
    $groups = array_diff($user['groups'] ?? [], [$groupId]);
    if ($member) {
      $groups[] = $groupId;
    }
    $user['groups'] = array_values($groups);
    $users->set($userId, $user);
    return self::noContent();
  }

}
