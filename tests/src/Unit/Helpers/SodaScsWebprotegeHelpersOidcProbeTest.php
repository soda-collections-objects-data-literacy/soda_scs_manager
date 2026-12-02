<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\Helpers;

use Drupal\soda_scs_manager\Helpers\SodaScsWebprotegeHelpers;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Whether WebProtégé has its OIDC login enabled.
 *
 * Issue 3643146: without OIDC the login endpoint is a 404, and the service
 * link must not send users there.
 */
#[CoversMethod(SodaScsWebprotegeHelpers::class, 'probeOidcLogin')]
#[Group('soda_scs_manager')]
class SodaScsWebprotegeHelpersOidcProbeTest extends UnitTestCase {

  /**
   * The answer decides between enabled, disabled and unknown.
   */
  #[DataProvider('provideAnswers')]
  public function testAnswerDecidesSsoState(Response|\Throwable $answer, ?bool $expected, string $expectedReason): void {
    $client = new Client(['handler' => HandlerStack::create(new MockHandler([$answer]))]);

    $probe = SodaScsWebprotegeHelpers::probeOidcLogin($client, 'http://webprotege:8080');

    $this->assertSame($expected, $probe['enabled']);
    $this->assertSame($expectedReason, $probe['reason']);
  }

  /**
   * Answers of WebProtégé and the expected result.
   *
   * @return array<string, array{0: \GuzzleHttp\Psr7\Response|\Throwable, 1: bool|null, 2: string}>
   *   The cases.
   */
  public static function provideAnswers(): array {
    return [
      'redirect to Keycloak' => [new Response(302, ['Location' => 'https://auth.test/']), TRUE, ''],
      'see other' => [new Response(303), TRUE, ''],
      'no OIDC servlet' => [new Response(404), FALSE, ''],
      'server error' => [new Response(503), NULL, 'it answered HTTP 503'],
      'plain page' => [new Response(200), NULL, 'it answered HTTP 200'],
      'not reachable' => [
        new ConnectException('refused', new Request('GET', 'http://webprotege:8080')),
        NULL,
        'the request failed: refused',
      ],
    ];
  }

  /**
   * The probe asks the login path and does not follow the redirect.
   */
  public function testProbeAsksLoginPathWithoutFollowingRedirect(): void {
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(302, ['Location' => 'https://auth.test/'])]));
    $stack->push(Middleware::history($history));

    SodaScsWebprotegeHelpers::probeOidcLogin(new Client(['handler' => $stack]), 'webprotege.test/');

    $this->assertCount(1, $history);
    $this->assertSame('https://webprotege.test/webprotege/oidc/login', (string) $history[0]['request']->getUri());
    $this->assertFalse($history[0]['options']['allow_redirects']);
  }

  /**
   * No URL, no request.
   */
  public function testEmptyBaseUrlIsUnknown(): void {
    $probe = SodaScsWebprotegeHelpers::probeOidcLogin(new Client(['handler' => HandlerStack::create(new MockHandler([]))]), '');

    $this->assertNull($probe['enabled']);
    $this->assertSame('no WebProtégé URL is configured', $probe['reason']);
  }

}
