<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_content\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableResponse;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Cache\VariationCache;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\dynamic_page_cache\EventSubscriber\DynamicPageCacheSubscriber;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\page_cache\StackMiddleware\PageCache;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;

/**
 * Tests that cached pages expire at application period boundaries.
 *
 * @group asu_content
 */
final class ApplicationPeriodCacheTest extends KernelTestBase {

  use ApplicationPeriodTestTrait;

  private const SUBSCRIBER = 'asu_content.application_period_cache_subscriber';

  /**
   * Cache-Control as sent by helfi_api_base for a cacheable page.
   */
  private const CACHEABLE = 'max-age=0, must-revalidate, public, s-maxage=86400';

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
    'page_cache',
    'dynamic_page_cache',
    'asu_content',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $this->freezeClock();
    parent::setUp();
    $this->installApplicationPeriodModel();
    $this->installConfig(['user']);
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
  }

  /**
   * The next boundary is the earliest period time after the request time.
   *
   * @dataProvider boundaryProvider
   */
  public function testNextApplicationBoundary(?int $start, ?int $end, ?int $expected, array $values = []): void {
    $project = $this->createPeriodProject($start, $end, values: $values);

    foreach ([$project, $project->getApartmentEntities()[0]] as $node) {
      $this->assertSame(
        $expected === NULL ? NULL : $this->now + $expected,
        $node->getNextApplicationBoundary(),
        $node->bundle(),
      );
    }
  }

  /**
   * Provides start, end, expected boundary offsets and stored value overrides.
   */
  public static function boundaryProvider(): array {
    $invalidStart = ['field_application_start_time' => '2020-invalid'];
    $invalidEnd = ['field_application_end_time' => '2020-invalid'];

    return [
      'only start' => [600, NULL, 600],
      'only end' => [NULL, 3600, 3600],
      'invalid start' => [NULL, 3600, 3600, $invalidStart],
      'invalid end' => [600, NULL, 600, $invalidEnd],
      'both invalid' => [NULL, NULL, NULL, $invalidStart + $invalidEnd],
      'before the period' => [600, 3600, 600],
      'starts now' => [0, 3600, 3600],
      'during the period' => [-600, 3600, 3600],
      'ends now' => [-600, 0, NULL],
      'after the period' => [-3600, -600, NULL],
      'no period' => [NULL, NULL, NULL],
    ];
  }

  /**
   * Public pages get the boundary as absolute expiry and no relative lifetime.
   *
   * @dataProvider cappedResponseProvider
   */
  public function testResponseExpiresAtBoundary(string $bundle, int $start, int $end, string $cacheControl, int $expected): void {
    $project = $this->createPeriodProject($start, $end);
    $node = $bundle === 'project' ? $project : $project->getApartmentEntities()[0];

    $response = $this->respond($this->pageRequest($node), $this->pageResponse($cacheControl));

    // Page cache still serves an item in its expiry second.
    $this->assertSame($this->now + $expected - 1, $response->getExpires()->getTimestamp());
    $this->assertFalse($response->headers->hasCacheControlDirective('s-maxage'));
    $this->assertEquals(0, $response->headers->getCacheControlDirective('max-age'));
    $this->assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
    $this->assertTrue($response->headers->hasCacheControlDirective('public'));
  }

  /**
   * Provides bundle, start, end, Cache-Control and the expected expiry.
   */
  public static function cappedResponseProvider(): array {
    return [
      'apartment during the period' => ['apartment', -600, 3600, self::CACHEABLE, 3600],
      'apartment before the period' => ['apartment', 600, 3600, self::CACHEABLE, 600],
      'project during the period' => ['project', -600, 3600, self::CACHEABLE, 3600],
      'core Cache-Control' => ['apartment', -600, 3600, 'max-age=86400, public', 3600],
    ];
  }

  /**
   * Responses without a future boundary, or not cacheable, stay as they are.
   *
   * @dataProvider untouchedResponseProvider
   */
  public function testOtherResponsesAreUntouched(
    string $case,
    string $cacheControl = self::CACHEABLE,
    string $route = 'entity.node.canonical',
    int $type = HttpKernelInterface::MAIN_REQUEST,
    int $status = 200,
  ): void {
    if ($case === 'page') {
      NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    }
    $node = match ($case) {
      'active project' => $this->createPeriodProject(-600, 3600),
      'active apartment' => $this->createPeriodProject(-600, 3600)->getApartmentEntities()[0],
      'ended project' => $this->createPeriodProject(-3600, 0),
      'ended apartment' => $this->createPeriodProject(-3600, 0)->getApartmentEntities()[0],
      'page' => Node::create(['type' => 'page', 'title' => 'Page']),
      'orphan apartment' => Node::create(['type' => 'apartment', 'title' => 'A1']),
    };
    $node->save();
    $response = $this->pageResponse($cacheControl)->setStatusCode($status);
    $response->getCacheableMetadata()->setCacheMaxAge(7199);
    $before = $response->headers->all();
    $request = $this->pageRequest($node, $route);

    $this->respond($request, $response, $type, 'onResponseCacheability');
    $this->respond($request, $response, $type);

    $this->assertSame($before, $response->headers->all());
    // Dynamic page cache also stores pages that are not public.
    $this->assertSame(
      $cacheControl === self::CACHEABLE ? 7199 : 3599,
      $response->getCacheableMetadata()->getCacheMaxAge(),
    );
  }

  /**
   * Provides node case, Cache-Control, route name, request type and status.
   */
  public static function untouchedResponseProvider(): array {
    $mainPage = ['active apartment', self::CACHEABLE, 'entity.node.canonical', HttpKernelInterface::MAIN_REQUEST];

    return [
      'access denied' => [...$mainPage, 403],
      'not found' => [...$mainPage, 404],
      'project without future boundary' => ['ended project'],
      'apartment without future boundary' => ['ended apartment'],
      'apartment without project' => ['orphan apartment'],
      'other content type' => ['page'],
      'other route' => ['active project', self::CACHEABLE, 'entity.node.edit_form'],
      'sub-request' => ['active apartment', self::CACHEABLE, 'entity.node.canonical', HttpKernelInterface::SUB_REQUEST],
      'uncacheable' => ['active apartment', 'must-revalidate, no-cache, private'],
    ];
  }

  /**
   * A replayed relative max-age is cut to the time left until the boundary.
   *
   * @dataProvider cacheabilityProvider
   */
  public function testResponseMaxAgeIsCapped(int $left, int $maxAge, int $expected, string $cacheControl = self::CACHEABLE): void {
    $apartment = $this->createPeriodProject(-600, $left)->getApartmentEntities()[0];
    $response = $this->pageResponse($cacheControl);
    $response->getCacheableMetadata()->setCacheMaxAge($maxAge);

    $this->respond($this->pageRequest($apartment), $response, listener: 'onResponseCacheability');

    $this->assertSame($expected, $response->getCacheableMetadata()->getCacheMaxAge());
  }

  /**
   * Provides seconds left, initial and expected max-age, and Cache-Control.
   */
  public static function cacheabilityProvider(): array {
    return [
      'old max-age' => [60, 7199, 59],
      'old max-age, not public' => [60, 7199, 59, 'must-revalidate, no-cache, private'],
      'permanent' => [60, Cache::PERMANENT, 59],
      'shorter max-age' => [60, 30, 30],
      'uncacheable' => [60, 0, 0],
      'one second left' => [1, 7199, 0],
    ];
  }

  /**
   * An open page stored a minute before the end is not served after it.
   */
  public function testDynamicPageCacheDoesNotServeOpenPageAfterEnd(): void {
    $apartment = $this->createPeriodProject(-600, 3600)->getApartmentEntities()[0];
    $backend = new MemoryBackend($this->container->get('datetime.time'));
    $kernel = $this->container->get('http_kernel');
    $stack = $this->container->get('request_stack');
    $visit = function (int $offset) use ($apartment, $backend, $kernel, $stack): ?string {
      $this->moveClock($offset);
      $request = $this->pageRequest($apartment);
      // The variation cache takes the request time from the main request.
      $main_stack = new RequestStack();
      $main_stack->push($request);
      $cache = new DynamicPageCacheSubscriber(
        $this->createConfiguredMock(RequestPolicyInterface::class, ['check' => NULL]),
        $this->createConfiguredMock(ResponsePolicyInterface::class, ['check' => NULL]),
        new VariationCache($main_stack, $backend, $this->container->get('cache_contexts_manager')),
        $this->container->get('cache_contexts_manager'),
        $this->container->getParameter('renderer.config'),
      );
      $stack->push($request);
      try {
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $cache->onRequest($event);
        if ($event->hasResponse()) {
          return $event->getResponse()->getContent();
        }
        // The node is a render cache hit that bubbles its original max-age.
        $response = $this->pageResponse(self::CACHEABLE, 'open');
        $response->getCacheableMetadata()->setCacheMaxAge(7199);
        $this->respond($request, $response, listener: 'onResponseCacheability');
        $cache->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        return NULL;
      }
      finally {
        $stack->pop();
      }
    };

    $this->assertNull($visit(3540));
    $this->assertSame('open', $visit(3599));
    $this->assertNull($visit(3600));
  }

  /**
   * An apartment page is invalidated when its project is saved.
   */
  public function testApartmentPageHasProjectCacheTags(): void {
    $project = $this->createPeriodProject(-3600, 0);

    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('node')
      ->view($project->getApartmentEntities()[0], 'full');
    $this->container->get('renderer')->renderRoot($build);

    $this->assertSame([], array_diff($project->getCacheTags(), $build['#cache']['tags']));
  }

  /**
   * Max-age is cut before dynamic page cache, headers after all other writers.
   */
  public function testListenerPriorities(): void {
    $subscriber = $this->container->get(self::SUBSCRIBER);
    $dispatcher = $this->container->get('event_dispatcher');

    $cacheability = $dispatcher->getListenerPriority(KernelEvents::RESPONSE, [$subscriber, 'onResponseCacheability']);
    $this->assertIsInt($cacheability);
    $this->assertGreaterThan(7, $cacheability);

    $headers = $dispatcher->getListenerPriority(KernelEvents::RESPONSE, [$subscriber, 'onResponse']);
    $this->assertIsInt($headers);
    $this->assertLessThan(0, $headers);
  }

  /**
   * A page stored before the end is not served from page cache after the end.
   */
  public function testPageCacheDoesNotServeOpenPageAfterEnd(): void {
    $visit = $this->pageCacheVisitor($this->createConfiguredMock(ResponsePolicyInterface::class, ['check' => NULL]));

    $this->assertSame(['MISS', 'open'], $visit(0));
    $this->assertSame(['HIT', 'open'], $visit(3599));
    $this->assertSame(['MISS', 'closed'], $visit(3600));
    // Without a future boundary the page is stored as before.
    $this->assertSame(['HIT', 'closed'], $visit(864000));
  }

  /**
   * A page built in the last second before the boundary is not cacheable.
   */
  public function testResponseIsUncacheableOneSecondBeforeBoundary(): void {
    $apartment = $this->createPeriodProject(-600, 1)->getApartmentEntities()[0];
    $request = $this->pageRequest($apartment);

    $response = $this->respond($request, $this->pageResponse(self::CACHEABLE));

    $this->assertTrue($response->headers->hasCacheControlDirective('no-cache'));
    $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    $this->assertFalse($response->headers->hasCacheControlDirective('s-maxage'));
    $this->assertSame(
      ResponsePolicyInterface::DENY,
      $this->container->get('page_cache_kill_switch')->check($response, $request),
    );
  }

  /**
   * A page visited in the last second is not served at the boundary.
   */
  public function testPageCacheDoesNotStorePageOneSecondBeforeBoundary(): void {
    $visit = $this->pageCacheVisitor($this->container->get('page_cache_kill_switch'));

    $this->assertSame(['UNCACHEABLE (response policy)', 'open'], $visit(3599));
    // The kill switch stays triggered, as both visits share one container.
    $this->assertSame(['UNCACHEABLE (response policy)', 'closed'], $visit(3600));
  }

  /**
   * Returns a callback visiting an apartment page through page cache.
   *
   * The page reads "open" until offset 3600, the end of the period. The
   * callback takes a clock offset and returns the cache header and content.
   */
  private function pageCacheVisitor(ResponsePolicyInterface $responsePolicy): \Closure {
    $apartment = $this->createPeriodProject(-600, 3600)->getApartmentEntities()[0];
    $backend = new MemoryBackend($this->container->get('datetime.time'));
    $kernel = $this->createMock(HttpKernelInterface::class);
    $kernel->method('handle')->willReturnCallback(
      fn (Request $request): Response => $this->respond(
        $request,
        $this->pageResponse(self::CACHEABLE, ApplicationPeriodTestClock::$now < $this->now + 3600 ? 'open' : 'closed'),
      ),
    );
    return function (int $offset) use ($kernel, $backend, $apartment, $responsePolicy): array {
      $this->moveClock($offset);
      $page_cache = new PageCache(
        static fn () => $kernel,
        $backend,
        $this->createConfiguredMock(RequestPolicyInterface::class, ['check' => RequestPolicyInterface::ALLOW]),
        $responsePolicy,
      );
      $response = $page_cache->handle($this->pageRequest($apartment));
      return [$response->headers->get(PageCache::HEADER), $response->getContent()];
    };
  }

  /**
   * Rendered full pages expire one second before the boundary.
   *
   * @dataProvider renderProvider
   */
  public function testRenderMaxAge(string $bundle, string $viewMode, int $start, int $end, int $expected): void {
    $project = $this->createPeriodProject($start, $end);
    $node = $bundle === 'project' ? $project : $project->getApartmentEntities()[0];

    $build = $this->container->get('entity_type.manager')->getViewBuilder('node')->view($node, $viewMode);
    $this->container->get('renderer')->renderRoot($build);

    $this->assertSame($expected, $build['#cache']['max-age']);
  }

  /**
   * Provides bundle, view mode, start, end and expected max-age.
   */
  public static function renderProvider(): array {
    return [
      'apartment during the period' => ['apartment', 'full', -600, 3600, 3599],
      'project before the period' => ['project', 'full', 600, 3600, 599],
      'one second left' => ['apartment', 'full', -600, 1, 0],
      'no future boundary' => ['apartment', 'full', -3600, 0, Cache::PERMANENT],
      'teaser' => ['apartment', 'teaser', -600, 3600, Cache::PERMANENT],
    ];
  }

  /**
   * Builds a request routed to a node.
   */
  private function pageRequest(NodeInterface $node, string $route = 'entity.node.canonical'): Request {
    $request = Request::create('/node/' . $node->id());
    $request->server->set('REQUEST_TIME', ApplicationPeriodTestClock::$now);
    $request->attributes->add([
      RouteObjectInterface::ROUTE_NAME => $route,
      RouteObjectInterface::ROUTE_OBJECT => new Route('/node/{node}'),
      'node' => $node,
      '_raw_variables' => new InputBag(['node' => $node->id()]),
    ]);
    return $request;
  }

  /**
   * Builds a response with the Expires header core always sends.
   */
  private function pageResponse(string $cacheControl, string $content = ''): CacheableResponse {
    return new CacheableResponse($content, 200, [
      'Cache-Control' => $cacheControl,
      'Expires' => 'Sun, 19 Nov 1978 05:00:00 GMT',
    ]);
  }

  /**
   * Passes a response through a listener of the subscriber.
   */
  private function respond(
    Request $request,
    Response $response,
    int $type = HttpKernelInterface::MAIN_REQUEST,
    string $listener = 'onResponse',
  ): Response {
    $event = new ResponseEvent($this->container->get('http_kernel'), $request, $type, $response);
    $stack = $this->container->get('request_stack');
    $stack->push($request);
    try {
      $this->container->get(self::SUBSCRIBER)->$listener($event);
    }
    finally {
      $stack->pop();
    }
    return $event->getResponse();
  }

}
