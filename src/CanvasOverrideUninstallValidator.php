<?php

declare(strict_types=1);

namespace Drupal\canvas_override;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleUninstallValidatorInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Refuses to uninstall Canvas Override while a template exposes a slot.
 *
 * Canvas renders a content template with an exposed slot by asking its
 * component tree loader for the content item's Canvas field. Canvas's own
 * loader accepts Canvas pages only, so without Canvas Override every content
 * item rendered through such a template fails with a 500.
 *
 * @see \Drupal\canvas\Entity\ContentTemplate::build()
 * @see \Drupal\canvas_override\Hook\CanvasOverrideHooks::nodeTypeFormValidate()
 */
final class CanvasOverrideUninstallValidator implements ModuleUninstallValidatorInterface {

  use StringTranslationTrait;

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    TranslationInterface $string_translation,
  ) {
    $this->stringTranslation = $string_translation;
  }

  /**
   * {@inheritdoc}
   */
  public function validate($module): array {
    if ($module !== 'canvas_override') {
      return [];
    }

    $ids = self::exposedSlotTemplateIds($this->configFactory);
    if ($ids === []) {
      return [];
    }

    return [
      $this->t('Remove the exposed slot from these content templates first: @templates. Canvas renders an exposed slot on content only with Canvas Override, so their content would fail to display.', [
        '@templates' => \implode(', ', $ids),
      ]),
    ];
  }

  /**
   * Returns the content templates for content that expose a slot.
   *
   * Reads the template config rather than loading the entities, so it works
   * whatever Canvas does with the template, enabled or not: enabling a
   * template later must not be what breaks the pages.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param string|null $bundle
   *   Limit the result to one content type, or NULL for all of them.
   *
   * @return string[]
   *   The content template IDs, for example "node.product_page.full", sorted.
   */
  public static function exposedSlotTemplateIds(ConfigFactoryInterface $config_factory, ?string $bundle = NULL): array {
    $prefix = 'canvas.content_template.node.' . ($bundle === NULL ? '' : $bundle . '.');
    $ids = [];
    foreach ($config_factory->loadMultiple($config_factory->listAll($prefix)) as $config) {
      if ($bundle !== NULL && $config->get('content_entity_type_bundle') !== $bundle) {
        continue;
      }
      if (!empty($config->get('exposed_slots'))) {
        $ids[] = (string) $config->get('id');
      }
    }
    \sort($ids);
    return $ids;
  }

}
