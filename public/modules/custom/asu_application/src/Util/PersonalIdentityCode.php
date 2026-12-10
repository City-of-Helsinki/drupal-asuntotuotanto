<?php

declare(strict_types=1);

namespace Drupal\asu_application\Util;

/**
 * Validates, splits and joins Finnish personal identity codes (HETU).
 */
final class PersonalIdentityCode {

  /**
   * Error code for a malformed code or an impossible date.
   */
  const ERROR_FORMAT = 'format';

  /**
   * Error code for a wrong check character.
   */
  const ERROR_CHECKSUM = 'checksum';

  /**
   * Check characters indexed by remainder of division by 31.
   */
  private const CHECK_CHARS = '0123456789ABCDEFHJKLMNPRSTUVWXY';

  /**
   * Century start years keyed by century marker.
   */
  private const CENTURIES = [
    '+' => 1800,
    '-' => 1900,
    'Y' => 1900,
    'X' => 1900,
    'W' => 1900,
    'V' => 1900,
    'U' => 1900,
    'A' => 2000,
    'B' => 2000,
    'C' => 2000,
    'D' => 2000,
    'E' => 2000,
    'F' => 2000,
  ];

  /**
   * Markers used for legacy tails stored without a marker, keyed by century.
   */
  private const DEFAULT_MARKERS = [
    1800 => '+',
    1900 => '-',
    2000 => 'A',
  ];

  /**
   * Validates a code.
   *
   * @param string $hetu
   *   The code; surrounding whitespace and case are ignored.
   *
   * @return string|null
   *   NULL when valid, otherwise self::ERROR_FORMAT or self::ERROR_CHECKSUM.
   */
  public static function validate(string $hetu): ?string {
    $parts = self::parse($hetu);
    // Individual numbers 000 and 001 are not issued.
    if ($parts === NULL || (int) $parts['number'] < 2) {
      return self::ERROR_FORMAT;
    }
    $expected = self::CHECK_CHARS[(int) ($parts['ddmmyy'] . $parts['number']) % 31];
    return $parts['check'] === $expected ? NULL : self::ERROR_CHECKSUM;
  }

  /**
   * Splits a valid code into storage values.
   *
   * @param string $hetu
   *   The code; surrounding whitespace and case are ignored.
   *
   * @return array
   *   Keys 'date_of_birth' (Y-m-d) and 'personal_id' (marker, number and
   *   check character).
   *
   * @throws \InvalidArgumentException
   *   When the code is invalid. The message never contains the code.
   */
  public static function split(string $hetu): array {
    if (self::validate($hetu) !== NULL) {
      throw new \InvalidArgumentException('Invalid personal identity code.');
    }
    $parts = self::parse($hetu);
    return [
      'date_of_birth' => sprintf('%04d-%s-%s', $parts['year'], $parts['month'], $parts['day']),
      'personal_id' => $parts['marker'] . $parts['number'] . $parts['check'],
    ];
  }

  /**
   * Joins storage values into a full code without verifying the checksum.
   *
   * @param string|null $dateOfBirth
   *   Date of birth as Y-m-d, optionally followed by an ISO time part.
   * @param string|null $personalId
   *   Marker and four characters, or a legacy four character tail.
   *
   * @return string|null
   *   The upper case code, or NULL when values are missing, malformed or the
   *   marker contradicts the year.
   */
  public static function join(?string $dateOfBirth, ?string $personalId): ?string {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:T|$)/', (string) $dateOfBirth, $m)
      || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
      return NULL;
    }
    $year = (int) $m[1];
    $century = $year - $year % 100;
    $tail = strtoupper((string) $personalId);

    if (strlen($tail) === 4) {
      $marker = self::DEFAULT_MARKERS[$century] ?? NULL;
    }
    elseif (strlen($tail) === 5) {
      $marker = $tail[0];
      $tail = substr($tail, 1);
      if ((self::CENTURIES[$marker] ?? NULL) !== $century) {
        return NULL;
      }
    }
    else {
      return NULL;
    }

    return $marker === NULL ? NULL : $m[3] . $m[2] . substr($m[1], 2) . $marker . $tail;
  }

  /**
   * Parses a code into its parts if the format and date are valid.
   *
   * @param string $hetu
   *   The code; surrounding whitespace and case are ignored.
   *
   * @return array|null
   *   Keys ddmmyy, day, month, year, marker, number, check; NULL if invalid.
   */
  private static function parse(string $hetu): ?array {
    if (!preg_match('/^(\d{2})(\d{2})(\d{2})([-+A-FU-Y])(\d{3})([0-9A-Z])$/u', strtoupper(trim($hetu)), $m)) {
      return NULL;
    }
    $year = self::CENTURIES[$m[4]] + (int) $m[3];
    if (!checkdate((int) $m[2], (int) $m[1], $year)) {
      return NULL;
    }
    return [
      'ddmmyy' => $m[1] . $m[2] . $m[3],
      'day' => $m[1],
      'month' => $m[2],
      'year' => $year,
      'marker' => $m[4],
      'number' => $m[5],
      'check' => $m[6],
    ];
  }

}
