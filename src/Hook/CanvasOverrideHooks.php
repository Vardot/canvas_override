<?php

declare(strict_types=1);

namespace Drupal\canvas_override\Hook;

use Drupal\canvas\Entity\ContentTemplate;
use Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItem;
use Drupal\canvas\Plugin\Validation\Constraint\ValidComponentTreeItemConstraintValidator;
use Drupal\canvas_override\CanvasOverrideServiceProvider;
use Drupal\canvas_override\Plugin\Validation\Constraint\CanvasOverrideNotNullConstraint;
use Drupal\canvas_override\Storage\CanvasOverrideComponentTreeLoader;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Asset\AttachedAssetsInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Entity\ContentEntityFormInterface;
use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\Core\Hook\Order\OrderAfter;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * Hook implementations for the canvas_override module.
 */
class CanvasOverrideHooks {

  use StringTranslationTrait;

  /**
   * Whether nodeFieldValuesInit() is restoring values right now.
   */
  private bool $restoringOriginalValues = FALSE;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RouteMatchInterface $routeMatch,
    private readonly MessengerInterface $messenger,
    #[Autowire(service: 'entity_display.repository')]
    private readonly mixed $entityDisplayRepository,
    private readonly RequestStack $requestStack,
    #[Autowire(service: 'csrf_token')]
    private readonly CsrfTokenGenerator $csrfToken,
  ) {}

  /**
   * Implements hook_validation_constraint_alter().
   *
   * Puts Canvas Override's NotNull constraint on the NotNull plugin, after
   * every other module, and keeps the class it replaces so its validator still
   * runs outside the Canvas API requests where the check is relaxed.
   *
   * @see \Drupal\canvas_override\Plugin\Validation\Constraint\CanvasOverrideNotNullConstraintValidator
   */
  #[Hook('validation_constraint_alter', order: Order::Last)]
  public function validationConstraintAlter(array &$definitions): void {
    if (!isset($definitions['NotNull']['class'])
      || $definitions['NotNull']['class'] === CanvasOverrideNotNullConstraint::class) {
      return;
    }
    $definitions['NotNull'][CanvasOverrideNotNullConstraint::INNER_CLASS_KEY] = $definitions['NotNull']['class'];
    $definitions['NotNull']['class'] = CanvasOverrideNotNullConstraint::class;
  }

  /**
   * Implements hook_entity_type_alter().
   *
   * Adds a validation constraint to nodes that restores required field values
   * before validation. This runs early in the validation process to fix empty
   * required fields before NotNull constraints are checked.
   */
  #[Hook('entity_type_alter')]
  public function entityTypeAlter(array &$entity_types): void {
    if (isset($entity_types['node'])) {
      $entity_types['node']->addConstraint('CanvasOverrideRestoreRequiredFields');
    }
  }

  /**
   * Implements hook_entity_view_alter().
   *
   * A non-empty field_canvas_layout replaces the content template, unless the
   * template exposes slots: Canvas then renders the template with each
   * content item's own `canvas_slot_` fields.
   */
  #[Hook('entity_view_alter')]
  public function entityViewAlter(array &$build, EntityInterface $entity, EntityViewDisplayInterface $display): void {
    if (!$entity instanceof NodeInterface) {
      return;
    }

    $node_type = $this->entityTypeManager->getStorage('node_type')->load($entity->bundle());
    $enabled = (bool) $node_type?->getThirdPartySetting('canvas_override', 'enabled', FALSE);

    // The per-content layout is a page layout: it renders in the full view
    // and in the view modes that stand for that page, such as search_index
    // for search indexes (see layoutViewModes()). The field may sit on the
    // content type's displays (older versions added it to "default", which
    // every view mode without a display falls back to), so drop it everywhere
    // else, and everywhere once the setting is off. The build then depends on
    // that setting.
    if ($entity->hasField(CANVAS_OVERRIDE_FIELD_NAME) && $node_type instanceof NodeTypeInterface) {
      CacheableMetadata::createFromRenderArray($build)
        ->addCacheableDependency($node_type)
        ->applyTo($build);
    }
    $view_mode = $build['#view_mode'] ?? NULL;
    if (!\in_array($view_mode, static::layoutViewModes(), TRUE) || !$enabled) {
      unset($build[CANVAS_OVERRIDE_FIELD_NAME]);
      return;
    }

    // Load HTMX on the content page (for users who can see the Reset local task)
    // so that task can confirm and reset through HTMX. Attached from the node
    // build rather than the local task because some admin themes re-render the
    // tabs and drop the task's #attached library.
    // The build varies by permission either way (with or without the htmx
    // library), so the context must be recorded unconditionally: adding it
    // only on the granted branch lets a build cached for a user without the
    // permission be reused for one who has it, missing the library.
    $account = \Drupal::currentUser();
    $bundle = $entity->bundle();
    $build['#cache']['contexts'][] = 'user.permissions';
    if ($view_mode === 'full' && ($account->hasPermission('administer canvas override')
      || $account->hasPermission('use canvas override')
      || $account->hasPermission("use canvas override for $bundle")
      || $account->hasPermission('reset canvas layout')
      || $account->hasPermission("reset canvas layout for $bundle"))) {
      $build['#attached']['library'][] = 'core/htmx';
    }

    if (!$entity->hasField(CANVAS_OVERRIDE_FIELD_NAME) || $entity->get(CANVAS_OVERRIDE_FIELD_NAME)->isEmpty()) {
      return;
    }

    // Per-content layouts are off on this Canvas release (the loader swap was
    // skipped), or the content template exposes slots, which Canvas stores,
    // edits and renders through its own `canvas_slot_` fields: render the
    // content template, as the editor shows it. The build depends on the
    // template either way, so exposing a slot later updates the page.
    $template = ContentTemplate::loadForEntity($entity, 'full');
    if ($template instanceof ContentTemplate) {
      CacheableMetadata::createFromRenderArray($build)
        ->addCacheableDependency($template)
        ->applyTo($build);
    }
    if (!self::perContentLayoutsActive()
      || ($template instanceof ContentTemplate && $template->status() && $template->getExposedSlots() !== [])) {
      unset($build[CANVAS_OVERRIDE_FIELD_NAME]);
      return;
    }

    foreach (Element::children($build) as $key) {
      unset($build[$key]);
    }
    unset($build['#theme']);

    $build[CANVAS_OVERRIDE_FIELD_NAME] = $entity->get(CANVAS_OVERRIDE_FIELD_NAME)->view([
      'label' => 'hidden',
      'type' => 'canvas_naive_render_sdc_tree',
      'settings' => [],
    ]);
  }

  /**
   * Whether per-content layouts are available on this Canvas release.
   *
   * FALSE when the loader swap was skipped: Canvas's ComponentTreeLoader is
   * final and the module's copy does not match it. The module's loader
   * subclass must not be loaded then, so callers return before using it.
   *
   * @see \Drupal\canvas_override\CanvasOverrideServiceProvider::swapComponentTreeLoader()
   */
  private static function perContentLayoutsActive(): bool {
    $container = \Drupal::getContainer();
    return $container->hasParameter(CanvasOverrideServiceProvider::SWAPPED_PARAMETER)
      && $container->getParameter(CanvasOverrideServiceProvider::SWAPPED_PARAMETER) === TRUE;
  }

  /**
   * Implements hook_form_node_type_form_alter().
   *
   * Adds a "Canvas layout editing" checkbox to the content type form.
   */
  #[Hook('form_node_type_form_alter')]
  public function formNodeTypeFormAlter(array &$form, FormStateInterface $form_state): void {
    /** @var \Drupal\Core\Entity\EntityFormInterface $form_object */
    $form_object = $form_state->getFormObject();
    /** @var \Drupal\node\NodeTypeInterface $node_type */
    $node_type = $form_object->getEntity();
    $is_enabled = (bool) $node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE);

    $form['canvas_override'] = [
      '#type' => 'details',
      '#title' => $this->t('Canvas layout'),
      '#group' => 'additional_settings',
      '#access' => \Drupal::currentUser()->hasPermission('administer canvas override'),
    ];

    // Per-content layouts need a Canvas whose ComponentTreeLoader can be
    // extended. Without it the service swap is skipped, so enabling this would
    // save a setting that does nothing. Say so here, where someone is actually
    // trying to switch it on, rather than on every site's status report.
    // @see \Drupal\canvas_override\CanvasOverrideServiceProvider
    // @see https://www.drupal.org/i/3620603
    $available = CanvasOverrideServiceProvider::isComponentTreeLoaderExtendable();

    if (!$available) {
      $form['canvas_override']['canvas_override_unavailable'] = [
        '#type' => 'container',
        '#weight' => -10,
        'message' => [
          '#theme' => 'status_messages',
          '#message_list' => [
            'warning' => [
              $this->t('Per-content Canvas layout editing is unavailable. This Canvas release ships <code>@class</code> as a final class, so Canvas Override cannot extend it and the setting below would have no effect. Apply the Canvas patch listed on the <a href="@project" target="_blank" rel="noopener">Canvas Override project page</a>, then rebuild caches.', [
                '@class' => 'Drupal\\canvas\\Storage\\ComponentTreeLoader',
                '@project' => 'https://www.drupal.org/project/canvas_override',
              ]),
            ],
          ],
        ],
      ];
    }

    $form['canvas_override']['canvas_override_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable per-content Canvas layout editing on the <em>full content</em> view mode'),
      '#description' => $this->t('When enabled, each content item of this type gets its own Canvas layout. A <strong>Canvas Override</strong> tab appears on every content item, allowing editors to visually compose a unique page layout with Canvas components.'),
      '#default_value' => $is_enabled,
      '#disabled' => !$available,
    ];

    $form['canvas_override']['canvas_override_was_enabled'] = [
      '#type' => 'value',
      '#value' => $is_enabled,
    ];

    $form['actions']['submit']['#submit'][] = [static::class, 'nodeTypeFormSubmit'];
  }

  /**
   * Submit handler: persists the Canvas setting and ensures the field exists.
   */
  public static function nodeTypeFormSubmit(array &$form, FormStateInterface $form_state): void {
    /** @var \Drupal\Core\Entity\EntityFormInterface $form_object */
    $form_object = $form_state->getFormObject();
    /** @var \Drupal\node\NodeTypeInterface $node_type */
    $node_type = $form_object->getEntity();
    $enabled = (bool) $form_state->getValue('canvas_override_enabled');
    $was_enabled = (bool) $form_state->getValue('canvas_override_was_enabled');

    // Turned off, the setting is removed rather than stored as FALSE: any
    // third-party setting makes the content type depend on this module, which
    // would keep it from being uninstalled.
    if ($enabled) {
      $node_type->setThirdPartySetting('canvas_override', 'enabled', TRUE);
    }
    else {
      $node_type->unsetThirdPartySetting('canvas_override', 'enabled');
    }
    $node_type->save();

    if ($enabled && !$was_enabled) {
      static::ensureCanvasField($node_type->id());
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_insert() and _update() for node_type.
   *
   * Ensures the component_tree field exists whenever a node type is saved with
   * canvas_override enabled. Covers programmatic enabling and recipes, where
   * the form submit handler never runs.
   */
  #[Hook('node_type_insert')]
  #[Hook('node_type_update')]
  public function nodeTypeSave(NodeTypeInterface $node_type): void {
    if (\Drupal::isConfigSyncing()) {
      return;
    }
    if ($node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE)) {
      static::ensureCanvasField($node_type->id());
    }
  }

  /**
   * Implements hook_node_access().
   *
   * Lets the layout of an unpublished node be validated by whoever saves it.
   *
   * Canvas validates every component's inputs when a component tree field is
   * validated and saved, and evaluates linked field values (entity-field prop
   * sources) as the current user. A per-content layout holds such sources, so
   * saving an unpublished node failed with "Access denied" for anyone who may
   * not view it: an editor saving a draft without "view any unpublished
   * content", or a scheduled unpublish on cron. Viewing is allowed only for
   * that check, which renders nothing: the call comes from Canvas's component
   * tree item validator, preSave() or postSave(), and either the node is being
   * saved or the account may update it.
   *
   * @see \Drupal\canvas\Plugin\Validation\Constraint\ValidComponentTreeItemConstraintValidator::validate()
   * @see \Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItem::preSave()
   * @see \Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItem::postSave()
   * @see self::resetNodeAccessCache()
   */
  #[Hook('node_access')]
  public function nodeAccess(NodeInterface $node, string $operation, AccountInterface $account): AccessResultInterface {
    if ($operation !== 'view'
      || $node->isPublished()
      || !self::isLayoutValidation(\debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 40))) {
      return AccessResult::neutral();
    }
    $node_type = $this->entityTypeManager->getStorage('node_type')->load($node->bundle());
    if (!$node_type instanceof NodeTypeInterface
      || !$node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE)) {
      return AccessResult::neutral();
    }
    if ($node->getOriginal() === NULL && !$node->access('update', $account)) {
      return AccessResult::neutral();
    }
    return AccessResult::allowed()->setCacheMaxAge(0);
  }

  /**
   * Whether a call stack runs inside Canvas's component tree item validation.
   *
   * @param array<int, array<string, mixed>> $trace
   *   A debug_backtrace() result.
   */
  public static function isLayoutValidation(array $trace): bool {
    foreach ($trace as $frame) {
      $class = $frame['class'] ?? '';
      $function = $frame['function'] ?? '';
      if (\in_array($function, ['preSave', 'postSave'], TRUE) && \is_a($class, ComponentTreeItem::class, TRUE)) {
        return TRUE;
      }
      if ($function === 'validate' && \is_a($class, ValidComponentTreeItemConstraintValidator::class, TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Implements hook_node_presave(), hook_node_insert() and hook_node_update().
   *
   * Clears the node access results cached while the layout was validated, so
   * the access granted by ::nodeAccess() is not reused after it. Canvas
   * validates in the field's preSave() and postSave(), which run just before
   * these hooks.
   */
  #[Hook('node_presave')]
  #[Hook('node_insert')]
  #[Hook('node_update')]
  public function resetNodeAccessCache(NodeInterface $node): void {
    if (!$node->isPublished()) {
      $this->entityTypeManager->getAccessControlHandler('node')->resetCache();
    }
  }

  /**
   * Implements hook_entity_operation().
   *
   * Adds a "Canvas" operation to nodes whose type has Canvas enabled.
   */
  #[Hook('entity_operation')]
  public function entityOperation(EntityInterface $entity, CacheableMetadata $cacheability): array {
    if ($entity->getEntityTypeId() !== 'node') {
      return [];
    }

    // Whether this operation appears depends on the current user's
    // permissions and on the node type's Canvas Override setting.
    $cacheability->addCacheContexts(['user.permissions']);

    /** @var \Drupal\node\NodeInterface $entity */
    $node_type = $this->entityTypeManager->getStorage('node_type')->load($entity->bundle());
    if (!$node_type instanceof NodeTypeInterface) {
      return [];
    }

    $cacheability->addCacheableDependency($node_type);

    if (!$node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE)) {
      return [];
    }

    if (!$entity->hasField(CANVAS_OVERRIDE_FIELD_NAME)) {
      return [];
    }

    $current_user = \Drupal::currentUser();
    $bundle = $entity->bundle();
    if (!$current_user->hasPermission('administer canvas override')
      && !$current_user->hasPermission('use canvas override')
      && !$current_user->hasPermission("use canvas override for $bundle")) {
      return [];
    }

    // The Canvas route also requires update access to the node
    // (CanvasTabAccessCheck), so do not offer a link that would be denied.
    $update_access = $entity->access('update', $current_user, TRUE);
    $cacheability->addCacheableDependency($update_access);
    if (!$update_access->isAllowed()) {
      return [];
    }

    return [
      'canvas' => [
        'title' => $this->t('Canvas'),
        'url' => Url::fromRoute('canvas_override.node.canvas', ['node' => $entity->id()]),
        'weight' => 50,
      ],
    ];
  }

  /**
   * Implements hook_entity_form_display_alter().
   *
   * Removes all field components from the form display for canvas_override
   * enabled nodes. Only field_canvas_layout is saved; all other fields use
   * the standard node Edit form.
   */
  #[Hook('entity_form_display_alter')]
  public function entityFormDisplayAlter(EntityFormDisplayInterface $form_display, array $context): void {
    if (!\str_starts_with((string) $this->routeMatch->getRouteName(), 'canvas.api.')) {
      return;
    }

    if ($form_display->getTargetEntityTypeId() !== 'node') {
      return;
    }

    $bundle = $form_display->getTargetBundle();
    $node_type = $this->entityTypeManager->getStorage('node_type')->load($bundle);
    if (!$node_type instanceof NodeTypeInterface) {
      return;
    }
    if (!$node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE)) {
      return;
    }

    foreach (array_keys($form_display->getComponents()) as $field_name) {
      if ($field_name === 'title') {
        continue;
      }
      $form_display->removeComponent($field_name);
    }
  }

  /**
   * Implements hook_form_alter().
   *
   * Hides all entity field form elements for canvas_override enabled nodes.
   * Only field_canvas_layout is saved; all other fields use the standard
   * node Edit form.
   */
  #[Hook('form_alter', order: Order::Last)]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    if (!\str_starts_with((string) $this->routeMatch->getRouteName(), 'canvas.api.')) {
      return;
    }

    $form_object = $form_state->getFormObject();
    if (!$form_object instanceof ContentEntityFormInterface) {
      return;
    }

    $entity = $form_object->getEntity();
    if (!$entity instanceof NodeInterface) {
      return;
    }

    $node_type = $this->entityTypeManager->getStorage('node_type')->load($entity->bundle());
    if (!$node_type instanceof NodeTypeInterface) {
      return;
    }
    if (!$node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE)) {
      return;
    }

    // Unset all entity field elements except title. Only field_canvas_layout
    // and title are saved; all other fields use the standard node Edit form.
    // We unset() rather than setting #access = FALSE because Canvas core's
    // extractFormValues() still processes #access = FALSE widgets, clearing
    // field values and causing entity validation to fail with null values.
    foreach (Element::children($form) as $key) {
      if ($key === 'title' || !$entity->hasField($key)) {
        continue;
      }
      unset($form[$key]);
    }
  }

  /**
   * Implements hook_node_field_values_init().
   *
   * When a node is being initialized (e.g., from auto-save data), this hook
   * ensures required fields have their original values from the database.
   * This prevents validation failures for required fields that are not being
   * edited in Canvas Override but may have been cleared from the auto-save.
   */
  #[Hook('node_field_values_init')]
  public function nodeFieldValuesInit(NodeInterface $node): void {
    if ($this->restoringOriginalValues
      || !\str_starts_with((string) $this->routeMatch->getRouteName(), 'canvas.api.')
      || !$node->id()) {
      return;
    }

    // Field initialization can invoke this hook again while the original node
    // is loaded and its field values are copied.
    $this->restoringOriginalValues = TRUE;
    try {
      $node_type = $this->entityTypeManager->getStorage('node_type')->load($node->bundle());
      if (!$node_type instanceof NodeTypeInterface
        || !$node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE)) {
        return;
      }

      // Load the original node from the database, in the node's language.
      $original = $this->entityTypeManager->getStorage('node')->loadUnchanged($node->id());
      if (!$original instanceof NodeInterface) {
        return;
      }
      $original = self::storedTranslation($original, $node);

      $entity_type = $node->getEntityType();
      // Don't restore fields that are edited in Canvas Override.
      // Exclude entity key fields (nid, vid, uuid, langcode, …) and
      // revision metadata keys as well.
      $preserved_fields = array_merge(
        ['title', CANVAS_OVERRIDE_FIELD_NAME],
        array_values(array_filter($entity_type->getKeys())),
        array_values(array_filter($entity_type->getRevisionMetadataKeys())),
      );

      foreach ($node->getFieldDefinitions() as $field_name => $definition) {
        if (in_array($field_name, $preserved_fields, TRUE)) {
          continue;
        }
        // Restore field values from original if current is empty.
        if ($original->hasField($field_name) && $node->hasField($field_name)
          && self::mayRestoreFrom($definition, $original, $node)) {
          $current_value = $node->get($field_name)->getValue();
          $original_value = $original->get($field_name)->getValue();
          // Restore if current is empty but original has a value.
          if (empty($current_value) && !empty($original_value)) {
            $node->set($field_name, $original_value);
          }
        }
      }
    }
    finally {
      $this->restoringOriginalValues = FALSE;
    }
  }

  /**
   * Returns the stored node to restore a node's empty fields from.
   *
   * @param \Drupal\node\NodeInterface $original
   *   The stored node, as loadUnchanged() returns it.
   * @param \Drupal\node\NodeInterface $node
   *   The node being saved, in the language being saved.
   *
   * @return \Drupal\node\NodeInterface
   *   The stored translation in the node's language, or the stored node when
   *   that translation is not stored yet.
   *
   * @see self::mayRestoreFrom()
   */
  public static function storedTranslation(NodeInterface $original, NodeInterface $node): NodeInterface {
    $langcode = $node->language()->getId();
    return $original->hasTranslation($langcode) ? $original->getTranslation($langcode) : $original;
  }

  /**
   * Whether a field's stored value may be restored into a node.
   *
   * A translation leaves a translatable field empty on purpose; only its own
   * stored value may come back. Without a stored translation in the node's
   * language, only fields shared by all translations are restored.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface $definition
   *   The field.
   * @param \Drupal\node\NodeInterface $source
   *   The stored node, as storedTranslation() returns it.
   * @param \Drupal\node\NodeInterface $node
   *   The node being saved.
   *
   * @return bool
   *   TRUE when the source holds the node's own value for the field.
   */
  public static function mayRestoreFrom(FieldDefinitionInterface $definition, NodeInterface $source, NodeInterface $node): bool {
    return !$definition->isTranslatable()
      || $source->language()->getId() === $node->language()->getId();
  }

  /**
   * Implements hook_node_presave().
   *
   * Restores required field values that may have been cleared during Canvas
   * form processing. When Canvas Override removes fields from the form display
   * for node override editing, required fields like ai_automator_status can
   * get set to null. This hook restores them from the original entity.
   */
  #[Hook('node_presave')]
  public function nodePresave(NodeInterface $node): void {
    if (!\str_starts_with((string) $this->routeMatch->getRouteName(), 'canvas.api.')) {
      return;
    }

    $node_type = $this->entityTypeManager->getStorage('node_type')->load($node->bundle());
    if (!$node_type instanceof NodeTypeInterface) {
      return;
    }
    if (!$node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE)) {
      return;
    }

    $this->dropUnchangedTemplateCopy($node);

    // If the node is new, nothing to restore.
    if ($node->isNew()) {
      return;
    }

    // Load the original node from the database, in the node's language.
    $original = $this->entityTypeManager->getStorage('node')->loadUnchanged($node->id());
    if (!$original instanceof NodeInterface) {
      return;
    }
    $original = self::storedTranslation($original, $node);

    $entity_type = $node->getEntityType();
    // Don't restore fields that are edited in Canvas Override.
    // Exclude entity key fields (nid, vid, uuid, langcode, …) and
    // revision metadata keys as well.
    $preserved_fields = array_merge(
      ['title', CANVAS_OVERRIDE_FIELD_NAME],
      array_values(array_filter($entity_type->getKeys())),
      array_values(array_filter($entity_type->getRevisionMetadataKeys())),
    );

    foreach ($node->getFieldDefinitions() as $field_name => $definition) {
      if (in_array($field_name, $preserved_fields, TRUE)) {
        continue;
      }
      // Only restore if the field exists on the original and the current
      // value is empty but the original has a value.
      if ($original->hasField($field_name) && $node->hasField($field_name)
        && self::mayRestoreFrom($definition, $original, $node)) {
        $current_value = $node->get($field_name)->getValue();
        $original_value = $original->get($field_name)->getValue();
        // Restore if current is empty but original is not, or if the field
        // is required and current is empty.
        if (empty($current_value) && !empty($original_value)) {
          $node->set($field_name, $original_value);
        }
      }
    }
  }

  /**
   * Empties field_canvas_layout where it holds an unchanged template copy.
   *
   * The editor starts a content item without a per-content layout from a copy
   * of its content template, and every save from the Canvas API would persist
   * that copy: a title-only change, or publishing an empty layout, would freeze
   * the template into the item, which then stops following it. An empty field
   * renders the content template, so the page is the same either way.
   *
   * @see \Drupal\canvas_override\Storage\CanvasOverrideComponentTreeLoader::load()
   */
  private function dropUnchangedTemplateCopy(NodeInterface $node): void {
    if (!$node->hasField(CANVAS_OVERRIDE_FIELD_NAME) || !self::perContentLayoutsActive()) {
      return;
    }

    foreach (\array_keys($node->getTranslationLanguages()) as $langcode) {
      $translation = $node->getTranslation($langcode);
      $field = $translation->get(CANVAS_OVERRIDE_FIELD_NAME);
      if ($field->isEmpty()) {
        continue;
      }
      // A disabled template does not render, so the stored tree is what the
      // page shows; a template with exposed slots never seeds a copy.
      $template = ContentTemplate::loadForEntity($translation, 'full');
      if (!$template instanceof ContentTemplate
        || !$template->status()
        || $template->getExposedSlots() !== []) {
        continue;
      }
      $template_items = $template->getComponentTree($translation)->getValue();
      if (CanvasOverrideComponentTreeLoader::isTemplateCopy($field->getValue(), $template_items)
        || CanvasOverrideComponentTreeLoader::isTemplateCopy($field->getValue(), CanvasOverrideComponentTreeLoader::updatedTreeItems($field, $template_items))) {
        $field->setValue([]);
      }
    }
  }

  /**
   * Implements hook_js_settings_alter().
   *
   * Injects a flag telling the Canvas editor to hide the Page data tab label
   * when editing a Canvas Override enabled node, so the editor opens on a
   * component's Settings tab when one is selected.
   *
   * The Page data panel itself stays: when no component is selected it is the
   * only panel, and it is where editors change the title and the menu
   * settings in Canvas, next to the publishing information. Every other entity
   * field is removed from that form (entity field data is edited on the
   * standard node Edit form).
   *
   * The entity is resolved from the request path rather than from route
   * parameters. Canvas serves its editor shell through a route match that
   * carries no entity_type/entity parameters, so reading them here always
   * yields NULL and the flag would never be set.
   *
   * @see \Drupal\canvas_override\Hook\CanvasOverrideHooks::libraryInfoAlter()
   * @see \Drupal\canvas_override\Hook\CanvasOverrideHooks::entityFormDisplayAlter()
   * @see \Drupal\canvas_override\Hook\CanvasOverrideHooks::formAlter()
   */
  #[Hook('js_settings_alter')]
  public function jsSettingsAlter(array &$settings, AttachedAssetsInterface $assets): void {
    $node = $this->canvasEditorNode();
    if (!$node instanceof NodeInterface) {
      return;
    }

    $node_type = $this->entityTypeManager->getStorage('node_type')->load($node->bundle());
    if (!$node_type instanceof NodeTypeInterface) {
      return;
    }
    if (!$node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE)) {
      return;
    }

    $settings['canvas']['hidePageDataPanel'] = TRUE;
  }

  /**
   * Implements hook_library_info_alter().
   *
   * Appends this module's editor behaviour to the Canvas editor library, so it
   * loads with the editor without patching Drupal Canvas. Canvas ships its
   * editor as a prebuilt bundle, so behaviour that has to change inside the
   * editor is added alongside it rather than compiled into it.
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(array &$libraries, string $extension): void {
    if ($extension !== 'canvas' || !isset($libraries['canvas-ui'])) {
      return;
    }

    $libraries['canvas-ui']['dependencies'][] = 'canvas_override/editor';
  }

  /**
   * Returns the node being edited in the Canvas editor, if any.
   *
   * Resolves both the route parameters (when Drupal upcasts them) and the
   * `/canvas/editor/node/{nid}` request path (when it does not).
   */
  private function canvasEditorNode(): ?NodeInterface {
    $entity = $this->routeMatch->getParameter('entity');
    if ($entity instanceof NodeInterface
      && $this->routeMatch->getParameter('entity_type') === 'node') {
      return $entity;
    }

    $path = $this->requestStack->getCurrentRequest()?->getPathInfo() ?? '';
    if (!\preg_match('#^/canvas/editor/node/(\d+)#', $path, $matches)) {
      return NULL;
    }

    $node = $this->entityTypeManager->getStorage('node')->load($matches[1]);
    return $node instanceof NodeInterface ? $node : NULL;
  }

  /**
   * Implements hook_menu_local_tasks_alter().
   *
   * Controls visibility of all three Canvas Override local task tabs based on
   * the current user's permissions. Only applies to content types that have
   * Canvas Override enabled.
   *
   * - Canvas Override tab: requires 'administer canvas override',
   *   'use canvas override', or 'use canvas override for {bundle}'.
   * - Reset Canvas layout tab: requires 'administer canvas override',
   *   'reset canvas layout', 'reset canvas layout for {bundle}',
   *   'use canvas override', or 'use canvas override for {bundle}'.
   * - Edit template tab: requires 'edit canvas default template' or
   *   'administer canvas override'. This only hides the tab: access to it
   *   comes from Canvas ('administer content templates').
   */
  #[Hook('menu_local_tasks_alter', order: new OrderAfter(modules: ['drupal_cms_helper']))]
  public function menuLocalTasksAlter(array &$data, string $route_name, RefinableCacheableDependencyInterface &$cacheability): void {
    if ($route_name !== 'entity.node.canonical' && $route_name !== 'entity.node.edit_form') {
      return;
    }

    $node = $this->routeMatch->getParameter('node');
    if (!$node instanceof NodeInterface) {
      return;
    }

    $node_type = $this->entityTypeManager->getStorage('node_type')->load($node->bundle());
    if (!$node_type instanceof NodeTypeInterface) {
      return;
    }

    // The tab set varies by the node type's setting, the user's permissions
    // and the node itself (its label is embedded in the hx-confirm message).
    // Record all of that before any early return, so enabling/disabling the
    // setting or changing permissions invalidates cached local tasks.
    $cacheability->addCacheableDependency($node_type);
    $cacheability->addCacheContexts(['user.permissions']);
    $cacheability->addCacheableDependency($node);

    if (!$node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE)) {
      return;
    }

    $account = \Drupal::currentUser();
    $bundle = $node->bundle();
    $is_admin = $account->hasPermission('administer canvas override');
    $can_use = $account->hasPermission('use canvas override')
      || $account->hasPermission("use canvas override for $bundle");

    // Canvas Override tab: hide if the user cannot use canvas override.
    if (isset($data['tabs'][0]['canvas_override.node.canvas'])) {
      if (!$is_admin && !$can_use) {
        unset($data['tabs'][0]['canvas_override.node.canvas']);
      }
    }

    // Reset Canvas layout tab: hide if the user cannot reset layouts. Otherwise
    // wire it to confirm and reset through HTMX: clicking it asks for
    // confirmation (hx-confirm, the browser's native prompt), then posts to the
    // reset endpoint, which clears the layout and sends an HX-Redirect back to
    // the content. No dialog markup or CSS is involved. The link's href still
    // points at the standalone confirmation form, so without JavaScript it falls
    // back to a normal confirm page.
    if (isset($data['tabs'][0]['canvas_override.node.canvas.reset'])) {
      $can_reset = $account->hasPermission('reset canvas layout')
        || $account->hasPermission("reset canvas layout for $bundle");
      if (!$is_admin && !$can_use && !$can_reset) {
        unset($data['tabs'][0]['canvas_override.node.canvas.reset']);
      }
      elseif (isset($data['tabs'][0]['canvas_override.node.canvas.reset']['#link'])) {
        // Put a REAL CSRF token in the hx-post URL.
        //
        // Url::toString() cannot produce one here. The url_generator service is
        // MetadataBubblingUrlGenerator, which always generates WITH bubbleable
        // metadata and bubbles it into the active render context, whatever the
        // caller asks for. RouteProcessorCsrf therefore takes its placeholder
        // branch and sets `token` to Crypt::hashBase64($path) -- a hash of the
        // PATH, not a token -- registering the lazy builder that replaces it in
        // #attached['placeholders'].
        //
        // hook_menu_local_tasks_alter() runs with no render context, so that
        // bubbling goes nowhere: the placeholder reaches the browser verbatim
        // and the POST is rejected with "'csrf_token' URL query argument is
        // invalid". Being a hash of the path it is byte-identical for every
        // user on every site, which makes the failure look like a stale token
        // rather than a missing one. $cacheability cannot carry the attachment
        // either -- it is a RefinableCacheableDependencyInterface, so contexts,
        // tags and max-age only.
        //
        // So swap the placeholder the generator produced for the token core
        // would have rendered into it, and add the 'session' cache context that
        // a real token requires.
        // @see \Drupal\Core\Access\RouteProcessorCsrf::processOutbound()
        // @see \Drupal\Core\Render\MetadataBubblingUrlGenerator::generateFromRoute()
        //
        // The route may be missing from the router table when newer module
        // code runs against a stale router (a deploy before the cache
        // rebuild). The HTMX confirm shortcut is an enhancement only -- the
        // tab's href already points at the standalone confirm form -- so a
        // missing route must degrade to that fallback, not fatal every page
        // that renders local tasks.
        $post_url = NULL;
        try {
          $reset_url = Url::fromRoute('canvas_override.node.canvas.reset.do', ['node' => $node->id()]);
          $reset_path = $reset_url->getInternalPath();
          $post_url = str_replace(
            Crypt::hashBase64($reset_path),
            $this->csrfToken->get($reset_path),
            $reset_url->toString(),
          );
        }
        catch (RouteNotFoundException) {
          // Leave $post_url NULL: the tab falls back to the confirm form.
        }
        if ($post_url !== NULL) {
          $cacheability->addCacheContexts(['session']);
          $message = (string) $this->t('Reset the Canvas layout for "@title"? This removes the custom layout and restores the default @type layout, and cannot be undone.', [
            '@title' => $node->label(),
            '@type' => $node_type->label(),
          ]);
          $link = &$data['tabs'][0]['canvas_override.node.canvas.reset']['#link'];
          $link['localized_options']['attributes']['hx-post'] = $post_url;
          $link['localized_options']['attributes']['hx-confirm'] = $message;
          $link['localized_options']['attributes']['hx-swap'] = 'none';
        }
        // The core/htmx library is attached from the node build (entityViewAlter)
        // so it survives admin themes that re-render the local tasks.
      }
    }

    // Edit template tab: hide if the user cannot edit the shared template.
    if (isset($data['tabs'][0]['entity.node.template'])) {
      $can_edit_template = $account->hasPermission('edit canvas default template')
        || $account->hasPermission("edit canvas default template for $bundle");
      if (!$is_admin && !$can_edit_template) {
        unset($data['tabs'][0]['entity.node.template']);
      }
    }
  }

  /**
   * Adds a component_tree field to the content type and configures the display.
   *
   * Does nothing more than keep the field storage locked when the content
   * type already has the field.
   */
  public static function ensureCanvasField(string $bundle): void {
    $field_name = CANVAS_OVERRIDE_FIELD_NAME;

    $storage = FieldStorageConfig::loadByName('node', $field_name);
    if (!$storage) {
      $storage = FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'type' => 'component_tree',
        'settings' => [],
        'locked' => TRUE,
      ]);
      $storage->save();
    }
    elseif (!$storage->isLocked()) {
      $storage->setLocked(TRUE)->save();
    }

    // Only a content type that does not have the field yet is set up. This
    // runs on every save of an enabled content type, and a display the site
    // builder changed since must stay as they left it.
    if (FieldConfig::loadByName('node', $bundle, $field_name)) {
      return;
    }

    if (!FieldConfig::loadByName('node', $bundle, $field_name)) {
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => 'Canvas Layout',
        // One layout for every translation. The Canvas editor only edits the
        // default translation, so a per-language copy could not be edited.
        'translatable' => FALSE,
      ])->save();
    }

    // Only displays that exist get the field. Creating a "full" display would
    // stop the full view falling back to "default" and hide every field the
    // new display does not list; the page renders the layout from the field
    // either way.
    $display_storage = \Drupal::entityTypeManager()->getStorage('entity_view_display');
    foreach (['full', 'default'] as $view_mode) {
      $display = $display_storage->load("node.$bundle.$view_mode");
      if ($display instanceof EntityViewDisplayInterface && !$display->getComponent($field_name)) {
        $display->setComponent($field_name, [
          'label' => 'hidden',
          'type' => 'canvas_naive_render_sdc_tree',
          'weight' => -2,
        ])->save();
      }
    }

    \Drupal::messenger()->addStatus(\t('A Canvas layout field has been added to this content type. Each content item will have its own Canvas layout editable from the <strong>Canvas</strong> tab.'));
  }

  /**
   * Returns the view modes that render the per-content layout.
   *
   * The full view is the page. search_index renders the same layout so search
   * indexes (core Search, or a Search API "Rendered HTML output" field on that
   * view mode) hold the text editors placed in the Canvas editor. Sites change
   * the list with the canvas_override.layout_view_modes container parameter
   * in a services.yml file.
   *
   * @return string[]
   *   View mode machine names.
   */
  public static function layoutViewModes(): array {
    $parameter = 'canvas_override.layout_view_modes';
    if (\Drupal::hasContainer() && \Drupal::getContainer()->hasParameter($parameter)) {
      return array_values((array) \Drupal::getContainer()->getParameter($parameter));
    }
    return ['full', 'search_index'];
  }

}
