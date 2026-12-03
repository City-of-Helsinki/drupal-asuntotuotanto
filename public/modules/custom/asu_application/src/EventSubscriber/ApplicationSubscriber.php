<?php

namespace Drupal\asu_application\EventSubscriber;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManager;
use Drupal\Core\Messenger\MessengerTrait;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\asu_api\Api\BackendApi\BackendApi;
use Drupal\asu_api\Api\BackendApi\Request\CreateApplicationRequest;
use Drupal\asu_api\Api\BackendApi\Request\CreateUserRequest;
use Drupal\asu_api\Api\BackendApi\Request\SalesCreateApplicationRequest;
use Drupal\asu_api\ErrorCodeService;
use Drupal\asu_api\Exception\IllegalApplicationException;
use Drupal\asu_application\ApplicationMessageManager;
use Drupal\asu_application\Event\ApplicationEvent;
use Drupal\asu_application\Event\SalesApplicationEvent;
use GuzzleHttp\Exception\RequestException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Application subscriber.
 */
class ApplicationSubscriber implements EventSubscriberInterface {
  use MessengerTrait;
  use StringTranslationTrait;

  /**
   * Logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  private LoggerInterface $logger;

  /**
   * Backend api.
   *
   * @var Drupal\asu_api\Api\BackendApi\BackendApi
   */
  private BackendApi $backendApi;

  /**
   * Queueworker.
   *
   * @var Drupal\Core\Queue\QueueInterface
   */
  private QueueInterface $queue;

  /**
   * The entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The asu error service.
   *
   * @var \Drupal\asu_api\ErrorCodeService
   */
  protected $errorCodeService;

  /**
   * The language manager.
   *
   * @var \Drupal\Core\Language\LanguageManager
   */
  protected $languageManager;

  /**
   * The datetime.time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $timeService;

  /**
   * Message manager.
   *
   * @var \Drupal\asu_application\ApplicationMessageManager
   */
  private ApplicationMessageManager $messageManager;

  /**
   * Constructor.
   *
   * @param \Psr\Log\LoggerInterface $logger
   *   Logger.
   * @param \Drupal\asu_api\Api\BackendApi\BackendApi $backendApi
   *   Api manager.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   Queue factory.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   Entity type manager service.
   * @param \Drupal\asu_api\ErrorCodeService $error_code_service
   *   Asu error service.
   * @param \Drupal\Core\Language\LanguageManager $languageManager
   *   Language manager.
   * @param \Drupal\Component\Datetime\TimeInterface $time_service
   *   The datetime.time service.
   * @param \Drupal\asu_application\ApplicationMessageManager $message_manager
   *   Application message manager.
   */
  public function __construct(
    LoggerInterface $logger,
    BackendApi $backendApi,
    QueueFactory $queueFactory,
    EntityTypeManagerInterface $entity_type_manager,
    ErrorCodeService $error_code_service,
    LanguageManager $languageManager,
    TimeInterface $time_service,
    ApplicationMessageManager $message_manager,
  ) {
    $this->logger = $logger;
    $this->backendApi = $backendApi;
    $this->queue = $queueFactory->get('application_api_queue');
    $this->entityTypeManager = $entity_type_manager;
    $this->errorCodeService = $error_code_service;
    $this->languageManager = $languageManager;
    $this->timeService = $time_service;
    $this->messageManager = $message_manager;
  }

  /**
   * Get subscribed events.
   *
   * @return array
   *   The event names to listen to.
   */
  public static function getSubscribedEvents() {
    $events = [];
    $events[ApplicationEvent::EVENT_NAME][] = ['sendApplicationToBackend', 5];
    $events[SalesApplicationEvent::EVENT_NAME][] = [
      'salesSendApplicationToBackend',
      10,
    ];

    return $events;
  }

  /**
   * Sends application to backend.
   *
   * @param \Drupal\asu_application\Event\ApplicationEvent $applicationEvent
   *   Application event.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   */
  public function sendApplicationToBackend(ApplicationEvent $applicationEvent) {
    /** @var \Drupal\asu_application\Entity\Application $application */
    $application = $applicationEvent->getApplication();

    $project = $this->entityTypeManager->getStorage("node")->load($application->project_id->value);
    $user = $application->getOwner();

    try {
      $request = new CreateApplicationRequest(
        $user,
        $application,
        $project->uuid(),
      );

      $request->setSender($user);
      $response = $this->backendApi->send($request);
      $this->logger->notice('Django response application_uuid: @uuid', [
        '@uuid' => $response->getContent()['application_uuid'] ?? 'NULL',
      ]);
      $application->set('field_backend_id', $response->getContent()['application_uuid'] ?? NULL);

      $application->set('field_locked', 1);
      $application->set('error', NULL);
      $application->set('create_to_django', $this->timeService->getRequestTime());
      $application->save();

      try {
        $this->sendSubmissionConfirmationMails($application);
      }
      catch (\Throwable $e) {
        // phpcs:ignore DrupalPractice.Objects.GlobalDrupal
        \Drupal::logger('asu_application')->warning('Confirmation email was not sent for application @id: @err', [
          '@id' => $application->id(),
          '@err' => $e->getMessage(),
        ]);
      }

      // Clean sensitive data from application.
      $application->cleanSensitiveInformation();

      $this->logger->notice(
        'User sent an application to backend successfully'
      );

      $this->messenger()->addMessage(
      $this->t('Your application has been sent successfully.')
      );

    }
    catch (IllegalApplicationException $e) {
      $code = $e->getApiErrorCode();
      $errorCodeService = $this->errorCodeService;
      $langCode = $this->languageManager->getCurrentLanguage()->getId();
      $message = $errorCodeService->getErrorMessageByCode($code, $langCode);

      if ($message) {
        $this->messenger()->addError($message);
      }
      else {
        $this->logger->critical(
          'Unable to resolve error code @api_code for application @id: @error',
          [
            '@api_code' => $code,
            '@id' => $application->id(),
            '@error' => $this->describeException($e),
          ]
        );
        $message = 'Undefined exception while sending application';
        $this->messenger()->addError($this->t('Unfortunately we were unable to handle your application.'));
      }

      $application->set('error', $message);
      $application->save();

    }
    catch (\Exception $e) {
      $this->logger->critical('Exception while sending application of id @id: @error', [
        '@id' => $application->id(),
        '@error' => $this->describeException($e),
      ]);

      $application->set('error', 'Undefined exception while sending application');
      $application->save();

      $this->messenger()->addError($this->t('Unfortunately we were unable to handle your application.'));
      $this->queue->createItem($application->id());
    }
  }

  /**
   * Send application submission confirmations to resolved recipients.
   */
  private function sendSubmissionConfirmationMails($application): void {
    $recipients = $this->messageManager->resolveCustomerRecipients(
      $application,
      $this->extractCoApplicantEmail($application),
      $this->extractMainApplicantEmail($application),
    );
    if ($recipients === []) {
      return;
    }

    $projectName = $this->resolveSubmissionProjectName($application);
    /** @var \Drupal\Core\Mail\MailManagerInterface $mailManager */
    // phpcs:ignore DrupalPractice.Objects.GlobalDrupal
    $mailManager = \Drupal::service('plugin.manager.mail');
    $defaultLangcode = $this->languageManager->getDefaultLanguage()->getId();
    $params = $this->buildSubmissionMailParams($projectName);

    foreach ($recipients as $recipient) {
      $to = trim((string) ($recipient['mail'] ?? ''));
      if ($to === '') {
        continue;
      }

      $langcode = trim((string) ($recipient['langcode'] ?? '')) ?: $defaultLangcode;
      $result = $mailManager->mail('asu_application', 'application_submission', $to, $langcode, $params, NULL, TRUE);
      $this->logSubmissionMailResult($application->id(), $to, $langcode, (string) $params['subject'], $projectName, $result);
    }
  }

  /**
   * Resolve human-readable project name for submission email content.
   */
  private function resolveSubmissionProjectName($application): string {
    if ($application->hasField('project') && ($project = $application->get('project')->entity)) {
      return (string) $project->label();
    }

    if ($application->hasField('project_id')) {
      $nodeId = (int) ($application->get('project_id')->value ?? 0);
      if ($nodeId > 0) {
        // phpcs:ignore DrupalPractice.Objects.GlobalDrupal
        $node = \Drupal::entityTypeManager()->getStorage('node')->load($nodeId);
        if ($node) {
          return (string) $node->label();
        }
      }
    }

    return (string) $this->t('our project');
  }

  /**
   * Build parameter payload for application submission emails.
   */
  private function buildSubmissionMailParams(string $projectName): array {
    $messageLines = array_merge(
      $this->buildSubmissionMailSection('fi', $projectName),
      [
        '',
        '------------------------------------------------------------',
        '',
      ],
      $this->buildSubmissionMailSection('en', $projectName),
      [
        '',
        $this->t('This is an automated message – please do not reply to this email.'),
      ],
    );

    return [
      'subject' => $this->t('Kiitos hakemuksestasi / Thank you for your application'),
      'message_lines' => $messageLines,
    ];
  }

  /**
   * Build language-specific section for submission confirmation emails.
   */
  private function buildSubmissionMailSection(string $language, string $projectName): array {
    $isFinnish = $language === 'fi';

    return [
      $isFinnish
        ? $this->t('Kiitos - olemme vastaanottaneet hakemuksesi kohteeseemme @project_name.', ['@project_name' => $projectName])
        : $this->t('Thank you - we have received your application for @project_name.', ['@project_name' => $projectName]),
      '',
      $isFinnish
        ? $this->t('Hakemuksesi on voimassa koko rakennusajan.')
        : $this->t('Your application will remain valid throughout the construction period.'),
      '',
      $isFinnish
        ? $this->t('Arvonnan / huoneistojaon jälkeen voit tarkastaa oman sijoituksesi kirjautumalla kotisivuillemme:')
        : $this->t('After the lottery / apartment distribution, you can check your position by logging into our website:'),
      'asuntotuotanto.hel.fi.',
    ];
  }

  /**
   * Log mail send result for submission confirmations.
   */
  private function logSubmissionMailResult(
    int $applicationId,
    string $to,
    string $langcode,
    string $subject,
    string $projectName,
    array $result,
  ): void {
    $context = [
      '@id' => $applicationId,
      '@to' => $to,
      '@lang' => $langcode,
      '@subject' => $subject,
      '@project' => $projectName,
    ];

    if (!empty($result['result'])) {
      $this->logSubmissionMailWithLevel(
        'notice',
        'Confirmation email sent for application @id to @to (lang: @lang). Subject: @subject. Project: @project.',
        $context,
      );
      return;
    }

    $this->logSubmissionMailWithLevel(
      'warning',
      'Confirmation email FAILED (no exception) for application @id to @to (lang: @lang). Subject: @subject. Project: @project.',
      $context,
    );
  }

  /**
   * Write submission confirmation mail log entry with selected level.
   */
  private function logSubmissionMailWithLevel(string $level, string $message, array $context): void {
    // phpcs:ignore DrupalPractice.Objects.GlobalDrupal
    \Drupal::logger('asu_application')->log($level, $message, $context);
  }

  /**
   * Extract main applicant email from application field data.
   */
  private function extractMainApplicantEmail($application): string {
    if (!$application->hasField('main_applicant') || $application->get('main_applicant')->isEmpty()) {
      return '';
    }

    $values = (array) ($application->get('main_applicant')->first()?->getValue() ?? []);
    return trim((string) ($values['email'] ?? ''));
  }

  /**
   * Extract co-applicant email from application field data.
   */
  private function extractCoApplicantEmail($application): string {
    if (!$application->hasField('applicant') || $application->get('applicant')->isEmpty()) {
      return '';
    }

    $values = (array) ($application->get('applicant')->first()?->getValue() ?? []);
    return trim((string) ($values['email'] ?? ''));
  }

  /**
   * Sales person sends application for customer.
   */
  public function salesSendApplicationToBackend(SalesApplicationEvent $applicationEvent) {
    $entity_type = 'asu_application';
    $entity_id = $applicationEvent->getApplicationId();

    $sender = $this->entityTypeManager->getStorage("user")->load($applicationEvent->getSenderId());

    /** @var \Drupal\asu_application\Entity\Application $application */
    $application = $this->entityTypeManager
      ->getStorage($entity_type)
      ->load($entity_id);

    $project = $this->entityTypeManager->getStorage("node")->load($application->project_id->value);

    try {
      $request = new SalesCreateApplicationRequest(
        $sender,
        $application,
        $project->uuid(),
        $applicationEvent->isSubmittedLate(),
      );

      $customer = $this->entityTypeManager->getStorage("user")->load($application->getOwnerId());
      $accountData = [
        'first_name' => '',
        'last_name' => '',
        'date_of_birth' => '',
      ];

      if (empty($customer->field_backend_profile->value)) {
        $request = new CreateUserRequest(
          $customer,
          $accountData,
          'customer'
        );

        try {
          $response = $this->backendApi->send($request);
          $customer->field_backend_profile = $response->getProfileId();
          $customer->field_backend_password = $response->getPassword();
          $customer->save();
        }
        catch (\Exception $e) {
          $this->logger->emergency('Exception while creating user to backend for application @id: @error', [
            '@id' => $application->id(),
            '@error' => $this->describeException($e),
          ]);
        }
      }

      $request->setSender($sender);

      $response = $this->backendApi->send($request);
      $application->set('field_backend_id', $response->getContent()['application_uuid'] ?? NULL);
      $this->logger->notice(
       'Sales sent application to backend successfully'
      );

      $application->set('field_locked', 1);
      $application->set('error', NULL);
      $application->set('create_to_django', $this->timeService->getRequestTime());
      $application->save();
      // Clean sensitive data from application.
      $application->cleanSensitiveInformation();
      $this->messenger()->addMessage(
        $this->t('The application has been submitted successfully.')
      );

    }
    catch (IllegalApplicationException $e) {
      $code = $e->getApiErrorCode();

      $this->logger->info('Illegal application error with code @api_code for application @id: @error', [
        '@api_code' => $code,
        '@id' => $application->id(),
        '@error' => $this->describeException($e),
      ]);

      $errorCodeService = $this->errorCodeService;
      $langCode = $this->languageManager->getCurrentLanguage()->getId();
      $message = $errorCodeService->getErrorMessageByCode($code, $langCode);

      if ($message) {
        $this->messenger()->addError($message);
      }
      else {
        $this->logger->critical('Unable to resolve error code @api_code for application @id: @error', [
          '@api_code' => $code,
          '@id' => $application->id(),
          '@error' => $this->describeException($e),
        ]);
        $message = "Illegal application error while creating application. Unable to resolve error code.";
        $this->messenger()->addError($message);
      }
      $application->set('error', $message);
      $application->save();
    }
    catch (\Exception $e) {
      $this->logger->critical('Exception while sending application @id: @error', [
        '@id' => $application->id(),
        '@error' => $this->describeException($e),
      ]);

      $message = 'Unexpected exception while sending application. ';
      $application->set('error', $message);
      $application->save();

      $this->messenger()->addError(
        $this->t('The application could not be sent to the backend. Try again later.')
      );
      $this->queue->createItem($application->id());
    }

  }

  /**
   * Describe an exception for logs without its message.
   *
   * Backend error messages may echo applicant data such as the personal
   * identity code, so only class, code and HTTP status are returned.
   *
   * @param \Throwable $e
   *   The exception.
   *
   * @return string
   *   Exception class, code and HTTP status when available.
   */
  private function describeException(\Throwable $e): string {
    $description = sprintf('%s (code %s)', get_class($e), $e->getCode());
    if ($e instanceof RequestException && $e->getResponse()) {
      $description .= sprintf(', HTTP status %s', $e->getResponse()->getStatusCode());
    }
    return $description;
  }

}
