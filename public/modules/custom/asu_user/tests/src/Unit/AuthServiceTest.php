<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_user\Unit;

use Drupal\asu_api\Api\BackendApi\BackendApi;
use Drupal\asu_user\AuthService;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\YamlFileLoader;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\TempStore\PrivateTempStore;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\Utility\Token;
use Drupal\externalauth\AuthmapInterface;
use Drupal\externalauth\ExternalAuth;
use Drupal\samlauth\SamlService;
use Drupal\Tests\UnitTestCase;
use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Constants as SamlConstants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests custom SAML service initialization and inherited replay protection.
 */
#[CoversClass(AuthService::class)]
#[Group('asu_user')]
final class AuthServiceTest extends UnitTestCase {

  private const REQUEST_TIME = 1800000000;
  private const ASSERTION_ID = 'test-assertion-id';

  /**
   * The service container loaded from the module's actual definition.
   */
  private ContainerBuilder $container;

  /**
   * The assertion ID store.
   */
  private KeyValueStoreExpirableInterface $assertionStore;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->container = new ContainerBuilder();
    $loader = new YamlFileLoader($this->container);
    $loader->load(dirname(__DIR__, 3) . '/asu_user.services.yml');

    $this->assertionStore = $this->createMock(KeyValueStoreExpirableInterface::class);
    $key_value_factory = $this->createMock(KeyValueExpirableFactoryInterface::class);
    $key_value_factory->method('get')
      ->with('samlauth_assertion_ids')
      ->willReturn($this->assertionStore);

    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(self::REQUEST_TIME);

    $saml_store = $this->createMock(PrivateTempStore::class);
    $customer_store = $this->createMock(PrivateTempStore::class);
    $temp_store_factory = $this->createMock(PrivateTempStoreFactory::class);
    $temp_store_factory->expects($this->exactly(2))->method('get')
      ->willReturnMap([
        ['samlauth', $saml_store],
        ['customer', $customer_store],
      ]);

    $services = [
      'externalauth.externalauth' => $this->createMock(ExternalAuth::class),
      'externalauth.authmap' => $this->createMock(AuthmapInterface::class),
      'config.factory' => $this->getConfigFactoryStub([
        'samlauth.authentication' => ['use_proxy_headers' => FALSE],
      ]),
      'entity_type.manager' => $this->createMock(EntityTypeManagerInterface::class),
      'logger.channel.asu_user' => new NullLogger(),
      'event_dispatcher' => $this->createMock(EventDispatcherInterface::class),
      'request_stack' => new RequestStack(),
      'tempstore.private' => $temp_store_factory,
      'flood' => $this->createMock(FloodInterface::class),
      'current_user' => $this->createMock(AccountInterface::class),
      'messenger' => $this->createMock(MessengerInterface::class),
      'string_translation' => $this->getStringTranslationStub(),
      'asu_api.backendapi' => $this->createMock(BackendApi::class),
      'database' => $this->createMock(Connection::class),
      'path.validator' => $this->createMock(PathValidatorInterface::class),
      'token' => $this->createMock(Token::class),
      'keyvalue.expirable' => $key_value_factory,
      'datetime.time' => $time,
      'test.saml_store' => $saml_store,
      'test.customer_store' => $customer_store,
    ];
    foreach ($services as $id => $service) {
      $this->container->set($id, $service);
    }
  }

  /**
   * The custom constructor initializes parent and project-specific services.
   */
  public function testConstructorInitializesParentAndCustomerServices(): void {
    $service = $this->container->get('asu_user.auth');
    $this->assertInstanceOf(AuthService::class, $service);

    $properties = [
      'pathValidator' => 'path.validator',
      'token' => 'token',
      'keyValueExpirable' => 'keyvalue.expirable',
      'time' => 'datetime.time',
      'stringTranslation' => 'string_translation',
      'privateTempStore' => 'test.saml_store',
      'privateTempCustomer' => 'test.customer_store',
      'backendApi' => 'asu_api.backendapi',
      'database' => 'database',
    ];
    foreach ($properties as $property => $id) {
      $reflection = new \ReflectionProperty($service, $property);
      $this->assertSame($this->container->get($id), $reflection->getValue($service), $property);
    }
  }

  /**
   * A validated response records its assertion without disabling replay checks.
   */
  public function testValidatedResponseStoresAssertionId(): void {
    $this->assertionStore->expects($this->once())
      ->method('setWithExpireIfNotExists')
      ->with(self::ASSERTION_ID, TRUE, 300 + SamlConstants::ALLOWED_CLOCK_DRIFT)
      ->willReturn(TRUE);

    $this->processLoginResponse($this->createServiceWithValidatedResponse());
  }

  /**
   * Reusing an assertion is rejected instead of crashing on a null dependency.
   */
  public function testReplayedAssertionIsRejected(): void {
    $this->assertionStore->expects($this->exactly(2))
      ->method('setWithExpireIfNotExists')
      ->with(self::ASSERTION_ID, TRUE, 300 + SamlConstants::ALLOWED_CLOCK_DRIFT)
      ->willReturnOnConsecutiveCalls(TRUE, FALSE);

    $service = $this->createServiceWithValidatedResponse();
    $this->processLoginResponse($service);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('SAML assertion with ID ' . self::ASSERTION_ID . ' was already used');
    $this->processLoginResponse($service);
  }

  /**
   * Builds the configured service with a validated toolkit response.
   *
   * @return \Drupal\asu_user\AuthService
   *   The custom service using the real parent response-processing method.
   */
  private function createServiceWithValidatedResponse(): AuthService {
    $service = $this->container->get('asu_user.auth');
    $auth = $this->createMock(Auth::class);
    $auth->method('getErrors')->willReturn([]);
    $auth->method('isAuthenticated')->willReturn(TRUE);
    $auth->method('getLastAssertionId')->willReturn(self::ASSERTION_ID);
    $auth->method('getLastAssertionNotOnOrAfter')->willReturn(self::REQUEST_TIME + 300);

    $property = new \ReflectionProperty(SamlService::class, 'samlAuth');
    $property->setValue($service, ['acs' => $auth]);

    return $service;
  }

  /**
   * Calls the inherited method used by the custom ACS handler.
   *
   * @param \Drupal\asu_user\AuthService $service
   *   The configured custom SAML service.
   */
  private function processLoginResponse(AuthService $service): void {
    $method = new \ReflectionMethod(SamlService::class, 'processLoginResponse');
    $method->invoke($service);
  }

}
