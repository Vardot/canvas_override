# Services and Extension Points

Canvas Override's key services, third-party settings, and how to extend them.

## Services

### canvas_override.access_check

- **Class**: `CanvasTabAccessCheck`
- **Tag**: `access_check` (applies to `_canvas_override_access`)
- **Purpose**: Route access check for Canvas tab and reset routes.
- **Logic**: Checks user permissions (admin, global, or per-bundle) and
  verifies that Canvas Override is enabled on the node's content type.

### CanvasOverrideConstraintValidator

- **Class**: `CanvasOverrideConstraintValidator`
- **Decorates**: Canvas's `ComponentTreeMeetsRequirementsConstraintValidator`
- **Purpose**: Allows field linking (EntityField and HostEntityUrl prop
  sources) on per-content Canvas layouts.
- **Note**: The service ID must match the original class name for Drupal's
  `ClassResolver` to resolve it correctly.

### CanvasOverrideNotNullConstraint

- **Class**: `CanvasOverrideNotNullConstraint`, validated by
  `CanvasOverrideNotNullConstraintValidator`
- **Registered via**: `hook_validation_constraint_alter()`, run last. It puts
  this class on the `NotNull` plugin definition and keeps the class it replaces
  under the `canvas_override_inner_class` key.
- **Purpose**: During `canvas.api.*` requests on a node of an enabled content
  type, skips the NotNull check for configurable fields other than the title
  and the layout. Everywhere else it hands the value to the validator of the
  replaced class, so a module that swaps the NotNull constraint (for example
  Auto Entity Label) keeps its behaviour.

### CanvasOverrideComponentTreeLoader

- **Extends**: Canvas's `ComponentTreeLoader`
- **Registered via**: `CanvasOverrideServiceProvider::alter()`
- **Purpose**: Allows nodes to be treated as valid canvas entities. When a
  node's canvas field is empty (first editor open), copies the
  ContentTemplate default into the node's own field. When the ContentTemplate
  has an exposed slot, copies nothing: the node's field holds only its own
  slot content, and stored copies of template components are left out.

### CanvasOverrideUninstallValidator

- **Tag**: `module_install.uninstall_validator`
- **Purpose**: Refuses to uninstall Canvas Override while a content template
  for content exposes a slot, since Canvas renders an exposed slot on content
  only through this module's component tree loader. The content type form
  applies the same rule to turning Canvas Override off for one content type
  (`CanvasOverrideHooks::nodeTypeFormValidate()`).

### CanvasOverrideNodeViewBuilder

- **Extends**: Canvas's `ContentTemplateAwareViewBuilder`
- **Purpose**: Splits rendering between nodes with per-content layouts (rendered
  directly from `field_canvas_layout`) and nodes without (rendered via
  ContentTemplate).

## Node access while a layout is saved

Canvas validates every component's inputs again when a component tree field
is saved, and evaluates linked field values as the current user. A
per-content layout can hold linked fields, so `hook_node_access()` allows
viewing an unpublished node of an enabled content type while it is being
saved, and only to that validation (Canvas's component tree item
`preSave()` and `postSave()`). The node access cache is cleared in
`hook_node_presave()`, `hook_node_insert()` and `hook_node_update()`, so the
access is not reused afterwards. Without it, saving such a node unpublished
(a draft, or a scheduled unpublish on cron) failed with "Access denied"
for anyone without "view any unpublished content".

## Third-Party Settings

Canvas Override uses Drupal's third-party settings on `NodeType` entities:

| Key | Type | Description |
|-----|------|-------------|
| `canvas_override.enabled` | `bool` | Whether per-content Canvas layouts are enabled for this content type |

### Reading the Setting

```php
$enabled = $node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE);
```

### Setting Programmatically

```php
$node_type->setThirdPartySetting('canvas_override', 'enabled', TRUE);
$node_type->save();
```

## Field Creation

The `ensureCanvasField()` static method creates and configures the
`field_canvas_layout` field on a content type:

```php
CanvasOverrideHooks::ensureCanvasField('article');
```

This creates:

- Field storage (type: `component_tree`, locked).
- Field config (label: "Canvas Layout").
- View display on `full` and `default` view modes with the
  `canvas_naive_render_sdc_tree` formatter.

## Next Steps

- [Architecture](0-architecture.md) — High-level design overview
- [API Reference](2-api-reference.md) — Key classes and methods
