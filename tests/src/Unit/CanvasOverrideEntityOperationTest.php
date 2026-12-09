<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas_override\Hook\CanvasOverrideHooks;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests the "Canvas" entity operation.
 *
 * @coversDefaultClass \Drupal\canvas_override\Hook\CanvasOverrideHooks
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasOverrideEntityOperationTest extends UnitTestCase {

  /**
   * The operation follows the node's update access, with its cacheability.
   *
   * @covers ::entityOperation
   */
  public function testOperationRequiresUpdateAccess(): void {
    require_once dirname(__DIR__, 3) . '/canvas_override.module';

    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('hasPermission')->willReturnCallback(
      fn (string $permission) => $permission === 'use canvas override for article',
    );
    $container = new ContainerBuilder();
    $container->set('current_user', $account);
    $container->set('string_translation', $this->getStringTranslationStub());
    $cache_contexts_manager = $this->createMock(CacheContextsManager::class);
    $cache_contexts_manager->method('assertValidTokens')->willReturn(TRUE);
    $container->set('cache_contexts_manager', $cache_contexts_manager);
    \Drupal::setContainer($container);

    $node_type = $this->createMock(NodeTypeInterface::class);
    $node_type->method('getThirdPartySetting')->willReturn(TRUE);
    $node_type->method('getCacheContexts')->willReturn([]);
    $node_type->method('getCacheTags')->willReturn(['config:node.type.article']);
    $node_type->method('getCacheMaxAge')->willReturn(-1);
    $node_type_storage = $this->createMock(EntityStorageInterface::class);
    $node_type_storage->method('load')->willReturn($node_type);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('node_type')->willReturn($node_type_storage);

    $hooks = new CanvasOverrideHooks(
      $entity_type_manager,
      $this->createMock(RouteMatchInterface::class),
      $this->createMock(MessengerInterface::class),
      NULL,
      new RequestStack(),
      $this->createMock(CsrfTokenGenerator::class),
    );

    foreach ([TRUE => 1, FALSE => 0] as $allowed => $expected) {
      $node = $this->createMock(NodeInterface::class);
      $node->method('getEntityTypeId')->willReturn('node');
      $node->method('bundle')->willReturn('article');
      $node->method('id')->willReturn(7);
      $node->method('hasField')->willReturn(TRUE);
      $node->method('access')
        ->with('update', $account, TRUE)
        ->willReturn(AccessResult::allowedIf((bool) $allowed)->addCacheTags(['node:7']));

      $cacheability = new CacheableMetadata();
      $operations = $hooks->entityOperation($node, $cacheability);

      $this->assertCount($expected, $operations);
      $this->assertContains('node:7', $cacheability->getCacheTags());
      $this->assertContains('user.permissions', $cacheability->getCacheContexts());
    }
  }

}
