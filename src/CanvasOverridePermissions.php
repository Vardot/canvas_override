<?php

declare(strict_types=1);

namespace Drupal\canvas_override;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Provides dynamic per-content-type permissions for Canvas Override.
 */
final class CanvasOverridePermissions {

  use StringTranslationTrait;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Returns per-bundle permissions for every content type.
   *
   * The permissions exist whether or not Canvas Override is enabled on the
   * type, so turning the setting off and on again keeps the roles that hold
   * them (Drupal drops a permission from a role on the next role save once it
   * is no longer defined). The access checks require the setting, so a
   * permission does nothing while it is off. Each depends on its node type,
   * so deleting the type removes it from roles.
   *
   * @return array
   *   An array of permission definitions keyed by permission machine name.
   */
  public function perBundlePermissions(): array {
    $permissions = [];

    foreach ($this->entityTypeManager->getStorage('node_type')->loadMultiple() as $node_type) {
      $bundle = $node_type->id();
      $label = $node_type->label();
      $dependencies = ['config' => [$node_type->getConfigDependencyName()]];

      $permissions["use canvas override for $bundle"] = [
        'title' => $this->t('%type_name: Use Canvas Override', ['%type_name' => $label]),
        'description' => $this->t('Edit per-content Canvas layouts on %type_name content.', ['%type_name' => $label]),
        'dependencies' => $dependencies,
      ];

      $permissions["reset canvas layout for $bundle"] = [
        'title' => $this->t('%type_name: Reset Canvas layout', ['%type_name' => $label]),
        'description' => $this->t('Reset per-content Canvas layouts to the shared default on %type_name content.', ['%type_name' => $label]),
        'dependencies' => $dependencies,
      ];

      $permissions["edit canvas default template for $bundle"] = [
        'title' => $this->t('%type_name: Edit Canvas default template', ['%type_name' => $label]),
        'description' => $this->t('Show the Edit template tab on %type_name content to users who may already edit content templates.', ['%type_name' => $label]),
        'restrict access' => TRUE,
        'dependencies' => $dependencies,
      ];
    }

    return $permissions;
  }

}
