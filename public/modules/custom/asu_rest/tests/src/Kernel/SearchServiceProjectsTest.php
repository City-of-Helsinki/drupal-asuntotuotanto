<?php

declare(strict_types=1);

namespace Drupal\Tests\asu_rest\Kernel;

use Drupal\node\Entity\Node;

/**
 * Tests project search behavior in the search service.
 *
 * @group asu_rest
 */
final class SearchServiceProjectsTest extends SearchServiceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSearchTestContentModel();
    $this->createStateOfSaleVocabularyWithSoldTerm();
    $this->installNodeSchemaAndConfig();
    $this->createAndLoginUser();
    $this->initSearchService();
  }

  /**
   * Tests that searchProjects returns all projects when no filters are applied.
   */
  public function testSearchProjectsReturnsAllProjectsWhenNoFilters(): void {
    $projectOne = $this->createProject('Project One');
    $projectTwo = $this->createProject('Project Two');

    $result = $this->searchService->searchProjects([], 0, 1000);

    $this->assertSame(2, $result['total']);
    $this->assertCount(2, $result['items']);
    $expectedUuids = [$projectOne->uuid(), $projectTwo->uuid()];
    $actualUuids = array_map(
      static fn (Node $project) => $project->uuid(),
      $result['items']
    );
    sort($expectedUuids);
    sort($actualUuids);
    $this->assertSame($expectedUuids, $actualUuids);
  }

  /**
   * Tests that archived projects are excluded when no filters are applied.
   */
  public function testSearchProjectsExcludesArchivedProjectsByDefault(): void {
    $activeProject = $this->createProject('Active Project', FALSE);
    $this->createProject('Archived Project', TRUE);

    $result = $this->searchService->searchProjects([], 0, 1000);

    $this->assertSame(1, $result['total']);
    $this->assertCount(1, $result['items']);

    $this->assertSame($activeProject->uuid(), $result['items'][0]->uuid());
  }

  /**
   * Tests that include_archived=true includes archived projects.
   */
  public function testSearchProjectsIncludesArchivedProjectsWhenRequested(): void {
    $activeProject = $this->createProject('Active Project', FALSE);
    $archivedProject = $this->createProject('Archived Project', TRUE);

    $result = $this->searchService->searchProjects(['include_archived' => 'true'], 0, 1000);

    $this->assertSame(2, $result['total']);
    $this->assertCount(2, $result['items']);

    $expectedUuids = [$activeProject->uuid(), $archivedProject->uuid()];
    $actualUuids = array_map(
      static fn (Node $project) => $project->uuid(),
      $result['items']
    );
    sort($expectedUuids);
    sort($actualUuids);
    $this->assertSame($expectedUuids, $actualUuids);
  }

  /**
   * Tests that archived_only=true returns only archived projects.
   */
  public function testSearchProjectsReturnsOnlyArchivedProjectsWhenRequested(): void {
    $this->createProject('Active Project', FALSE);
    $archivedProject = $this->createProject('Archived Project', TRUE);

    $result = $this->searchService->searchProjects(['archived_only' => 'true'], 0, 1000);

    $this->assertSame(1, $result['total']);
    $this->assertCount(1, $result['items']);
    $this->assertSame($archivedProject->uuid(), $result['items'][0]->uuid());
  }

  /**
   * Tests that archived_only=true has priority over include_archived.
   */
  public function testSearchProjectsArchivedOnlyHasPriorityOverIncludeArchived(): void {
    $this->createProject('Active Project', FALSE);
    $archivedProject = $this->createProject('Archived Project', TRUE);

    $withIncludeArchived = $this->searchService->searchProjects([
      'archived_only' => 'true',
      'include_archived' => 'true',
    ], 0, 1000);
    $withExcludeArchived = $this->searchService->searchProjects([
      'archived_only' => 'true',
      'include_archived' => 'false',
    ], 0, 1000);

    $this->assertSame(1, $withIncludeArchived['total']);
    $this->assertCount(1, $withIncludeArchived['items']);
    $this->assertSame($archivedProject->uuid(), $withIncludeArchived['items'][0]->uuid());

    $this->assertSame(1, $withExcludeArchived['total']);
    $this->assertCount(1, $withExcludeArchived['items']);
    $this->assertSame($archivedProject->uuid(), $withExcludeArchived['items'][0]->uuid());
  }

  /**
   * Tests pagination and total count for archived_only=true.
   */
  public function testSearchProjectsPaginationAndCountForArchivedOnly(): void {
    $this->createProject('Active Project', FALSE);
    $this->createProject('Archived Project 1', TRUE);
    $this->createProject('Archived Project 2', TRUE);
    $this->createProject('Archived Project 3', TRUE);

    $result = $this->searchService->searchProjects(['archived_only' => 'true'], 1, 1);

    $this->assertSame(3, $result['total']);
    $this->assertCount(1, $result['items']);
    $this->assertSame('1', (string) $result['items'][0]->get('field_archived')->value);
  }

  /**
   * Tests that searchProjects filters results by project UUID.
   */
  public function testSearchProjectsFiltersByProjectUuid(): void {
    $projectOne = $this->createProject('Project One');
    $this->createProject('Project Two');

    $result = $this->searchService->searchProjects(
      ['project_uuid' => $projectOne->uuid()],
      0,
      1000
    );

    $this->assertSame(1, $result['total']);
    $this->assertCount(1, $result['items']);
    $this->assertSame($projectOne->uuid(), $result['items'][0]->uuid());
  }

  /**
   * Tests that searchProjects accepts hyphenated project-uuid parameter.
   */
  public function testSearchProjectsFiltersByProjectUuidHyphenated(): void {
    $projectOne = $this->createProject('Project One');
    $this->createProject('Project Two');

    $result = $this->searchService->searchProjects(
      ['project-uuid' => $projectOne->uuid()],
      0,
      1000
    );

    $this->assertSame(1, $result['total']);
    $this->assertCount(1, $result['items']);
    $this->assertSame($projectOne->uuid(), $result['items'][0]->uuid());
  }

  /**
   * Creates a project node for testing.
   *
   * @param string $title
   *   The project title.
   * @param bool $archived
   *   Whether the project should be archived.
   *
   * @return \Drupal\node\Entity\Node
   *   The created project node.
   */
  private function createProject(string $title, bool $archived = FALSE): Node {
    return $this->createContentNode('project', $title, [
      'field_archived' => $archived ? 1 : 0,
      'field_state_of_sale' => [
        ['target_id' => 'sold'],
      ],
    ]);
  }

}
