<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_content\Kernel;

use Drupal\Component\Datetime\Time;

/**
 * Time service with a settable, frozen request and current time.
 */
final class ApplicationPeriodTestClock extends Time {

  /**
   * The frozen timestamp, static so that it survives container rebuilds.
   */
  public static int $now = 0;

  /**
   * {@inheritdoc}
   */
  public function getRequestTime(): int {
    return self::$now;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestMicroTime(): float {
    return (float) self::$now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime(): int {
    return self::$now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime(): float {
    return (float) self::$now;
  }

}
