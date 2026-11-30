<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\Traits;

use Drupal\soda_scs_manager\Traits\RequestFailureLoggingTrait;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * A failed service request is described without its credentials.
 */
#[CoversClass(RequestFailureLoggingTrait::class)]
#[Group('soda_scs_manager')]
class RequestFailureLoggingTraitTest extends UnitTestCase {

  /**
   * A request as the Portainer stack update sends it.
   */
  private function stackRequest(): Request {
    return new Request(
      'PUT',
      'https://portainer.example.test/api/stacks/12?endpointId=1&token=query-secret',
      [
        'X-API-Key' => 'ptr_api_key_value',
        'Authorization' => 'Basic ' . base64_encode('admin:admin-password'),
        'Cookie' => 'session=cookie-value',
      ],
      '{"env":[{"name":"DB_PASSWORD","value":"db-secret"}]}',
    );
  }

  /**
   * The object under test.
   */
  private function describer(): object {
    return new class() {
      use RequestFailureLoggingTrait;

      /**
       * Exposes the description.
       */
      public function describe(\Throwable $exception): string {
        return $this->describeFailedRequest($exception);
      }

    };
  }

  /**
   * Headers, query string and request body never appear.
   */
  public function testDescriptionLeavesOutHeadersQueryAndRequestBody(): void {
    $exception = RequestException::create($this->stackRequest(), new Response(500, [], 'Internal error'));

    $description = $this->describer()->describe($exception);

    $this->assertSame('PUT https://portainer.example.test/api/stacks/12 failed: 500 Internal Server Error | body: Internal error', $description);
    $secrets = [
      'ptr_api_key_value',
      'admin-password',
      base64_encode('admin:admin-password'),
      'cookie-value',
      'query-secret',
      'db-secret',
    ];
    foreach ($secrets as $secret) {
      $this->assertStringNotContainsString($secret, $description);
    }
  }

  /**
   * Secret-looking values of a JSON response body are replaced.
   */
  public function testResponseBodySecretsAreRedacted(): void {
    $body = json_encode([
      'message' => 'Invalid stack',
      'apppassword' => 'nc-app-password',
      'access_token' => 'kc-token',
      'Env' => [
        ['name' => 'ADMIN_PASSWORD', 'value' => 'wisski-admin'],
        ['name' => 'SERVICE_NAME', 'value' => 'wisski-demo'],
      ],
      'details' => 'mysql -uroot -pinline-secret',
    ]);
    $exception = RequestException::create($this->stackRequest(), new Response(400, [], (string) $body));

    $description = $this->describer()->describe($exception);

    foreach (['nc-app-password', 'kc-token', 'wisski-admin', 'inline-secret'] as $secret) {
      $this->assertStringNotContainsString($secret, $description);
    }
    $this->assertStringContainsString('Invalid stack', $description);
    $this->assertStringContainsString('wisski-demo', $description, 'Values that are no secret stay readable.');
  }

  /**
   * A long response body is cut.
   */
  public function testLongResponseBodyIsCut(): void {
    $exception = RequestException::create($this->stackRequest(), new Response(502, [], str_repeat('x', 2000)));

    $description = $this->describer()->describe($exception);

    $this->assertLessThan(700, mb_strlen($description));
    $this->assertStringEndsWith('…', $description);
  }

  /**
   * A connection error keeps its cURL text but not the URL with its query.
   */
  public function testConnectionErrorKeepsCurlTextWithoutUrl(): void {
    $request = $this->stackRequest();
    $exception = new ConnectException(
      'cURL error 60: SSL certificate problem: self-signed certificate (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for ' . $request->getUri(),
      $request,
    );

    $description = $this->describer()->describe($exception);

    $this->assertStringStartsWith('PUT https://portainer.example.test/api/stacks/12 failed: cURL error 60: SSL certificate problem', $description);
    $this->assertStringNotContainsString('query-secret', $description);
  }

  /**
   * Other exceptions keep their class and a sanitized message.
   */
  public function testOtherExceptionIsSanitized(): void {
    $description = $this->describer()->describe(new \RuntimeException('Command failed: mysql -uroot -pinline-secret'));

    $this->assertStringStartsWith('RuntimeException: Command failed', $description);
    $this->assertStringNotContainsString('inline-secret', $description);
  }

}
