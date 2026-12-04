<?php

declare(strict_types=1);

namespace Drupal\fake_soda_scs_manager\HttpClientMiddleware;

use GuzzleHttp\Promise\Create;
use Psr\Http\Message\RequestInterface;

/**
 * Guzzle middleware that answers every request with a fake response.
 *
 * It never calls the next handler, so no request of the site leaves the
 * container: a known service route gets canned data, anything else a 503.
 */
final class FakeServicesMiddleware {

  public function __construct(
    private readonly FakeServiceResponder $responder,
  ) {}

  /**
   * Returns the middleware callable for the handler stack.
   */
  public function __invoke(): callable {
    return function (callable $handler): callable {
      return function (RequestInterface $request, array $options) {
        return Create::promiseFor($this->responder->respond($request));
      };
    };
  }

}
