<?php

declare(strict_types=1);

namespace Drupal\fake_soda_scs_manager\FakeService;

/**
 * WissKI instances: the health probe and any page answer 200.
 */
final class WisskiFake extends FakeServiceBase {

  /**
   * {@inheritdoc}
   */
  public function routes(): array {
    return [
      self::route('GET', '/health', fn() => self::json(['status' => 'ok'])),
      self::route('GET', '/.*', fn() => self::text('<html><body>WissKI (fake)</body></html>', 'text/html')),
    ];
  }

}
