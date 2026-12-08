<?php

/**
 * @file
 * Post update functions for Canvas Override.
 */

declare(strict_types=1);

/**
 * Removes the stored "off" setting from content types.
 *
 * Turning Canvas Override off on a content type stored "enabled: false", which
 * kept the content type depending on this module and blocked uninstalling it.
 */
function canvas_override_post_update_remove_disabled_setting(): void {
  $node_types = \Drupal::entityTypeManager()->getStorage('node_type')->loadMultiple();
  foreach ($node_types as $node_type) {
    $settings = $node_type->getThirdPartySettings('canvas_override');
    if (\array_key_exists('enabled', $settings) && !$settings['enabled']) {
      $node_type->unsetThirdPartySetting('canvas_override', 'enabled');
      $node_type->save();
    }
  }
}
