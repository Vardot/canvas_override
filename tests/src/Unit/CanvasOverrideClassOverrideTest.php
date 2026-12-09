<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests when the module's ComponentTreeLoader copy may replace Canvas's class.
 *
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasOverrideClassOverrideTest extends UnitTestCase {

  /**
   * The module's copy of Canvas's class.
   */
  protected string $copyFile;

  /**
   * Canvas's class as the copy was taken from it.
   */
  protected string $canvasSource;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 3) . '/canvas_override.class_override.php';
    $this->copyFile = dirname(__DIR__, 3) . '/canvas-compat/ComponentTreeLoader.php';
    // Undo the copy's two changes and its header comment: this is Canvas's
    // own file for the release the copy was synced with.
    $source = (string) file_get_contents($this->copyFile);
    $source = preg_replace('/^class ComponentTreeLoader\b/m', 'final class ComponentTreeLoader', $source);
    $source = str_replace('protected readonly', 'private readonly', $source);
    $this->canvasSource = preg_replace('#^//.*\n#m', '', $source);
  }

  /**
   * The copy is used for the Canvas release it was synced with.
   */
  public function testMatchingCanvasClass(): void {
    $this->assertStringContainsString('final class ComponentTreeLoader', $this->canvasSource);
    $this->assertTrue(canvas_override_component_tree_loader_matches_copy($this->canvasSource, $this->copyFile));

    // Comments and formatting do not count.
    $reformatted = str_replace('  public function load(', "  /**\n   * Changed docs.\n   */\n    public   function load(", $this->canvasSource);
    $this->assertTrue(canvas_override_component_tree_loader_matches_copy($reformatted, $this->copyFile));

    // Canvas with the #3567225 patch is the copy itself.
    $this->assertTrue(canvas_override_component_tree_loader_matches_copy((string) file_get_contents($this->copyFile), $this->copyFile));
  }

  /**
   * The copy matches the Canvas release installed with the tests.
   *
   * CI tests stock Canvas, so a Canvas release the copy was not synced with
   * fails here rather than silently turning per-content layouts off.
   */
  public function testCopyMatchesInstalledCanvas(): void {
    $file = canvas_override_find_canvas_component_tree_loader();
    if ($file === NULL) {
      $this->markTestSkipped('Canvas is not installed with the tests.');
    }
    $source = (string) file_get_contents($file);
    if (preg_match('/\bfinal\s+class\s+ComponentTreeLoader\b/', $source) !== 1) {
      $this->markTestSkipped('The installed Canvas is patched: its class is not final, so the copy is not used.');
    }
    $this->assertTrue(canvas_override_component_tree_loader_matches_copy($source, $this->copyFile), 'canvas-compat/ComponentTreeLoader.php must be re-synced with the installed Canvas release.');
  }

  /**
   * The copy stands aside when Canvas's class has changed.
   */
  public function testChangedCanvasClass(): void {
    // A new constructor argument, as in Canvas 1.x.
    $new_argument = str_replace(
      "private readonly ModuleHandlerInterface \$moduleHandler,",
      "private readonly ModuleHandlerInterface \$moduleHandler,\n    private readonly EntityTypeManagerInterface \$entityTypeManager,",
      $this->canvasSource,
    );
    $this->assertNotSame($this->canvasSource, $new_argument);
    $this->assertFalse(canvas_override_component_tree_loader_matches_copy($new_argument, $this->copyFile));

    // A new public method that Canvas calls.
    $new_method = preg_replace('/\}\s*$/', "  public function resetExposedSlotBundles(): void {}\n\n}\n", $this->canvasSource);
    $this->assertFalse(canvas_override_component_tree_loader_matches_copy($new_method, $this->copyFile));

    // A changed method body.
    $changed_body = str_replace('return ', 'return  NULL ?? ', $this->canvasSource);
    $this->assertFalse(canvas_override_component_tree_loader_matches_copy($changed_body, $this->copyFile));

    // A visibility change that is not one of the copy's two changes.
    $visibility = preg_replace('/public function getCanvasFieldName/', 'protected function getCanvasFieldName', $this->canvasSource);
    $this->assertFalse(canvas_override_component_tree_loader_matches_copy($visibility, $this->copyFile));

    // A missing copy never matches.
    $this->assertFalse(canvas_override_component_tree_loader_matches_copy($this->canvasSource, $this->copyFile . '.missing'));
  }

}
