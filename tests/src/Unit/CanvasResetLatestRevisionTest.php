<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas_override\Controller\CanvasResetController;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Language\Language;
use Drupal\node\NodeInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\workspaces\WorkspaceInterface;
use Drupal\workspaces\WorkspaceManagerInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which revision a Canvas layout reset applies to.
 *
 * @coversDefaultClass \Drupal\canvas_override\Controller\CanvasResetController
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasResetLatestRevisionTest extends UnitTestCase {

  /**
   * Sets a node storage whose latest revision is the given one.
   */
  protected function setStorage(int $latest_id, ?NodeInterface $latest): void {
    $storage = $this->createMock(RevisionableStorageInterface::class);
    $storage->method('getLatestRevisionId')->willReturn($latest_id);
    $storage->method('loadRevision')->with($latest_id)->willReturn($latest);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('node')->willReturn($storage);
    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entity_type_manager);
    \Drupal::setContainer($container);
  }

  /**
   * Creates a node revision mock.
   */
  protected function createRevision(int $revision_id, string $langcode = 'en', array $translations = []): NodeInterface {
    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn(7);
    $node->method('isNew')->willReturn(FALSE);
    $node->method('getRevisionId')->willReturn($revision_id);
    $node->method('language')->willReturn(new Language(['id' => $langcode]));
    $node->method('hasTranslation')->willReturnCallback(static fn (string $l): bool => isset($translations[$l]));
    $node->method('getTranslation')->willReturnCallback(static fn (string $l): NodeInterface => $translations[$l]);
    return $node;
  }

  /**
   * The routed node is used when it is the latest revision.
   *
   * @covers ::latestRevision
   */
  public function testDefaultIsLatest(): void {
    $node = $this->createRevision(10);
    $this->setStorage(10, NULL);
    $this->assertSame($node, CanvasResetController::latestRevision($node));
  }

  /**
   * A pending draft gets the reset, in the routed node's language.
   *
   * @covers ::latestRevision
   */
  public function testPendingDraft(): void {
    $draft_fr = $this->createRevision(12, 'fr');
    $draft = $this->createRevision(12, 'en', ['fr' => $draft_fr]);
    $this->setStorage(12, $draft);

    $this->assertSame($draft, CanvasResetController::latestRevision($this->createRevision(10)));
    $this->assertSame($draft_fr, CanvasResetController::latestRevision($this->createRevision(10, 'fr')));
  }

  /**
   * Gives a revision a workspace and sets the active workspace.
   */
  protected function setWorkspaces(NodeInterface $revision, ?string $revision_workspace, ?string $active): void {
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('__get')->with('target_id')->willReturn($revision_workspace);
    $revision->method('hasField')->with('workspace')->willReturn(TRUE);
    $revision->method('get')->with('workspace')->willReturn($field);
    $manager = $this->createMock(WorkspaceManagerInterface::class);
    $manager->method('hasActiveWorkspace')->willReturn($active !== NULL);
    if ($active !== NULL) {
      $workspace = $this->createMock(WorkspaceInterface::class);
      $workspace->method('id')->willReturn($active);
      $manager->method('getActiveWorkspace')->willReturn($workspace);
    }
    \Drupal::getContainer()->set('workspaces.manager', $manager);
  }

  /**
   * A latest revision from another workspace is not reset from Live.
   *
   * @covers ::latestRevision
   */
  public function testOtherWorkspaceFromLive(): void {
    $stage = $this->createRevision(12);
    $this->setStorage(12, $stage);
    $this->setWorkspaces($stage, 'stage', NULL);

    $node = $this->createRevision(10);
    $this->assertSame($node, CanvasResetController::latestRevision($node));
  }

  /**
   * A Live draft is reset from Live when Workspaces is on.
   *
   * @covers ::latestRevision
   */
  public function testLiveDraftWithWorkspaces(): void {
    $draft = $this->createRevision(12);
    $this->setStorage(12, $draft);
    $this->setWorkspaces($draft, NULL, NULL);

    $this->assertSame($draft, CanvasResetController::latestRevision($this->createRevision(10)));
  }

  /**
   * A latest revision from another workspace is not reset from a workspace.
   *
   * @covers ::latestRevision
   */
  public function testOtherWorkspaceFromWorkspace(): void {
    $dev = $this->createRevision(12);
    $this->setStorage(12, $dev);
    $this->setWorkspaces($dev, 'dev', 'stage');

    $node = $this->createRevision(10);
    $this->assertSame($node, CanvasResetController::latestRevision($node));
  }

}
