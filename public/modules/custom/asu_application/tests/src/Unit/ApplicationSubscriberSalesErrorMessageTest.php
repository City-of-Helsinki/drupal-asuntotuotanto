<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_application\Unit;

use Drupal\asu_api\Api\BackendApi\BackendApi;
use Drupal\asu_api\ErrorCodeService;
use Drupal\asu_application\ApplicationMessageManager;
use Drupal\asu_application\Entity\Application;
use Drupal\asu_application\Event\SalesApplicationEvent;
use Drupal\asu_application\EventSubscriber\ApplicationSubscriber;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManager;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\State\StateInterface;
use Drupal\node\NodeInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\user\Entity\User;
use Drupal\user\UserDataInterface;
use Drupal\user\UserInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Psr\Log\LoggerInterface;

/**
 * Tests that salespersons never see raw backend error messages.
 *
 * Backend exception messages may carry the Django response body, which can
 * echo applicant data (HETU, ssn_suffix) and internal API details.
 *
 * @group asu_application
 *
 * @coversDefaultClass \Drupal\asu_application\EventSubscriber\ApplicationSubscriber
 */
final class ApplicationSubscriberSalesErrorMessageTest extends UnitTestCase {

  private const HETU = '010180-1265';
  private const SSN_SUFFIX = '-1265';

  /**
   * Error messages shown to the salesperson.
   *
   * @var string[]
   */
  private array $shownErrors = [];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::setContainer(new ContainerBuilder());
    parent::tearDown();
  }

  /**
   * Backend failures that carry applicant data or internals in the message.
   *
   * @return array
   *   Cases keyed by description: [exception].
   */
  public static function backendFailureProvider(): array {
    $body = json_encode([
      'applicant' => ['ssn_suffix' => ['Invalid ' . self::SSN_SUFFIX . ' for ' . self::HETU]],
    ]);
    $request = new GuzzleRequest('POST', 'http://backend.example/v1/sales/applications/');
    return [
      '400 response echoing the HETU' => [
        new ClientException('Client error: ' . $body, $request, new GuzzleResponse(400, [], $body)),
      ],
      '500 response echoing the HETU' => [
        new ServerException('Server error: ' . $body, $request, new GuzzleResponse(500, [], $body)),
      ],
      'unexpected exception with internals' => [
        new \RuntimeException('SQLSTATE[23000] applicant ' . self::HETU),
      ],
    ];
  }

  /**
   * A failed sales submission shows a generic error, not the raw message.
   *
   * - Backend send throws an exception whose message contains a HETU.
   * - The salesperson still gets an error message.
   * - No shown message contains the HETU, its suffix or the raw exception
   *   message; the application is still queued for a retry.
   *
   * @dataProvider backendFailureProvider
   * @covers ::salesSendApplicationToBackend
   */
  public function testSalespersonSeesGenericErrorOnBackendFailure(\Exception $exception): void {
    $queue = $this->createMock(QueueInterface::class);
    $queue->expects($this->once())->method('createItem')->with(42);

    $subscriber = $this->createSubscriber($exception, $queue);
    $subscriber->salesSendApplicationToBackend(
      new SalesApplicationEvent('7', '42', 'Test Project', 'project-uuid', FALSE)
    );

    $this->assertNotEmpty($this->shownErrors, 'The salesperson is told that sending failed.');
    foreach ($this->shownErrors as $shown) {
      $this->assertNotSame('', trim($shown));
      $this->assertStringNotContainsString(self::HETU, $shown);
      $this->assertStringNotContainsString(self::SSN_SUFFIX, $shown);
      $this->assertStringNotContainsString($exception->getMessage(), $shown);
    }
  }

  /**
   * Build a subscriber whose backend send fails with the given exception.
   *
   * @param \Exception $exception
   *   Exception thrown by BackendApi::send().
   * @param \Drupal\Core\Queue\QueueInterface $queue
   *   Retry queue.
   *
   * @return \Drupal\asu_application\EventSubscriber\ApplicationSubscriber
   *   Subscriber under test.
   */
  private function createSubscriber(\Exception $exception, QueueInterface $queue): ApplicationSubscriber {
    $sender = $this->createMock(UserInterface::class);
    $customer = $this->createMock(User::class);
    // A stored profile skips the create-user request.
    $customer->method('__get')->willReturnCallback(
      static fn(string $name) => $name === 'field_backend_profile' ? (object) ['value' => 'profile-id'] : NULL
    );

    $application = $this->createMock(Application::class);
    $application->method('id')->willReturn(42);
    $application->method('getOwnerId')->willReturn(8);
    $application->method('set')->willReturnSelf();
    $application->method('__get')->willReturnCallback(
      static fn(string $name) => $name === 'project_id' ? (object) ['value' => 10] : NULL
    );

    $project = $this->createMock(NodeInterface::class);
    $project->method('uuid')->willReturn('project-uuid');

    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->willReturnCallback(
      static fn($id) => (string) $id === '7' ? $sender : $customer
    );
    $applicationStorage = $this->createMock(EntityStorageInterface::class);
    $applicationStorage->method('load')->willReturn($application);
    $nodeStorage = $this->createMock(EntityStorageInterface::class);
    $nodeStorage->method('load')->willReturn($project);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->willReturnMap([
      ['user', $userStorage],
      ['asu_application', $applicationStorage],
      ['node', $nodeStorage],
    ]);

    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->method('addError')->willReturnCallback(function ($message) use ($messenger) {
      $this->shownErrors[] = (string) $message;
      return $messenger;
    });

    $container = new ContainerBuilder();
    $container->set('messenger', $messenger);
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);

    $backendApi = $this->createMock(BackendApi::class);
    $backendApi->method('send')->willThrowException($exception);

    $queueFactory = $this->createMock(QueueFactory::class);
    $queueFactory->method('get')->willReturn($queue);

    $time = $this->createMock(TimeInterface::class);
    $subscriber = new ApplicationSubscriber(
      $this->createMock(LoggerInterface::class),
      $backendApi,
      $queueFactory,
      $entityTypeManager,
      $this->createMock(ErrorCodeService::class),
      $this->createMock(LanguageManager::class),
      $time,
      new ApplicationMessageManager(
        $entityTypeManager,
        $this->createMock(UserDataInterface::class),
        $this->createMock(StateInterface::class),
        $this->createMock(Connection::class),
        $time,
      ),
    );
    $subscriber->setStringTranslation($this->getStringTranslationStub());

    return $subscriber;
  }

}
