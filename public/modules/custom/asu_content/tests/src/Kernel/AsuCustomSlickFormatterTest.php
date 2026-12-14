<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_content\Kernel;

use Drupal\asu_content\Plugin\Field\FieldFormatter\AsuCustomSlickFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\File\FileSystemInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;

/**
 * Tests the apartment gallery formatter with broken references.
 *
 * @group asu_content
 */
final class AsuCustomSlickFormatterTest extends KernelTestBase {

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
    'image',
    'computed_field_plugin',
    'asu_content',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installConfig(['node', 'field', 'image', 'system']);
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);

    NodeType::create(['type' => 'apartment', 'name' => 'Apartment'])->save();
    NodeType::create(['type' => 'project', 'name' => 'Project'])->save();

    $this->createImageField('field_images', 'apartment', -1);
    $this->createImageField('field_floorplan', 'apartment', 1);
    $this->createImageField('field_shared_apartment_images', 'project', -1);

    FieldStorageConfig::create([
      'field_name' => 'field_apartments',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'cardinality' => -1,
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_apartments',
      'entity_type' => 'node',
      'bundle' => 'project',
      'label' => 'Apartments',
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_apartment_count',
      'entity_type' => 'node',
      'type' => 'integer',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_apartment_count',
      'entity_type' => 'node',
      'bundle' => 'project',
      'label' => 'Apartment count',
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_apartment_state_of_sale',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_apartment_state_of_sale',
      'entity_type' => 'node',
      'bundle' => 'apartment',
      'label' => 'State of sale',
    ])->save();
  }

  /**
   * A floorplan whose file entity was deleted must not crash the page.
   *
   * The formatter marks combined items as loaded; a dangling target_id then
   * reaches EntityReferenceFormatterBase::checkAccess() as NULL (TypeError).
   */
  public function testDeletedFloorplanFileIsSkipped(): void {
    $floorplan = $this->createImageFile('floorplan.png');

    $apartment = Node::create([
      'type' => 'apartment',
      'title' => 'Länsisatamankatu 41 A1',
      'status' => 1,
      'field_floorplan' => [['target_id' => $floorplan->id()]],
    ]);
    $apartment->save();

    Node::create([
      'type' => 'project',
      'title' => 'Project',
      'status' => 1,
      'field_apartments' => [['target_id' => $apartment->id()]],
    ])->save();

    $floorplan->delete();
    \Drupal::entityTypeManager()->getStorage('node')->resetCache();
    $apartment = Node::load($apartment->id());
    $this->assertFalse($apartment->get('field_floorplan')->isEmpty(), 'Floorplan target_id is left dangling.');

    $items = $apartment->get('field_images');
    $this->assertSame([], $this->createFormatter($items)->viewElements($items, 'fi'));
  }

  /**
   * Valid images are kept, deleted ones dropped, alt numbering stays gapless.
   */
  public function testValidImagesKeptWhenFloorplanDeleted(): void {
    $floorplan = $this->createImageFile('floorplan.png');
    $image = $this->createImageFile('image.png');

    $apartment = Node::create([
      'type' => 'apartment',
      'title' => 'Länsisatamankatu 41 A1',
      'status' => 1,
      'field_floorplan' => [['target_id' => $floorplan->id()]],
      'field_images' => [['target_id' => $image->id()]],
    ]);
    $apartment->save();

    $floorplan->delete();
    \Drupal::entityTypeManager()->getStorage('node')->resetCache();
    $apartment = Node::load($apartment->id());

    $items = $apartment->get('field_images');
    try {
      $this->createFormatter($items)->viewElements($items, 'fi');
    }
    catch (\Error) {
      // Slick/Blazy services are absent; the items are set before rendering.
    }

    $values = $items->getValue();
    $this->assertCount(1, $values);
    $this->assertEquals($image->id(), $values[0]['target_id']);
    $this->assertSame('Länsisatamankatu 41 A1, kuva 1', $values[0]['alt']);
  }

  /**
   * An apartment that no project references must not crash the page.
   */
  public function testApartmentWithoutProjectRenders(): void {
    $apartment = Node::create([
      'type' => 'apartment',
      'title' => 'Orphan apartment',
      'status' => 1,
    ]);
    $apartment->save();

    $items = $apartment->get('field_images');
    $this->assertSame([], $this->createFormatter($items)->viewElements($items, 'fi'));
  }

  /**
   * Builds the formatter without Slick/Blazy services.
   *
   * Only the field definition is needed for the code paths under test.
   */
  private function createFormatter(FieldItemListInterface $items): AsuCustomSlickFormatter {
    $formatter = (new \ReflectionClass(AsuCustomSlickFormatter::class))->newInstanceWithoutConstructor();
    $property = new \ReflectionProperty(FormatterBase::class, 'fieldDefinition');
    $property->setValue($formatter, $items->getFieldDefinition());
    return $formatter;
  }

  /**
   * Creates an image field on a node bundle.
   */
  private function createImageField(string $field_name, string $bundle, int $cardinality): void {
    if (!FieldStorageConfig::loadByName('node', $field_name)) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'type' => 'image',
        'cardinality' => $cardinality,
        'settings' => [
          'target_type' => 'file',
          'uri_scheme' => 'public',
        ],
      ])->save();
    }

    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => 'node',
      'bundle' => $bundle,
      'label' => $field_name,
    ])->save();
  }

  /**
   * Creates a permanent image file entity with a real URI.
   */
  private function createImageFile(string $filename): File {
    $directory = 'public://asu_slick_formatter_test';
    \Drupal::service('file_system')->prepareDirectory(
      $directory,
      FileSystemInterface::CREATE_DIRECTORY
    );
    file_put_contents(
      \Drupal::service('file_system')->realpath($directory) . '/' . $filename,
      base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==')
    );

    $file = File::create([
      'uri' => $directory . '/' . $filename,
      'filename' => $filename,
      'status' => 1,
    ]);
    $file->save();
    return $file;
  }

}
