<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_application\Unit;

use Drupal\asu_application\Util\PersonalIdentityCode;
use Drupal\Tests\UnitTestCase;

/**
 * Tests HETU validation, splitting to storage and joining from storage.
 *
 * Storage format: date_of_birth "Y-m-d" + personal_id = century marker and
 * the last four characters (e.g. "-1265"), as saved by ApplicationForm.
 *
 * @group asu_application
 *
 * @coversDefaultClass \Drupal\asu_application\Util\PersonalIdentityCode
 */
final class PersonalIdentityCodeTest extends UnitTestCase {

  /**
   * Valid codes, including every century marker family.
   *
   * @return array
   *   Cases keyed by description: [hetu].
   */
  public static function validProvider(): array {
    return [
      '1900s hyphen' => ['010180-1265'],
      '1800s plus' => ['010180+1232'],
      '2000s A' => ['030405A140Y'],
      '1900s 2023 marker Y' => ['010100Y123D'],
      '2000s 2023 marker B' => ['010105B2316'],
      'error message example' => ['110492-919P'],
      'leap day 2000' => ['290200A1239'],
      'last day of year' => ['311299-1236'],
      'lowest individual number 002' => ['010180-0025'],
      'lower case check character' => ['150292-118u'],
      'surrounding whitespace' => ['  010180-1265 '],
    ];
  }

  /**
   * Invalid codes and the expected error code.
   *
   * @return array
   *   Cases keyed by description: [hetu, error].
   */
  public static function invalidProvider(): array {
    return [
      'empty' => ['', PersonalIdentityCode::ERROR_FORMAT],
      'no century marker' => ['0101801265', PersonalIdentityCode::ERROR_FORMAT],
      'only the tail' => ['-1265', PersonalIdentityCode::ERROR_FORMAT],
      'unknown century marker' => ['010180G1265', PersonalIdentityCode::ERROR_FORMAT],
      'too short' => ['010180-126', PersonalIdentityCode::ERROR_FORMAT],
      'too long' => ['010180-12650', PersonalIdentityCode::ERROR_FORMAT],
      'inner whitespace' => ['010180 -1265', PersonalIdentityCode::ERROR_FORMAT],
      'letters in date' => ['O1O18O-1265', PersonalIdentityCode::ERROR_FORMAT],
      'day 32' => ['320180-1265', PersonalIdentityCode::ERROR_FORMAT],
      'month 13' => ['011380-126U', PersonalIdentityCode::ERROR_FORMAT],
      'february 31' => ['310280-126A', PersonalIdentityCode::ERROR_FORMAT],
      'leap day 1900' => ['290200-1239', PersonalIdentityCode::ERROR_FORMAT],
      'leap day 2001' => ['290201A123J', PersonalIdentityCode::ERROR_FORMAT],
      'individual number 000' => ['010180-0003', PersonalIdentityCode::ERROR_FORMAT],
      'individual number 001' => ['010180-0014', PersonalIdentityCode::ERROR_FORMAT],
      'wrong check digit' => ['010180-1266', PersonalIdentityCode::ERROR_CHECKSUM],
      'wrong check letter' => ['131052-308U', PersonalIdentityCode::ERROR_CHECKSUM],
    ];
  }

  /**
   * Valid codes produce no error.
   *
   * @dataProvider validProvider
   * @covers ::validate
   */
  public function testValidateAcceptsValidCodes(string $hetu): void {
    $this->assertNull(PersonalIdentityCode::validate($hetu));
  }

  /**
   * Invalid codes report whether the format or the check character is wrong.
   *
   * @dataProvider invalidProvider
   * @covers ::validate
   */
  public function testValidateRejectsInvalidCodes(string $hetu, string $error): void {
    $this->assertSame($error, PersonalIdentityCode::validate($hetu));
  }

  /**
   * A valid code is split into the existing storage fields.
   *
   * @dataProvider splitProvider
   * @covers ::split
   */
  public function testSplitReturnsStorageValues(string $hetu, string $dateOfBirth, string $personalId): void {
    $this->assertSame(
      ['date_of_birth' => $dateOfBirth, 'personal_id' => $personalId],
      PersonalIdentityCode::split($hetu)
    );
  }

  /**
   * Split cases.
   *
   * @return array
   *   Cases keyed by description: [hetu, date_of_birth, personal_id].
   */
  public static function splitProvider(): array {
    return [
      '1900s' => ['010180-1265', '1980-01-01', '-1265'],
      '1800s' => ['010180+1232', '1880-01-01', '+1232'],
      '2000s' => ['030405A140Y', '2005-04-03', 'A140Y'],
      '2023 marker keeps the marker' => ['010100Y123D', '1900-01-01', 'Y123D'],
      'normalized to upper case' => ['150292-118u', '1992-02-15', '-118U'],
      'trimmed' => [' 010105B2316 ', '2005-01-01', 'B2316'],
    ];
  }

  /**
   * Splitting an invalid code fails without echoing the code.
   *
   * The message may end up in logs, so it must not contain the HETU.
   *
   * @dataProvider invalidProvider
   * @covers ::split
   */
  public function testSplitRejectsInvalidCodeWithoutLeakingIt(string $hetu): void {
    try {
      PersonalIdentityCode::split($hetu);
      $this->fail('Invalid HETU was split.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertNotSame('', $e->getMessage());
      $trimmed = trim($hetu);
      if ($trimmed !== '') {
        $this->assertStringNotContainsString($trimmed, $e->getMessage());
        $this->assertStringNotContainsString(substr($trimmed, -4), $e->getMessage());
      }
    }
  }

  /**
   * Stored values are joined back into the full code.
   *
   * @dataProvider joinProvider
   * @covers ::join
   */
  public function testJoinBuildsFullCode(?string $dateOfBirth, ?string $personalId, ?string $expected): void {
    $this->assertSame($expected, PersonalIdentityCode::join($dateOfBirth, $personalId));
  }

  /**
   * Join cases, including legacy four character tails.
   *
   * @return array
   *   Cases keyed by description: [date_of_birth, personal_id, expected].
   */
  public static function joinProvider(): array {
    return [
      'stored marker and tail' => ['1980-01-01', '-1265', '010180-1265'],
      'stored 2000s marker' => ['2005-04-03', 'A140Y', '030405A140Y'],
      'stored 2023 marker' => ['1900-01-01', 'Y123D', '010100Y123D'],
      'stored 1800s marker' => ['1880-01-01', '+1232', '010180+1232'],
      'legacy tail, 1900s' => ['1980-01-01', '1265', '010180-1265'],
      'legacy tail, 2000s' => ['2005-04-03', '140Y', '030405A140Y'],
      'lower case stored tail' => ['2005-04-03', 'a140y', '030405A140Y'],
      'ISO datetime date of birth' => ['1980-01-01T00:00:00', '-1265', '010180-1265'],
      'marker contradicts date' => ['1980-01-01', 'A1265', NULL],
      'missing date of birth' => [NULL, '-1265', NULL],
      'missing personal id' => ['1980-01-01', NULL, NULL],
      'empty values' => ['', '', NULL],
      'malformed date of birth' => ['not-a-date', '-1265', NULL],
      'malformed tail' => ['1980-01-01', '-12', NULL],
    ];
  }

  /**
   * Splitting and joining are inverse operations.
   *
   * @dataProvider validProvider
   * @covers ::split
   * @covers ::join
   */
  public function testSplitThenJoinRoundTrips(string $hetu): void {
    $stored = PersonalIdentityCode::split($hetu);
    $this->assertSame(
      strtoupper(trim($hetu)),
      PersonalIdentityCode::join($stored['date_of_birth'], $stored['personal_id'])
    );
  }

}
