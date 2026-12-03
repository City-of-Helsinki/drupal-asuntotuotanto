<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_application\Unit;

use Drupal\asu_application\Form\ApplicationForm;
use Drupal\Core\Form\FormState;
use Drupal\Tests\UnitTestCase;

/**
 * Tests applicant field validation of the application form.
 *
 * @group asu_application
 *
 * @coversDefaultClass \Drupal\asu_application\Form\ApplicationForm
 */
final class ApplicationFormValidateApplicantTest extends UnitTestCase {

  /**
   * Runs the private validateApplicant() for both applicants.
   *
   * @param array $main
   *   Main applicant values.
   * @param array|null $additional
   *   Additional applicant values, or NULL to skip.
   *
   * @return array
   *   Errors keyed by element name, as strings.
   */
  private function validate(array $main, ?array $additional = NULL): array {
    $form = new \ReflectionClass(ApplicationForm::class);
    $instance = $form->newInstanceWithoutConstructor();
    $instance->setStringTranslation($this->getStringTranslationStub());
    $method = $form->getMethod('validateApplicant');

    $titles = [];
    foreach (['first_name' => 'First name', 'postal_code' => 'Postal code'] as $field => $title) {
      $titles[$field] = ['#title' => $title];
    }
    $build = [
      'main_applicant' => ['widget' => [$titles]],
      'applicant' => ['widget' => [$titles]],
    ];
    $formState = new FormState();
    $method->invoke($instance, $build, $formState, 'main_applicant', $main);
    if ($additional !== NULL) {
      $method->invoke($instance, $build, $formState, 'applicant', $additional);
    }
    return array_map('strval', $formState->getErrors());
  }

  /**
   * Errors of both applicants are kept and attached to their own elements.
   *
   * @covers ::validateApplicant
   */
  public function testErrorsAreKeptPerApplicant(): void {
    $empty = ['first_name' => '', 'postal_code' => '0010', 'national_identification_number' => ''];

    $errors = $this->validate($empty, $empty + ['has_additional_applicant' => '1']);

    $this->assertSame([
      'main_applicant][0][first_name' => 'Field First name cannot be empty',
      'main_applicant][0][postal_code' => 'Check Postal code',
      'main_applicant][0][national_identification_number' => 'Field Personal identity code cannot be empty',
      'applicant][0][first_name' => 'Additional applicant field First name cannot be empty',
      'applicant][0][postal_code' => 'Check additional applicant Postal code',
      'applicant][0][national_identification_number' => 'Additional applicant field Personal identity code cannot be empty',
    ], $errors);
  }

  /**
   * Valid values give no errors; a bad HETU gives the specific HETU error.
   *
   * @covers ::validateApplicant
   */
  public function testValidValuesAndHetuErrors(): void {
    $valid = ['first_name' => 'Maija', 'postal_code' => '00100', 'national_identification_number' => '131052-308T'];
    $this->assertSame([], $this->validate($valid));

    $errors = $this->validate(['national_identification_number' => '131052-308S'] + $valid);
    $this->assertSame(
      ['main_applicant][0][national_identification_number' => 'The check character of the personal identity code does not match. Check the personal identity code.'],
      $errors
    );
  }

}
