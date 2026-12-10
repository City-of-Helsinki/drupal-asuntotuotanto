<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_api\Unit;

use Drupal\asu_api\Helper\ExceptionHelper;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/**
 * Tests log-safe exception descriptions.
 *
 * @group asu_api
 *
 * @coversDefaultClass \Drupal\asu_api\Helper\ExceptionHelper
 */
final class ExceptionHelperTest extends UnitTestCase {

  private const HETU = '010180-1265';

  /**
   * Builds a client exception whose body echoes a HETU.
   *
   * @param string $body
   *   Response body.
   *
   * @return \GuzzleHttp\Exception\ClientException
   *   Exception with a 400 response.
   */
  private function clientException(string $body): ClientException {
    return new ClientException(
      'Client error: ' . $body,
      new Request('POST', 'http://backend.example/v1/applications/'),
      new Response(400, [], $body)
    );
  }

  /**
   * Describe returns class, code and status, never the message.
   *
   * @covers ::describe
   */
  public function testDescribeOmitsMessage(): void {
    $e = $this->clientException('{"ssn_suffix":["' . self::HETU . '"]}');
    $this->assertSame(
      'GuzzleHttp\Exception\ClientException (code 400), HTTP status 400',
      ExceptionHelper::describe($e)
    );
    $this->assertSame(
      'RuntimeException (code 3)',
      ExceptionHelper::describe(new \RuntimeException(self::HETU, 3))
    );
  }

  /**
   * Error fields lists nested keys, no values, and leaves the body readable.
   *
   * @covers ::errorFields
   */
  public function testErrorFieldsListsKeysOnly(): void {
    $body = json_encode([
      'applicant' => ['ssn_suffix' => ['Invalid ' . self::HETU], 'date_of_birth' => ['Bad']],
      'apartments' => [['id' => ['Unknown']]],
      'non_field_errors' => ['Nope ' . self::HETU],
    ]);
    $e = $this->clientException($body);

    $this->assertSame(
      'applicant.ssn_suffix, applicant.date_of_birth, apartments, non_field_errors',
      ExceptionHelper::errorFields($e)
    );
    // RequestHelper::parseErrorCode() reads the body afterwards.
    $this->assertSame($body, $e->getResponse()->getBody()->getContents());
  }

  /**
   * Non-JSON and list bodies yield no fields.
   *
   * @covers ::errorFields
   */
  public function testErrorFieldsWithoutObjectBody(): void {
    $this->assertSame('', ExceptionHelper::errorFields($this->clientException('<html>' . self::HETU)));
    $this->assertSame('', ExceptionHelper::errorFields($this->clientException('["' . self::HETU . '"]')));
  }

}
