<?php

declare(strict_types=1);

namespace Drupal\fake_soda_scs_manager\FakeService;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * WebProtégé: projects with revisions, settings and collaborators.
 */
final class WebprotegeFake extends FakeServiceBase {

  /**
   * {@inheritdoc}
   */
  public function routes(): array {
    $id = self::ID;
    $projects = '/data/projects';
    $page = fn() => self::text('<html><body>WebProtégé (fake)</body></html>', 'text/html');
    $ontology = fn() => self::text("Ontology(<https://example.invalid/fake-ontology>\n)\n", 'text/owl-functional');
    return [
      self::route('GET', '/?|/webprotege(?:/.*)?', $page),
      self::route('GET', $projects, fn() => self::json($this->all('webprotege.projects'))),
      self::route('POST', $projects, fn($r) => $this->createProject($r)),
      self::route('GET', "$projects/$id", fn($r, $p) => $this->read('webprotege.projects', $p)),
      self::route('PUT', "$projects/$id", fn($r, $p) => $this->update('webprotege.projects', $p, $r)),
      self::route('DELETE', "$projects/$id", fn($r, $p) => $this->deleteProject($p)),
      self::route('GET', "$projects/$id/revisions", fn($r, $p) => self::json($this->store('webprotege.revisions')->get($p, []))),
      self::route('POST', "$projects/$id/axioms", fn($r, $p) => $this->addRevision($p, $r)),
      self::route('GET', "$projects/$id/ontology", $ontology),
      self::route('GET', "$projects/$id/settings", fn($r, $p) => self::json($this->store('webprotege.settings')->get($p, [
        'projectId' => $p,
      ]))),
      self::route('POST', "$projects/$id/settings", fn($r, $p) => $this->saveSettings($p, $r)),
      self::route('*', "$projects/$id/collaborators/$id", fn() => self::noContent()),
      self::route('*', "/data/users/$id", fn() => self::noContent()),
    ];
  }

  /**
   * Creates a project: 201 with its id in the body and in Location.
   */
  private function createProject(RequestInterface $request): ResponseInterface {
    $id = $this->uuid->generate();
    $body = self::body($request);
    $this->store('webprotege.projects')->set($id, [
      '_id' => $id,
      'projectId' => $id,
      'displayName' => (string) ($body['displayName'] ?? $body['name'] ?? 'Fake project'),
      'description' => (string) ($body['description'] ?? ''),
    ]);
    return new Response(
      201,
      ['Content-Type' => 'application/json', 'Location' => $request->getUri()->withQuery('') . '/' . $id],
      json_encode(['projectId' => $id], JSON_THROW_ON_ERROR),
    );
  }

  /**
   * Deletes a project with its revisions and settings.
   */
  private function deleteProject(string $id): ResponseInterface {
    foreach (['projects', 'revisions', 'settings'] as $collection) {
      $this->store('webprotege.' . $collection)->delete($id);
    }
    return self::noContent();
  }

  /**
   * Adds a revision (an axioms upload) to a project.
   */
  private function addRevision(string $projectId, RequestInterface $request): ResponseInterface {
    if (!$this->store('webprotege.projects')->has($projectId)) {
      return self::notFound('Project not found');
    }
    $revisions = $this->store('webprotege.revisions')->get($projectId, []);
    $revisions[] = [
      'revisionNumber' => count($revisions) + 1,
      'userId' => 'fake',
      'timestamp' => time() * 1000,
      'summary' => (string) (self::query($request)['msg'] ?? ''),
    ];
    $this->store('webprotege.revisions')->set($projectId, $revisions);
    return self::json(['revisionNumber' => count($revisions)]);
  }

  /**
   * Stores the settings of a project.
   */
  private function saveSettings(string $projectId, RequestInterface $request): ResponseInterface {
    $this->store('webprotege.settings')->set($projectId, self::body($request) + ['projectId' => $projectId]);
    return self::noContent();
  }

}
