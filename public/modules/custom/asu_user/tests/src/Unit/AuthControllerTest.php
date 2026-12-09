<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_user\Unit;

use Drupal\asu_user\AuthService;
use Drupal\asu_user\Controller\AuthController;
use Drupal\Core\EventSubscriber\RedirectResponseSubscriber;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Routing\RequestContext;
use Drupal\Core\Utility\Token;
use Drupal\Core\Utility\UnroutedUrlAssemblerInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests SAML login redirects with a post-login destination.
 */
#[CoversClass(AuthController::class)]
#[Group('asu_user')]
final class AuthControllerTest extends UnitTestCase {

  private const BASE_URL = 'https://www.example.com';
  private const IDP_URL = 'https://idp.example.com/login';

  /**
   * The original Drupal base URL.
   */
  private mixed $originalBaseUrl;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->originalBaseUrl = $GLOBALS['base_url'] ?? NULL;
    $GLOBALS['base_url'] = self::BASE_URL;
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->originalBaseUrl === NULL) {
      unset($GLOBALS['base_url']);
    }
    else {
      $GLOBALS['base_url'] = $this->originalBaseUrl;
    }
    parent::tearDown();
  }

  /**
   * The core redirect subscriber must not bypass SAML authentication.
   */
  #[DataProvider('loginDestinationProvider')]
  public function testLoginRedirectSurvivesDestinationProcessing(?string $destination, ?string $configured_redirect, string $expected_return_to, bool $force_auth = FALSE): void {
    $query = ['other_parameter' => 'preserved'];
    if ($destination !== NULL) {
      $query['destination'] = $destination;
    }
    $request = Request::create(self::BASE_URL . '/user/register', 'GET', $query);
    $request_stack = new RequestStack();
    $request_stack->push($request);

    $idp_redirect = self::IDP_URL . '?RelayState=' . rawurlencode($expected_return_to);
    $saml = $this->createMock(AuthService::class);
    $saml->expects($this->once())
      ->method('login')
      ->with($expected_return_to, [], $force_auth)
      ->willReturn($idp_redirect);

    $renderer = $this->createMock(RendererInterface::class);
    $renderer->method('executeInRenderContext')
      ->willReturnCallback(static fn (RenderContext $context, callable $callable) => $callable());

    $controller = new AuthController(
      $saml,
      $request_stack,
      $this->getConfigFactoryStub([
        'samlauth.authentication' => ['login_redirect_url' => $configured_redirect],
      ]),
      $this->createMock(PathValidatorInterface::class),
      $renderer,
      $this->createMock(Token::class),
      $this->createMock(MessengerInterface::class),
      new NullLogger(),
    );
    $controller->setStringTranslation($this->getStringTranslationStub());
    $response = $controller->login($force_auth);
    $this->assertSame($idp_redirect, $response->getTargetUrl());

    $request_context = new RequestContext();
    $request_context->fromRequest($request);
    $response->setRequestContext($request_context);
    $url_assembler = $this->createMock(UnroutedUrlAssemblerInterface::class);
    $url_assembler->method('assemble')->willReturn($expected_return_to);
    $subscriber = new RedirectResponseSubscriber(
      $url_assembler,
      $request_context,
      static fn () => new NullLogger(),
    );
    $event = new ResponseEvent(
      $this->createMock(HttpKernelInterface::class),
      $request,
      HttpKernelInterface::MAIN_REQUEST,
      $response,
    );
    $subscriber->checkRedirectUrl($event);

    $this->assertSame($idp_redirect, $event->getResponse()->headers->get('Location'));
    $this->assertFalse($request->query->has('destination'));
    $this->assertSame('preserved', $request->query->get('other_parameter'));
  }

  /**
   * Provides destinations and the expected SAML return URLs.
   */
  public static function loginDestinationProvider(): array {
    return [
      'message thread from notification email' => [
        '/application/3340/messages',
        NULL,
        self::BASE_URL . '/application/3340/messages',
      ],
      'relative internal path' => [
        'application/3340/messages',
        NULL,
        self::BASE_URL . '/application/3340/messages',
      ],
      'destination overrides configured return URL' => [
        '/application/3340/messages?unread=1#latest',
        self::BASE_URL . '/user/applications',
        self::BASE_URL . '/application/3340/messages?unread=1#latest',
      ],
      'forced authentication preserves destination' => [
        '/application/3340/messages',
        NULL,
        self::BASE_URL . '/application/3340/messages',
        TRUE,
      ],
      'no destination uses configured return URL' => [
        NULL,
        self::BASE_URL . '/user/applications',
        self::BASE_URL . '/user/applications',
      ],
      'no destination or configuration uses account page' => [
        NULL,
        NULL,
        self::BASE_URL . '/user',
      ],
      'empty destination uses account page' => [
        '',
        NULL,
        self::BASE_URL . '/user',
      ],
      'external destination is not used as return URL' => [
        'https://other.example.com/messages',
        self::BASE_URL . '/user/applications',
        self::BASE_URL . '/user/applications',
      ],
      'protocol-relative destination is not used as return URL' => [
        '//other.example.com/messages',
        NULL,
        self::BASE_URL . '/user',
      ],
    ];
  }

}
