<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas_override\Hook\CanvasOverrideHooks;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Cache\Cache;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests the view modes the per-content layout renders in.
 *
 * @coversDefaultClass \Drupal\canvas_override\Hook\CanvasOverrideHooks
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasOverrideEntityViewAlterTest extends UnitTestCase {

  /**
   * View modes and settings where the layout field must not render.
   *
   * @return array<string, array{string, bool}>
   *   The view mode and whether Canvas Override is on for the content type.
   */
  public static function providerLayoutDropped(): array {
    return [
      'teaser, override on' => ['teaser', TRUE],
      'search result, override on' => ['search_result', TRUE],
      'teaser, override off' => ['teaser', FALSE],
      'full, override off' => ['full', FALSE],
    ];
  }

  /**
   * The layout field is dropped outside the full view, or when turned off.
   *
   * @covers ::entityViewAlter
   */
  #[DataProvider('providerLayoutDropped')]
  public function testLayoutDropped(string $view_mode, bool $enabled): void {
    require_once dirname(__DIR__, 3) . '/canvas_override.module';

    $node_type = $this->createMock(NodeTypeInterface::class);
    $node_type->method('getThirdPartySetting')->willReturn($enabled);
    $node_type->method('getCacheTags')->willReturn(['config:node.type.blog']);
    $node_type->method('getCacheContexts')->willReturn([]);
    $node_type->method('getCacheMaxAge')->willReturn(Cache::PERMANENT);
    $node_type_storage = $this->createMock(EntityStorageInterface::class);
    $node_type_storage->method('load')->willReturn($node_type);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturn($node_type_storage);

    $node = $this->createMock(NodeInterface::class);
    $node->method('bundle')->willReturn('blog');
    $node->method('hasField')->willReturn(TRUE);

    $hooks = new CanvasOverrideHooks(
      $entity_type_manager,
      $this->createMock(RouteMatchInterface::class),
      $this->createMock(MessengerInterface::class),
      NULL,
      new RequestStack(),
      $this->createMock(CsrfTokenGenerator::class),
    );

    $build = [
      '#view_mode' => $view_mode,
      'title' => ['#markup' => 'Title'],
      CANVAS_OVERRIDE_FIELD_NAME => ['#markup' => 'The whole page layout'],
    ];
    $hooks->entityViewAlter($build, $node, $this->createMock(EntityViewDisplayInterface::class));

    $this->assertArrayNotHasKey(CANVAS_OVERRIDE_FIELD_NAME, $build);
    $this->assertSame(['#markup' => 'Title'], $build['title']);
    $this->assertContains('config:node.type.blog', $build['#cache']['tags']);
  }

  /**
   * Builds the hooks service and a node for the view tests.
   *
   * @return array{\Drupal\canvas_override\Hook\CanvasOverrideHooks, \Drupal\node\NodeInterface}
   *   The hooks service and a node with an empty layout.
   */
  protected function hooksAndNode(bool $enabled): array {
    require_once dirname(__DIR__, 3) . '/canvas_override.module';

    $node_type = $this->createMock(NodeTypeInterface::class);
    $node_type->method('getThirdPartySetting')->willReturn($enabled);
    $node_type->method('getCacheTags')->willReturn(['config:node.type.blog']);
    $node_type->method('getCacheContexts')->willReturn([]);
    $node_type->method('getCacheMaxAge')->willReturn(Cache::PERMANENT);
    $node_type_storage = $this->createMock(EntityStorageInterface::class);
    $node_type_storage->method('load')->willReturn($node_type);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturn($node_type_storage);

    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('isEmpty')->willReturn(TRUE);
    $node = $this->createMock(NodeInterface::class);
    $node->method('bundle')->willReturn('blog');
    $node->method('hasField')->willReturn(TRUE);
    $node->method('get')->willReturn($field);

    $hooks = new CanvasOverrideHooks(
      $entity_type_manager,
      $this->createMock(RouteMatchInterface::class),
      $this->createMock(MessengerInterface::class),
      NULL,
      new RequestStack(),
      $this->createMock(CsrfTokenGenerator::class),
    );
    return [$hooks, $node];
  }

  /**
   * The search_index view mode takes the layout path, like the full view.
   *
   * @covers ::entityViewAlter
   * @covers ::layoutViewModes
   */
  public function testSearchIndexKeepsLayout(): void {
    [$hooks, $node] = $this->hooksAndNode(TRUE);
    $container = new ContainerBuilder();
    $container->set('current_user', $this->createMock(AccountProxyInterface::class));
    \Drupal::setContainer($container);

    $build = [
      '#view_mode' => 'search_index',
      CANVAS_OVERRIDE_FIELD_NAME => ['#markup' => 'The whole page layout'],
    ];
    $hooks->entityViewAlter($build, $node, $this->createMock(EntityViewDisplayInterface::class));

    $this->assertArrayHasKey(CANVAS_OVERRIDE_FIELD_NAME, $build);
    $this->assertArrayNotHasKey('#attached', $build);
  }

  /**
   * The view modes come from the container parameter when a site sets it.
   *
   * @covers ::entityViewAlter
   * @covers ::layoutViewModes
   */
  public function testLayoutViewModesParameter(): void {
    $this->assertSame(['full', 'search_index'], CanvasOverrideHooks::layoutViewModes());

    [$hooks, $node] = $this->hooksAndNode(TRUE);
    $container = new ContainerBuilder();
    $container->setParameter('canvas_override.layout_view_modes', ['full']);
    \Drupal::setContainer($container);
    $this->assertSame(['full'], CanvasOverrideHooks::layoutViewModes());

    $build = [
      '#view_mode' => 'search_index',
      CANVAS_OVERRIDE_FIELD_NAME => ['#markup' => 'The whole page layout'],
    ];
    $hooks->entityViewAlter($build, $node, $this->createMock(EntityViewDisplayInterface::class));

    $this->assertArrayNotHasKey(CANVAS_OVERRIDE_FIELD_NAME, $build);
  }

}
