<?php

declare(strict_types=1);

namespace Drupal\asu_api\Helper;

use GuzzleHttp\Exception\RequestException;

/**
 * Log-safe exception descriptions.
 *
 * Backend messages and response bodies may echo applicant data such as the
 * personal identity code, so they are never included verbatim.
 */
final class ExceptionHelper {

  /**
   * Describes an exception by class, code and HTTP status, never its message.
   *
   * @param \Throwable $e
   *   The exception.
   *
   * @return string
   *   E.g. "GuzzleHttp\Exception\ClientException (code 400), HTTP status 400".
   */
  public static function describe(\Throwable $e): string {
    $description = sprintf('%s (code %s)', get_class($e), $e->getCode());
    if ($e instanceof RequestException && $e->getResponse()) {
      $description .= sprintf(', HTTP status %s', $e->getResponse()->getStatusCode());
    }
    return $description;
  }

  /**
   * Lists the field paths of a JSON error response, without their values.
   *
   * @param \GuzzleHttp\Exception\RequestException $e
   *   The exception.
   *
   * @return string
   *   Comma separated dotted keys, e.g. "applicant.ssn_suffix"; '' if none.
   */
  public static function errorFields(RequestException $e): string {
    $body = $e->getResponse()?->getBody();
    if ($body === NULL) {
      return '';
    }
    $data = json_decode((string) $body, TRUE);
    // Later readers use getContents(), which starts at the current position.
    if ($body->isSeekable()) {
      $body->rewind();
    }
    return is_array($data) ? implode(', ', self::keyPaths($data)) : '';
  }

  /**
   * Collects dotted paths to the leaf lists or values of an error array.
   *
   * @param array $data
   *   Decoded error response.
   * @param string $prefix
   *   Path of $data.
   *
   * @return string[]
   *   Dotted key paths; list indexes are skipped.
   */
  private static function keyPaths(array $data, string $prefix = ''): array {
    $paths = [];
    foreach ($data as $key => $value) {
      $path = is_int($key) ? $prefix : ltrim($prefix . '.' . $key, '.');
      if (is_array($value) && !array_is_list($value)) {
        $paths = array_merge($paths, self::keyPaths($value, $path));
      }
      elseif ($path !== '') {
        $paths[] = $path;
      }
    }
    return array_values(array_unique($paths));
  }

}
