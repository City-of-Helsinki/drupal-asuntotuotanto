<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_application\Kernel;

use Drupal\asu_api\Api\BackendApi\Request\UserRequest;
use Drupal\asu_api\Api\BackendApi\Response\UserResponse;
use Drupal\asu_application\Plugin\Field\FieldWidget\MainApplicantWidget;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests main applicant widget default values.
 *
 * @group asu_application
 *
 * @coversDefaultClass \Drupal\asu_application\Plugin\Field\FieldWidget\MainApplicantWidget
 */
final class MainApplicantWidgetTest extends KernelTestBase {

  use ApplicantWidgetKernelTestTrait;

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
    'datetime',
    'asu_api',
    'asu_application',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpApplicantWidgetKernel();
  }

  /**
   * Prefills from application owner when a salesperson opens the form.
   *
   * - Application owner is a customer with empty main_applicant values.
   * - Current user is a salesperson (no customer role).
   * - Backend UserRequest targets the owner and authenticates as the owner
   *   (Django ProfileViewSet only allows reading one's own profile).
   * - Widget default values come from the owner profile.
   */
  public function testPrefillsOwnerDataWhenSalespersonOpensApplication(): void {
    $owner = $this->createUserWithRoles(['customer'], 'owner-customer');
    $salesperson = $this->createUserWithRoles([], 'sales-user');
    $this->container->get('current_user')->setAccount($owner);

    $application = $this->createHitasApplication($owner);

    $this->container->get('current_user')->setAccount($salesperson);

    $ownerProfile = $this->sampleUserInformation('Maija', 'Meikalainen');
    $this->expectBackendUserInformationForAccount($owner, $ownerProfile);

    $element = $this->buildWidgetElement($application);

    $this->assertSame('Maija', $element['first_name']['#default_value']);
    $this->assertSame('Meikalainen', $element['last_name']['#default_value']);
    $this->assertSame('Testikatu 1', $element['address']['#default_value']);
    $this->assertSame('00100', $element['postal_code']['#default_value']);
    $this->assertSame('Helsinki', $element['city']['#default_value']);
    $this->assertSame('0401234567', $element['phone']['#default_value']);
    $this->assertSame('maija@example.com', $element['email']['#default_value']);
  }

  /**
   * Prefills from application owner when an admin opens the edit form.
   *
   * - Application owner is a customer with empty main_applicant values.
   * - Current user is an administrator without customer role.
   * - Backend request authenticates as the owner, not the admin.
   * - Widget default values come from the owner profile.
   */
  public function testPrefillsOwnerDataWhenAdminOpensApplication(): void {
    $owner = $this->createUserWithRoles(['customer'], 'owner-for-admin');
    $admin = $this->createUserWithRoles([], 'admin-editor');
    $this->container->get('current_user')->setAccount($owner);

    $application = $this->createHitasApplication($owner);

    $this->container->get('current_user')->setAccount($admin);

    $ownerProfile = $this->sampleUserInformation('Aino', 'Asukas');
    $this->expectBackendUserInformationForAccount($owner, $ownerProfile);

    $element = $this->buildWidgetElement($application);

    $this->assertSame('Aino', $element['first_name']['#default_value']);
    $this->assertSame('Asukas', $element['last_name']['#default_value']);
    $this->assertSame('aino@example.com', $element['email']['#default_value']);
  }

  /**
   * Prefills from the current customer when they open their own application.
   *
   * - Current user owns the application and has the customer role.
   * - Backend profile for the current user is returned.
   * - Widget default values come from that profile.
   */
  public function testPrefillsCurrentCustomerWhenOwnerOpensApplication(): void {
    $owner = $this->createUserWithRoles(['customer'], 'owner-self');
    $this->container->get('current_user')->setAccount($owner);

    $application = $this->createHitasApplication($owner);

    $ownerProfile = $this->sampleUserInformation('Pekka', 'Asiakas');
    $this->expectBackendUserInformation($ownerProfile);

    $element = $this->buildWidgetElement($application);

    $this->assertSame('Pekka', $element['first_name']['#default_value']);
    $this->assertSame('Asiakas', $element['last_name']['#default_value']);
    $this->assertSame('pekka@example.com', $element['email']['#default_value']);
  }

  /**
   * Stored main_applicant values take precedence over backend profile data.
   *
   * - Application already has main_applicant first/last name stored.
   * - Backend would return different values.
   * - Widget keeps the stored values.
   */
  public function testStoredValuesTakePrecedenceOverBackendProfile(): void {
    $owner = $this->createUserWithRoles(['customer'], 'owner-stored');
    $this->container->get('current_user')->setAccount($owner);

    $application = $this->createHitasApplication($owner, [
      'main_applicant' => [
        [
          'first_name' => 'Stored',
          'last_name' => 'Name',
          'date_of_birth' => '1985-05-05',
          'personal_id' => 'A1234',
          'address' => 'Stored Street 2',
          'postal_code' => '00200',
          'city' => 'Espoo',
          'phone' => '0501112222',
          'email' => 'stored@example.com',
        ],
      ],
    ]);

    $this->expectBackendUserInformation(
      $this->sampleUserInformation('Backend', 'Profile')
    );

    $element = $this->buildWidgetElement($application);

    $this->assertSame('Stored', $element['first_name']['#default_value']);
    $this->assertSame('Name', $element['last_name']['#default_value']);
    $this->assertSame('stored@example.com', $element['email']['#default_value']);
  }

  /**
   * Backend fetch failure still returns a form element array.
   *
   * - Salesperson opens a customer-owned application.
   * - Backend API throws while loading the owner profile.
   * - formElement returns a render array, not a Response.
   * - Default values stay empty when the profile cannot be loaded.
   */
  public function testBackendFailureStillReturnsFormElementArray(): void {
    $owner = $this->createUserWithRoles(['customer'], 'owner-api-fail');
    $salesperson = $this->createUserWithRoles([], 'sales-api-fail');
    $this->container->get('current_user')->setAccount($owner);

    $application = $this->createHitasApplication($owner);

    $this->container->get('current_user')->setAccount($salesperson);
    $this->backendApi->expects($this->once())
      ->method('send')
      ->willThrowException(new \Exception('Backend unavailable'));

    $element = $this->buildWidgetElement($application);

    $this->assertIsArray($element);
    $this->assertArrayHasKey('first_name', $element);
    $this->assertArrayHasKey('#default_value', $element['first_name']);
    $this->assertNull($element['first_name']['#default_value']);
    $this->assertNull($element['last_name']['#default_value']);
    $this->assertNull($element['email']['#default_value']);
  }

  /**
   * Stored date of birth and tail are shown as one required HETU field.
   *
   * - main_applicant stores date_of_birth + personal_id (marker + tail).
   * - Widget renders national_identification_number with the joined code.
   * - The separate date_of_birth and personal_id inputs are not rendered.
   */
  public function testRendersSingleHetuFieldFromStoredValues(): void {
    $owner = $this->createUserWithRoles(['customer'], 'owner-hetu');
    $this->container->get('current_user')->setAccount($owner);

    $application = $this->createHitasApplication($owner, [
      'main_applicant' => [
        [
          'first_name' => 'Stored',
          'last_name' => 'Name',
          'date_of_birth' => '1985-05-05',
          'personal_id' => '-1235',
        ],
      ],
    ]);
    $this->expectBackendUserInformation($this->sampleUserInformation('Backend', 'Profile'));

    $element = $this->buildWidgetElement($application);

    $hetu = $element['national_identification_number'];
    $this->assertSame('textfield', $hetu['#type']);
    $this->assertSame('050585-1235', $hetu['#default_value']);
    $this->assertTrue($hetu['#required']);
    $this->assertSame(11, $hetu['#maxlength']);
    $this->assertArrayNotHasKey('date_of_birth', $element);
    $this->assertArrayNotHasKey('personal_id', $element);
  }

  /**
   * Legacy four character tails are joined with the marker from the date.
   */
  public function testRendersHetuFromLegacyFourCharacterTail(): void {
    $owner = $this->createUserWithRoles(['customer'], 'owner-legacy');
    $this->container->get('current_user')->setAccount($owner);

    $application = $this->createHitasApplication($owner, [
      'main_applicant' => [
        [
          'first_name' => 'Legacy',
          'last_name' => 'Tail',
          'date_of_birth' => '1985-05-05',
          'personal_id' => '1235',
        ],
      ],
    ]);
    $this->expectBackendUserInformation($this->sampleUserInformation('Backend', 'Profile'));

    $element = $this->buildWidgetElement($application);

    $this->assertSame('050585-1235', $element['national_identification_number']['#default_value']);
  }

  /**
   * Without stored values the HETU field starts empty.
   *
   * The Backend profile has a date of birth but no full HETU, so a partial
   * value must not be prefilled.
   */
  public function testHetuFieldIsEmptyWithoutStoredValues(): void {
    $owner = $this->createUserWithRoles(['customer'], 'owner-empty-hetu');
    $this->container->get('current_user')->setAccount($owner);

    $application = $this->createHitasApplication($owner);
    $this->expectBackendUserInformation($this->sampleUserInformation('Pekka', 'Asiakas'));

    $element = $this->buildWidgetElement($application);

    $this->assertArrayHasKey('national_identification_number', $element);
    $this->assertEmpty($element['national_identification_number']['#default_value']);
  }

  /**
   * Build main_applicant widget form element.
   *
   * @param \Drupal\asu_application\Entity\Application $application
   *   Application entity.
   *
   * @return array
   *   Widget form element.
   */
  private function buildWidgetElement($application): array {
    return $this->buildApplicantFieldWidgetElement(
      $application,
      'main_applicant',
      MainApplicantWidget::class,
      'asu_main_applicant_widget',
      'asu_main_applicant',
    );
  }

  /**
   * Expect BackendApi::send for a UserRequest of/as the given account.
   *
   * @param \Drupal\user\Entity\User $account
   *   Profile owner that must be both request target and sender.
   * @param array $userInformation
   *   Profile data returned by UserResponse.
   */
  private function expectBackendUserInformationForAccount($account, array $userInformation): void {
    $response = $this->createMock(UserResponse::class);
    $response->method('getUserInformation')->willReturn($userInformation);
    $accountId = (int) $account->id();

    $this->backendApi->expects($this->once())
      ->method('send')
      ->with($this->callback(static function ($request) use ($accountId): bool {
        if (!$request instanceof UserRequest) {
          return FALSE;
        }
        $user = $request->getUser();
        $sender = $request->getSender();
        return $user && $sender
          && (int) $user->id() === $accountId
          && (int) $sender->id() === $accountId;
      }))
      ->willReturn($response);
  }

}
