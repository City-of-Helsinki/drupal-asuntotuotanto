<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_rest\Kernel;

use Drupal\asu_rest\Plugin\rest\resource\ElasticSearch;
use Drupal\asu_rest\Plugin\rest\resource\Projects;
use Drupal\Core\Cache\Cache;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\asu_content\Kernel\ApplicationPeriodTestTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that search payloads expire at application period boundaries.
 *
 * @group asu_rest
 */
final class SearchCacheExpiryTest extends KernelTestBase {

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
    'file',
    'taxonomy',
    'datetime',
    'serialization',
    'rest',
    'config_terms',
    'computed_field_plugin',
    'asu_content',
    'asu_rest',
  ];

  /**
   * The ASU_REST_API_CACHE_MAX_AGE value before the test.
   */
  private string|false $originalMaxAge;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $this->freezeClock();
    $this->originalMaxAge = getenv('ASU_REST_API_CACHE_MAX_AGE');
    putenv('ASU_REST_API_CACHE_MAX_AGE=86400');
    parent::setUp();
    $this->installApplicationPeriodModel();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    putenv('ASU_REST_API_CACHE_MAX_AGE' . ($this->originalMaxAge === FALSE ? '' : "=$this->originalMaxAge"));
    parent::tearDown();
  }

  /**
   * Stored payloads and the response end before the earliest next boundary.
   *
   * @dataProvider expiryProvider
   */
  public function testPayloadExpiry(array $projects, ?int $boundary): void {
    foreach ($projects as [$start, $end, $published]) {
      $this->createPeriodProject($start, $end, values: ['status' => (int) $published]);
    }
    $expire = $boundary === NULL ? Cache::PERMANENT : $this->now + $boundary - 1;

    $this->search();
    $response = $this->projects()->get(Request::create('/projects'));

    foreach (['asu_rest:apartment_list:v8:haso', 'asu_rest:projects:v1:'] as $cid) {
      $item = $this->container->get('cache.default')->get($cid);
      $this->assertNotFalse($item, $cid);
      $this->assertSame($expire, $item->expire, $cid);
      $this->assertSame(['apartment_entity_list'], $item->tags, $cid);
    }
    $this->assertSame(
      $boundary === NULL ? 86400 : $boundary - 1,
      $response->getCacheableMetadata()->getCacheMaxAge(),
    );
  }

  /**
   * Provides projects (start, end, published) and the expected boundary.
   */
  public static function expiryProvider(): array {
    return [
      'earliest end' => [[[-600, 7200, TRUE], [-600, 3600, TRUE]], 3600],
      'earliest start' => [[[-600, 7200, TRUE], [600, 3600, TRUE]], 600],
      'past and current boundaries are skipped' => [[[-3600, 0, TRUE], [0, 3600, TRUE]], 3600],
      'unpublished is ignored' => [[[-600, 3600, TRUE], [-600, 300, FALSE]], 3600],
      'no future boundary' => [[[-3600, -600, TRUE]], NULL],
    ];
  }

  /**
   * Malformed dates that sort first do not hide a later valid boundary.
   */
  public function testMalformedDateDoesNotHideLaterBoundary(): void {
    // Sorts after the current time and before the valid end.
    $malformed = gmdate('Y-m-d\T', $this->now) . '12:bad';
    $this->createPeriodProject(NULL, NULL, 'upcoming', [
      'field_application_start_time' => $malformed,
      'field_application_end_time' => $malformed,
    ]);
    $this->createPeriodProject(-600, 3600);

    $this->search();

    $item = $this->container->get('cache.default')->get('asu_rest:apartment_list:v8:haso');
    $this->assertSame($this->now + 3599, $item->expire);
  }

  /**
   * A response served from a stored payload keeps to the remaining time.
   */
  public function testCachedResponseMaxAgeShrinks(): void {
    $this->createPeriodProject(-600, 3600);
    $this->projects()->get(Request::create('/projects'));

    $this->moveClock(3000);
    $response = $this->projects()->get(Request::create('/projects'));

    $this->assertSame(599, $response->getCacheableMetadata()->getCacheMaxAge());
  }

  /**
   * A configured response max-age shorter than the boundary is kept.
   */
  public function testShorterResponseMaxAgeIsKept(): void {
    putenv('ASU_REST_API_CACHE_MAX_AGE=300');
    $this->createPeriodProject(-600, 3600);

    $response = $this->projects()->get(Request::create('/projects'));

    $this->assertSame(300, $response->getCacheableMetadata()->getCacheMaxAge());
  }

  /**
   * The application URL of a stored payload is gone when the period ends.
   */
  public function testPayloadIsRebuiltAtEnd(): void {
    $this->createPeriodProject(-600, 3600);

    $this->assertStringContainsString('/application/add/haso/', $this->search()['application_url']);
    $this->moveClock(3600);
    $this->assertSame('', $this->search()['application_url']);
  }

  /**
   * Posts a search and returns the first apartment of the payload.
   */
  private function search(): array {
    $response = ElasticSearch::create($this->container, [], 'asu_elasticsearch', [])
      ->post(['project_ownership_type' => 'haso']);
    $this->assertSame(200, $response->getStatusCode());
    $payload = $response->getResponseData();
    $this->assertNotEmpty($payload);
    return reset($payload)[0];
  }

  /**
   * Creates the projects resource, which shares its caching with siblings.
   */
  private function projects(): Projects {
    return Projects::create($this->container, [], 'asu_projects', []);
  }

}
