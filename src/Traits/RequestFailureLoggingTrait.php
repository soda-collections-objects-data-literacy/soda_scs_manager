<?php

declare(strict_types=1);

namespace Drupal\soda_scs_manager\Traits;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\RequestInterface;

/**
 * Describes a failed service request without its credentials.
 *
 * The request actions log failures and return the text as 'error', which
 * callers log again or show. Headers (Authorization, X-API-Key, cookies) and
 * request bodies (stack environments, passwords) never go into it; a response
 * body only with secret-looking values replaced and cut to a short length.
 */
trait RequestFailureLoggingTrait {

  use SecureLoggingTrait;

  /**
   * Response body characters kept in the description.
   */
  protected static int $responseBodyLogLength = 500;

  /**
   * Keys whose values are replaced in a JSON response body.
   */
  protected static string $secretKeyPattern = '/pass|pwd|secret|token|key|auth|cookie|credential|session/i';

  /**
   * One line that says which request failed and how, safe to log.
   *
   * @param \Throwable $exception
   *   The exception the HTTP client threw.
   *
   * @return string
   *   E.g. "POST https://portainer/api/stacks failed: 500 Internal Server
   *   Error | body: {…}".
   */
  protected function describeFailedRequest(\Throwable $exception): string {
    if (!$exception instanceof RequestException && !$exception instanceof ConnectException) {
      return get_class($exception) . ': ' . $this->truncateForLog($this->sanitizeForLogging($exception->getMessage()));
    }

    $summary = $this->describeRequest($exception->getRequest()) . ' failed: ';
    if ($exception instanceof ConnectException || !$exception->hasResponse()) {
      return $summary . $this->describeTransportError($exception->getMessage());
    }

    $response = $exception->getResponse();
    $summary .= trim($response->getStatusCode() . ' ' . $response->getReasonPhrase());
    $body = $this->redactResponseBody((string) $response->getBody());
    return $body === '' ? $summary : $summary . ' | body: ' . $body;
  }

  /**
   * The cURL error of a request that got no response, without its URL.
   *
   * Guzzle ends the message with " for <URL>"; the URL (with its query) is
   * already in the summary without the query. The cURL text stays: callers
   * recognize TLS failures by it.
   */
  protected function describeTransportError(string $message): string {
    $message = (string) preg_replace('/ for \S+$/', '', trim($message));
    return $message === '' ? 'no response' : $this->truncateForLog($this->sanitizeForLogging($message));
  }

  /**
   * Method and URL without query string, user info or headers.
   */
  protected function describeRequest(RequestInterface $request): string {
    $uri = $request->getUri()->withQuery('')->withFragment('')->withUserInfo('');
    return $request->getMethod() . ' ' . $uri;
  }

  /**
   * A response body with secret-looking values replaced, cut to length.
   *
   * JSON: values under secret-looking keys, and "value" next to a
   * secret-looking "name" (stack environments), become [REDACTED]. Other
   * text goes through sanitizeForLogging().
   */
  protected function redactResponseBody(string $body): string {
    $body = trim($body);
    if ($body === '') {
      return '';
    }
    $decoded = json_decode($body, TRUE);
    $redacted = is_array($decoded)
      ? (string) json_encode($this->redactSecretValues($decoded), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
      : $this->sanitizeForLogging($body);
    return $this->truncateForLog($redacted);
  }

  /**
   * Replaces secret-looking values in decoded JSON, recursively.
   *
   * @param array<mixed> $data
   *   Decoded JSON.
   *
   * @return array<mixed>
   *   The same structure with secrets replaced.
   */
  protected function redactSecretValues(array $data): array {
    $namedSecret = isset($data['name'], $data['value'])
      && is_string($data['name'])
      && preg_match(static::$secretKeyPattern, $data['name']);
    foreach ($data as $key => $value) {
      if (($namedSecret && $key === 'value') || (is_string($key) && preg_match(static::$secretKeyPattern, $key))) {
        $data[$key] = '[REDACTED]';
      }
      elseif (is_array($value)) {
        $data[$key] = $this->redactSecretValues($value);
      }
      elseif (is_string($value)) {
        $data[$key] = $this->sanitizeForLogging($value);
      }
    }
    return $data;
  }

  /**
   * Cuts a text to the response body log length.
   */
  protected function truncateForLog(string $text): string {
    return mb_strlen($text) > static::$responseBodyLogLength
      ? mb_substr($text, 0, static::$responseBodyLogLength) . '…'
      : $text;
  }

}
