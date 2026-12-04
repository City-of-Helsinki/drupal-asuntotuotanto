<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_content\Kernel;

use Drupal\asu_content\Entity\Project;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\node\Entity\Node;

/**
 * Frozen clock and projects positioned relative to it.
 */
trait ApplicationPeriodTestTrait {

  use ProjectApartmentContentModelTrait;

  /**
   * The initial frozen timestamp.
   */
  protected int $now;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('datetime.time', ApplicationPeriodTestClock::class);
  }

  /**
   * Freezes the clock at 12:00 UTC of the current day in Helsinki.
   *
   * Offsets below nine hours stay on that day in both time zones, summer time
   * included, whatever the real time of day is. Called before parent::setUp().
   */
  protected function freezeClock(): void {
    $today = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Helsinki')))->format('Y-m-d');
    $this->now = strtotime($today . ' 12:00:00 UTC');
    $this->moveClock(0);
  }

  /**
   * Moves the clock to an offset from the initial time.
   *
   * @param int $offset
   *   Seconds from the initial time.
   */
  protected function moveClock(int $offset): void {
    ApplicationPeriodTestClock::$now = $this->now + $offset;
  }

  /**
   * Installs the content model used by application period tests.
   *
   * The site time zone is Europe/Helsinki, stored values are UTC.
   */
  protected function installApplicationPeriodModel(): void {
    $this->installProjectApartmentContentModel([
      'apartment_for_sale',
      'open_for_applications',
      'free_for_reservations',
      'reserved',
      'reserved_haso',
    ]);
    $this->ensureProjectStateOfSale(['upcoming', 'for_sale', 'processing']);
    $this->config('system.date')->set('timezone.default', 'Europe/Helsinki')->save();
  }

  /**
   * Creates a project with apartments and a period relative to the clock.
   *
   * @param int|null $start
   *   Start offset in seconds, NULL for no start time.
   * @param int|null $end
   *   End offset in seconds, NULL for no end time.
   * @param string $state
   *   Project state of sale.
   * @param array $values
   *   Extra project field values.
   * @param string $ownership
   *   Ownership type term name.
   * @param int $apartments
   *   Number of apartments.
   *
   * @return \Drupal\asu_content\Entity\Project
   *   The saved project.
   */
  protected function createPeriodProject(
    ?int $start,
    ?int $end,
    string $state = 'for_sale',
    array $values = [],
    string $ownership = 'haso',
    int $apartments = 1,
  ): Project {
    $references = [];
    for ($i = 1; $i <= $apartments; $i++) {
      $apartment = Node::create([
        'type' => 'apartment',
        'title' => "A$i",
        'status' => 1,
        'field_apartment_number' => "A$i",
        'field_apartment_state_of_sale' => 'apartment_for_sale',
      ]);
      $apartment->save();
      $references[] = ['target_id' => $apartment->id()];
    }

    return $this->createProject(
      $this->createOwnershipTerm($ownership),
      $this->storageTime($start),
      $this->storageTime($end),
      FALSE,
      $values + [
        'field_state_of_sale' => $state,
        'field_apartments' => $references,
      ],
    );
  }

  /**
   * Formats an offset as a stored UTC datetime value.
   *
   * @param int|null $offset
   *   Seconds from the initial time, NULL for an empty value.
   *
   * @return string
   *   The stored value.
   */
  private function storageTime(?int $offset): string {
    return $offset === NULL ? '' : gmdate('Y-m-d\TH:i:s', $this->now + $offset);
  }

}
