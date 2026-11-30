<?php

declare(strict_types=1);

namespace Drupal\asu_content\EventSubscriber;

use Drupal\asu_content\Entity\Apartment;
use Drupal\asu_content\Entity\Project;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Routing\RouteObjectInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Expires cached project and apartment pages before the next period boundary.
 */
final class ApplicationPeriodCacheSubscriber implements EventSubscriberInterface {

  /**
   * Constructs a new ApplicationPeriodCacheSubscriber.
   *
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\PageCache\ResponsePolicy\KillSwitch $killSwitch
   *   The page cache kill switch.
   */
  public function __construct(
    private readonly TimeInterface $time,
    private readonly KillSwitch $killSwitch,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      KernelEvents::RESPONSE => [
        // Dynamic page cache stores the response at priority 7.
        ['onResponseCacheability', 8],
        // Core and helfi_api_base set the cache headers at priority 0.
        ['onResponse', -10],
      ],
    ];
  }

  /**
   * Caps the response max-age to end before the boundary.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The response event.
   */
  public function onResponseCacheability(ResponseEvent $event): void {
    $response = $event->getResponse();
    $boundary = $response instanceof CacheableResponseInterface ? $this->getBoundary($event) : NULL;
    if ($boundary === NULL) {
      return;
    }

    // A render cache hit bubbles the max-age of the time it was stored. A
    // negative max-age would mean permanent.
    $max_age = max(0, $boundary - 1 - $this->time->getRequestTime());
    $response->addCacheableDependency((new CacheableMetadata())->setCacheMaxAge($max_age));
  }

  /**
   * Replaces relative cache lifetimes with an expiry before the boundary.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The response event.
   */
  public function onResponse(ResponseEvent $event): void {
    $response = $event->getResponse();
    $boundary = $response->headers->hasCacheControlDirective('public') ? $this->getBoundary($event) : NULL;
    if ($boundary === NULL) {
      return;
    }

    // Page cache still serves an item in its expiry second.
    $expires = $boundary - 1;
    if ($expires <= $this->time->getRequestTime()) {
      // Page cache stores a response that is already expired permanently, and
      // a dynamic page cache hit does not carry the remaining max-age.
      $this->killSwitch->trigger();
      $response->headers->set('Cache-Control', 'no-cache, must-revalidate');
      return;
    }

    $response->setExpires(new \DateTimeImmutable('@' . $expires));
    // Page cache replays stored headers, so a relative shared lifetime would
    // reach past the boundary.
    $response->headers->removeCacheControlDirective('s-maxage');
    $response->headers->addCacheControlDirective('max-age', '0');
    $response->headers->addCacheControlDirective('must-revalidate');
  }

  /**
   * Gets the next boundary of the project or apartment page being viewed.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The response event.
   *
   * @return int|null
   *   Unix timestamp, or NULL for other pages or without a future boundary.
   */
  private function getBoundary(ResponseEvent $event): ?int {
    $attributes = $event->getRequest()->attributes;
    // Error pages are skipped: the expiry would reveal unpublished dates.
    if (
      !$event->isMainRequest() ||
      !$event->getResponse()->isSuccessful() ||
      $attributes->get(RouteObjectInterface::ROUTE_NAME) !== 'entity.node.canonical'
    ) {
      return NULL;
    }

    $node = $attributes->get('node');
    return $node instanceof Project || $node instanceof Apartment ? $node->getNextApplicationBoundary() : NULL;
  }

}
