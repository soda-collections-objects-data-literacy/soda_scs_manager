<?php

declare(strict_types=1);

namespace Drupal\Tests\soda_scs_manager\Unit\Helpers;

use Drupal\Component\Datetime\Time;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\soda_scs_manager\Helpers\SodaScsServiceHelpers;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;

/**
 * Issue 3643146: an unclear WebProtégé answer keeps SSO and is logged.
 */
#[CoversMethod(SodaScsServiceHelpers::class, 'isWebprotegeSsoOff')]
#[Group('soda_scs_manager')]
class SodaScsServiceHelpersWebprotegeSsoTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The mocked logger.
   */
  private ObjectProphecy $logger;

  /**
   * A 404 turns SSO off without a log entry.
   */
  public function testMissingLoginEndpointIsOff(): void {
    $this->logger = $this->prophesize(LoggerInterface::class);
    $this->logger->notice(Argument::cetera())->shouldNotBeCalled();

    $this->assertTrue($this->isSsoOff(new Response(404)));
  }

  /**
   * An unclear answer keeps SSO and logs the reason.
   */
  public function testUnclearAnswerKeepsSsoAndLogsTheReason(): void {
    $this->logger = $this->prophesize(LoggerInterface::class);
    $this->logger->notice(Argument::containingString('Could not tell whether WebProtégé'), Argument::withEntry('@reason', 'it answered HTTP 503'))
      ->shouldBeCalledOnce();

    $this->assertFalse($this->isSsoOff(new Response(503)));
  }

  /**
   * Calls isWebprotegeSsoOff() on helpers that answer with the response.
   */
  private function isSsoOff(Response $answer): bool {
    $loggerFactory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $loggerFactory->get('soda_scs_manager')->willReturn($this->logger->reveal());

    $helpers = (new \ReflectionClass(SodaScsServiceHelpers::class))->newInstanceWithoutConstructor();
    $properties = [
      'cache' => new MemoryBackend(new Time()),
      'httpClient' => new Client(['handler' => HandlerStack::create(new MockHandler([$answer]))]),
      'loggerFactory' => $loggerFactory->reveal(),
    ];
    foreach ($properties as $name => $value) {
      (new \ReflectionProperty(SodaScsServiceHelpers::class, $name))->setValue($helpers, $value);
    }
    return (new \ReflectionMethod($helpers, 'isWebprotegeSsoOff'))->invoke($helpers, 'http://webprotege:8080');
  }

}
