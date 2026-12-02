<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\EventSubscriber;

use Drupal\soda_scs_manager\EventSubscriber\AnonymousManagerLoginRedirectSubscriber;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which requests of anonymous visitors go to the login page.
 *
 * Issue 3643140: the front page is the dashboard; anonymous visitors got
 * "Access denied" without a login link.
 */
#[CoversMethod(AnonymousManagerLoginRedirectSubscriber::class, 'isManagerPageView')]
#[Group('soda_scs_manager')]
class AnonymousManagerLoginRedirectSubscriberTest extends UnitTestCase {

  /**
   * Browser page views of the manager redirect; scripts keep their 403.
   */
  #[DataProvider('provideRequests')]
  public function testOnlyBrowserViewsOfManagerPagesRedirect(string $path, string $method, array $headers, bool $expected): void {
    $request = Request::create($path, $method);
    foreach ($headers as $name => $value) {
      $request->headers->set($name, $value);
    }

    $this->assertSame($expected, AnonymousManagerLoginRedirectSubscriber::isManagerPageView($request));
  }

  /**
   * Requests and whether they are manager page views.
   *
   * @return array<string, array{0: string, 1: string, 2: array<string, string>, 3: bool}>
   *   The cases.
   */
  public static function provideRequests(): array {
    $html = ['Accept' => 'text/html,application/xhtml+xml'];
    return [
      'front page' => ['/', 'GET', $html, TRUE],
      'dashboard' => ['/soda-scs-manager/dashboard', 'GET', $html, TRUE],
      'project page' => ['/soda-scs-manager/project/1', 'GET', $html, TRUE],
      'other site page' => ['/node/1', 'GET', $html, FALSE],
      'similar prefix' => ['/soda-scs-manager-docs', 'GET', $html, FALSE],
      'form post' => ['/soda-scs-manager/dashboard', 'POST', $html, FALSE],
      'script without html' => ['/soda-scs-manager/dashboard', 'GET', ['Accept' => 'application/json'], FALSE],
      'xhr' => ['/soda-scs-manager/dashboard', 'GET', $html + ['X-Requested-With' => 'XMLHttpRequest'], FALSE],
    ];
  }

}
