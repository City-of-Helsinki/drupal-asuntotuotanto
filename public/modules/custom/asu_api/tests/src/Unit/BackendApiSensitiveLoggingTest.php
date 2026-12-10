<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_api\Unit;

use Drupal\asu_api\Api\BackendApi\BackendApi;
use Drupal\asu_api\Api\Request;
use Drupal\asu_api\Api\Response;
use Drupal\Core\TempStore\PrivateTempStore;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;

/**
 * Tests that Backend API error logging never contains a HETU.
 *
 * Django validation errors may echo submitted applicant values
 * (date_of_birth, ssn_suffix). Guzzle copies the start of the response body
 * into the exception message, which BackendApi logs.
 *
 * @group asu_api
 *
 * @coversDefaultClass \Drupal\asu_api\Api\BackendApi\BackendApi
 */
final class BackendApiSensitiveLoggingTest extends UnitTestCase {

  private const HETU = '010180-1265';
  private const SSN_SUFFIX = '-1265';

  /**
   * Error responses that echo the applicant's HETU parts.
   *
   * @return array
   *   Cases keyed by description: [status, body].
   */
  public static function errorResponseProvider(): array {
    $echo = json_encode([
      'applicant' => [
        'ssn_suffix' => ['Invalid ssn_suffix ' . self::SSN_SUFFIX . ' for ' . self::HETU],
      ],
    ]);
    return [
      '400 validation error' => [400, $echo],
      '500 server error' => [500, $echo],
    ];
  }

  /**
   * Logged messages and context do not contain the HETU or its suffix.
   *
   * @dataProvider errorResponseProvider
   * @covers ::send
   */
  public function testErrorLogDoesNotContainHetu(int $status, string $body): void {
    $logger = new class() extends AbstractLogger {

      /**
       * Collected log records.
       *
       * @var array
       */
      public array $records = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, $message, array $context = []): void {
        $this->records[] = (string) $message . ' ' . print_r(array_map(
          static fn($value) => $value instanceof \Throwable ? $value->getMessage() : $value,
          $context
        ), TRUE);
      }

    };

    $api = new BackendApi(
      $this->clientReturning(new GuzzleResponse($status, ['Content-Type' => 'application/json'], $body)),
      $logger,
      $this->tempStoreFactory()
    );

    try {
      $api->send($this->unauthenticatedRequest());
    }
    catch (\Exception $e) {
      // The error itself is expected; only logging is under test.
    }

    $this->assertNotEmpty($logger->records, 'The error is still logged.');
    foreach ($logger->records as $record) {
      $this->assertStringNotContainsString(self::HETU, $record);
      $this->assertStringNotContainsString(self::SSN_SUFFIX, $record);
    }
  }

  /**
   * Build a Guzzle client whose only response is the given one.
   *
   * @param \Psr\Http\Message\ResponseInterface $response
   *   Response to return.
   *
   * @return \GuzzleHttp\Client
   *   Client with base_url config as used by BackendApi.
   */
  private function clientReturning(ResponseInterface $response): Client {
    return new Client([
      'handler' => HandlerStack::create(new MockHandler([$response])),
      'base_url' => 'http://backend.example',
    ]);
  }

  /**
   * Temp store factory mock for the BackendApi constructor.
   *
   * @return \Drupal\Core\TempStore\PrivateTempStoreFactory
   *   Factory returning a private temp store mock.
   */
  private function tempStoreFactory(): PrivateTempStoreFactory {
    $factory = $this->createMock(PrivateTempStoreFactory::class);
    $factory->method('get')->willReturn($this->createMock(PrivateTempStore::class));
    return $factory;
  }

  /**
   * Request that needs no authentication and posts applicant data.
   *
   * @return \Drupal\asu_api\Api\Request
   *   Request stub.
   */
  private function unauthenticatedRequest(): Request {
    return new class() extends Request {
      protected const METHOD = 'POST';
      protected const PATH = '/v1/applications/';

      /**
       * {@inheritdoc}
       */
      public function toArray(): array {
        return ['applicant' => ['date_of_birth' => '1980-01-01', 'ssn_suffix' => '-1265']];
      }

      /**
       * {@inheritdoc}
       */
      public static function getResponse(ResponseInterface $response): Response {
        throw new \LogicException('Not reached in error cases.');
      }

    };
  }

}
