<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas_override\Hook\CanvasOverrideHooks;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\node\NodeInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which stored values may fill a translation's empty fields.
 *
 * @coversDefaultClass \Drupal\canvas_override\Hook\CanvasOverrideHooks
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasOverrideTranslationRestoreTest extends UnitTestCase {

  /**
   * Creates a node mock in one language.
   *
   * @param string $langcode
   *   The node's language.
   * @param array<string, \Drupal\node\NodeInterface> $translations
   *   Stored translations by language.
   */
  protected function createNode(string $langcode, array $translations = []): NodeInterface {
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn($langcode);
    $node = $this->createMock(NodeInterface::class);
    $node->method('language')->willReturn($language);
    $node->method('hasTranslation')->willReturnCallback(static fn (string $l): bool => isset($translations[$l]) || $l === $langcode);
    $node->method('getTranslation')->willReturnCallback(static fn (string $l): NodeInterface => $translations[$l] ?? $node);
    return $node;
  }

  /**
   * Creates a field definition mock.
   */
  protected function createField(bool $translatable): FieldDefinitionInterface {
    $definition = $this->createMock(FieldDefinitionInterface::class);
    $definition->method('isTranslatable')->willReturn($translatable);
    return $definition;
  }

  /**
   * A stored translation restores its own values, translatable or not.
   *
   * @covers ::storedTranslation
   * @covers ::mayRestoreFrom
   */
  public function testStoredTranslation(): void {
    $stored_fr = $this->createNode('fr');
    $original = $this->createNode('en', ['fr' => $stored_fr]);
    $node = $this->createNode('fr');

    $source = CanvasOverrideHooks::storedTranslation($original, $node);
    $this->assertSame($stored_fr, $source);
    $this->assertTrue(CanvasOverrideHooks::mayRestoreFrom($this->createField(TRUE), $source, $node));
    $this->assertTrue(CanvasOverrideHooks::mayRestoreFrom($this->createField(FALSE), $source, $node));
  }

  /**
   * Without a stored translation, only shared fields are restored.
   *
   * @covers ::storedTranslation
   * @covers ::mayRestoreFrom
   */
  public function testNoStoredTranslation(): void {
    $original = $this->createNode('en');
    $node = $this->createNode('ar');

    $source = CanvasOverrideHooks::storedTranslation($original, $node);
    $this->assertSame($original, $source);
    $this->assertFalse(CanvasOverrideHooks::mayRestoreFrom($this->createField(TRUE), $source, $node));
    $this->assertTrue(CanvasOverrideHooks::mayRestoreFrom($this->createField(FALSE), $source, $node));
  }

  /**
   * The default translation restores from itself as before.
   *
   * @covers ::storedTranslation
   * @covers ::mayRestoreFrom
   */
  public function testDefaultLanguage(): void {
    $original = $this->createNode('en');
    $node = $this->createNode('en');

    $source = CanvasOverrideHooks::storedTranslation($original, $node);
    $this->assertSame($original, $source);
    $this->assertTrue(CanvasOverrideHooks::mayRestoreFrom($this->createField(TRUE), $source, $node));
  }

}
