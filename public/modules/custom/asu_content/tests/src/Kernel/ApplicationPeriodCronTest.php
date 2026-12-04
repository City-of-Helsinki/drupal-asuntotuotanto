<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_content\Kernel;

use Drupal\asu_content\Entity\Project;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\NodeInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests state changes at application period boundaries.
 *
 * @group asu_content
 */
final class ApplicationPeriodCronTest extends KernelTestBase {

  use ApplicationPeriodTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'taxonomy',
    'datetime',
    'config_terms',
    'computed_field_plugin',
    'asu_content',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $this->freezeClock();
    parent::setUp();
    $this->installApplicationPeriodModel();
    $this->createApplicationTables();
  }

  /**
   * Cron sets the state matching the period, and a second run keeps it.
   *
   * @dataProvider cronProvider
   */
  public function testCronState(string $state, int $start, int $end, bool $published, string $expected, string $expectedApartment): void {
    $project = $this->createPeriodProject($start, $end, $state, ['status' => (int) $published]);

    foreach (['first', 'second'] as $run) {
      asu_content_cron();

      $project = $this->reload($project);
      $this->assertInstanceOf(Project::class, $project);
      $this->assertSame($expected, $project->get('field_state_of_sale')->target_id, "$run run");
      $this->assertSame([$expectedApartment], $this->apartmentStates($project), "$run run");
    }
  }

  /**
   * Provides state, start, end, published, expected project/apartment state.
   */
  public static function cronProvider(): array {
    $opened = ['for_sale', 'open_for_applications'];
    $closed = ['processing', 'free_for_reservations'];
    $upcoming = ['upcoming', 'apartment_for_sale'];
    $forSale = ['for_sale', 'apartment_for_sale'];

    return [
      'A1 started and ends the same day' => ['upcoming', -3600, 3600, TRUE, ...$opened],
      'A1 starts now' => ['upcoming', 0, 3600, TRUE, ...$opened],
      'A1 starts in a minute' => ['upcoming', 60, 3600, TRUE, ...$upcoming],
      'A1 ended earlier the same day is not opened' => ['upcoming', -259200, -3600, TRUE, ...$upcoming],
      'A1 ends now is not opened' => ['upcoming', -259200, 0, TRUE, ...$upcoming],
      'A1 unpublished is not opened' => ['upcoming', -3600, 3600, FALSE, ...$upcoming],
      'A2 ended a minute ago' => ['for_sale', -3600, -60, TRUE, ...$closed],
      'A2 ends now' => ['for_sale', -3600, 0, TRUE, ...$closed],
      'A2 ends in a minute' => ['for_sale', -3600, 60, TRUE, ...$forSale],
      'A2 unpublished is not closed' => ['for_sale', -259200, -172800, FALSE, ...$forSale],
    ];
  }

  /**
   * A malformed start that matches the string comparison opens nothing.
   */
  public function testMalformedStartDoesNotOpenProject(): void {
    $start = '2020-invalid';
    $project = $this->createPeriodProject(NULL, 3600, 'upcoming', ['field_application_start_time' => $start]);

    asu_content_cron();

    $project = $this->reload($project);
    $this->assertSame($start, $project->get('field_application_start_time')->value);
    $this->assertSame('upcoming', $project->get('field_state_of_sale')->target_id);
    $this->assertSame(['apartment_for_sale'], $this->apartmentStates($project));
  }

  /**
   * Closing reserves only the apartments that have a locked application.
   *
   * @dataProvider ownershipProvider
   */
  public function testClosingReservesApartmentsWithApplications(string $ownership, string $reserved): void {
    $project = $this->createPeriodProject(-3600, -60, ownership: $ownership, apartments: 3);
    $database = $this->container->get('database');
    // First apartment: locked application, second: unlocked, third: none.
    foreach ([1, 0] as $delta => $locked) {
      $database->insert('asu_application')
        ->fields(['id' => $delta + 1, 'project_id' => $project->id(), 'field_locked' => $locked])
        ->execute();
      $database->insert('asu_application__apartment')
        ->fields([
          'entity_id' => $delta + 1,
          'apartment_id' => $project->get('field_apartments')[$delta]->target_id,
        ])
        ->execute();
    }

    asu_content_cron();

    $this->assertSame(
      [$reserved, 'free_for_reservations', 'free_for_reservations'],
      $this->apartmentStates($this->reload($project)),
    );
  }

  /**
   * Provides ownership type and the reserved state it uses.
   */
  public static function ownershipProvider(): array {
    return [
      'HITAS' => ['Hitas', 'reserved'],
      'HASO' => ['Haso', 'reserved_haso'],
    ];
  }

  /**
   * The start second belongs to the period, the end second does not.
   */
  public function testIsApplicationPeriodAtBoundaries(): void {
    $project = $this->createPeriodProject(0, 3600);
    $expected = [-1 => 'before', 0 => 'now', 3599 => 'now', 3600 => 'after'];

    foreach ($expected as $offset => $current) {
      $this->moveClock($offset);
      foreach (['before', 'now', 'after'] as $period) {
        $this->assertSame($period === $current, $project->isApplicationPeriod($period), "'$period' at offset $offset");
      }
    }
  }

  /**
   * The exported cron job runs at least every five minutes.
   */
  public function testExportedCronSchedule(): void {
    $job = Yaml::parse(file_get_contents(DRUPAL_ROOT . '/../conf/cmi/ultimate_cron.job.asu_content_cron.yml'));

    $this->assertTrue($job['status']);
    $this->assertSame('simple', $job['scheduler']['id']);
    $rules = $job['scheduler']['configuration']['rules'];
    $this->assertCount(1, $rules);
    // The presets of the simple scheduler at or below five minutes.
    $this->assertContains($rules[0], ['* * * * *', '*/5+@ * * * *']);
  }

  /**
   * Loads the stored version of a node.
   */
  private function reload(NodeInterface $node): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    return $storage->load($node->id());
  }

  /**
   * Returns the apartment states of a project in reference order.
   */
  private function apartmentStates(Project $project): array {
    return array_map(
      static fn ($apartment) => $apartment->get('field_apartment_state_of_sale')->target_id,
      array_values($project->getApartmentEntities()),
    );
  }

}
