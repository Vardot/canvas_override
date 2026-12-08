# Editing Per-Content Layouts

Learn how to use the Canvas editor to create unique layouts for individual content items.

## Overview

Once Canvas Override is enabled for a content type, editors can create unique
Canvas layouts for individual content items. Each content item gets its own
layout stored in a dedicated field, while the shared ContentTemplate default
remains unchanged.

**Key concept**: Canvas Override separates **layout** from **content**. The
Canvas editor handles visual layout (component arrangement, styling,
structure). Content fields (body, images, custom fields) are edited through the
standard Drupal content edit form.

## Opening the Canvas Editor

### From the Content Page

1. Navigate to the content item you want to customise.
2. Click the **Canvas** tab in the local tasks area.
3. The Canvas visual editor opens with the content's layout.

### From Content Listings

1. Go to **Content** (`/admin/content`).
2. Find the content item in the list.
3. Click the **Canvas** operation link in the operations column.

### Direct URL

Navigate to `/node/{id}/canvas` where `{id}` is the content item ID.

## First-Time Editing

When you open the Canvas editor on a content item for the first time, the
editor loads with a copy of the content type's shared ContentTemplate layout.
This gives you a starting point that matches the default look of the content
type.
A disabled ContentTemplate is not used: the page does not render it, so the
editor starts empty instead.

From here you can:

- **Rearrange** existing components by dragging them to new positions.
- **Add** new components from the component library.
- **Remove** components you don't need.
- **Link** component properties to entity fields.
- **Style** components using the Canvas editor controls.

Changes are saved to the content item's own `field_canvas_layout` field and do
**not** affect the ContentTemplate default or other content items.

The copy is only a starting point. If you publish without changing the layout,
for example after changing only the title, nothing is stored and the content
item keeps following the ContentTemplate, including later changes to it. The
same applies when you delete every component and publish: an empty layout means
the content item uses the ContentTemplate, and the editor shows the template's
components again the next time it opens.

### Content templates with an exposed slot

When the content type's ContentTemplate exposes a slot, the page always shows
the template's own components (the shared layout) and places this content
item's components in the exposed slot. The Canvas editor then starts empty and
shows only this content item's components: the shared template components are
edited on the ContentTemplate, not per content item, and do not appear in the
per-content editor. Components you add are shown in the exposed slot on the
page.

Content items whose layout was started with an earlier version may hold copies
of the template components. Those copies are not shown in the editor or on the
page; the content item's own components are kept and shown in the exposed
slot.

If the exposed slot is removed from the ContentTemplate later, content items
that hold only their own slot content keep showing it inside the template: in
the component that held the slot, or after the template's components when that
component was removed too. Content items whose layout holds copies of the
template components show their own full layout, as without an exposed slot.

## Editing Workflow

### Step 1: Open the Canvas Tab

Navigate to the content item and click the **Canvas** tab.

### Step 2: Modify the Layout

Use the Canvas drag-and-drop editor to customise the page:

- **Add components**: Open the Library panel to browse available components and
  drag them onto the canvas.
- **Move components**: Drag components to reorder or reposition them within
  sections.
- **Configure components**: Select a component and use the properties panel to
  adjust settings.
- **Remove components**: Select a component and delete it.

### Step 3: Save

Click **Save** in the Canvas editor to persist the layout. The per-content
layout is saved to the content item's `field_canvas_layout` field.

### Step 4: Preview

Navigate to the content item's view page to see the per-content layout
rendered on the front end.

## Editing Content Fields

Content fields (body text, images, taxonomy terms, custom fields) are **not**
edited inside the Canvas editor. Canvas Override removes them from the Canvas
editor's Page data panel to keep the editing experience focused on layout.

The Page data panel itself stays, without its tab label. When no component is
selected it shows the **title** and the **menu settings**, which you can change
and publish from the editor, and the publishing information (status, last
saved, author). When
a component is selected, the panel shows that component's settings. The tab
label is hidden only for the content item the editor was opened on: moving to
a Canvas page from inside the editor shows it again, as Canvas does.

To update field values:

1. Navigate to the content item.
2. Click the **Edit** tab (the standard Drupal content edit form).
3. Update fields as usual.
4. Save.

Field values are reflected in the Canvas layout through **field linking**.

### Field Linking

Editors can link component properties to entity fields. For example:

- A text component's content property linked to the **Body** field.
- An image component's source property linked to an **Image** field.
- A heading component linked to a custom **Subtitle** field.

When field values are updated through the edit form, the Canvas layout reflects
the changes automatically. This keeps content dynamic while giving the layout
its own visual structure.

## Resetting to the Default Layout

To discard a per-content layout and revert to the content type's shared
ContentTemplate default:

### Via the UI

1. Navigate to the content item.
2. Click the **Reset Canvas layout** tab.
3. Confirm in the prompt that appears. The layout is cleared only after you
   confirm, so it cannot be reset by accident.

### Via Direct URL

Navigate to `/node/{id}/canvas/reset`. The layout is only cleared after an
explicit confirmation, so it cannot be reset by accident or by following a
link.

### What Reset Does

- Clears the `field_canvas_layout` field value.
- With a newer draft pending (content moderation), the reset is saved on top
  of that draft, which stays a draft. The published version keeps its layout
  until the draft is published.
- The content reverts to the ContentTemplate default for its content type.
- The next time an editor opens the Canvas tab, the ContentTemplate layout is
  copied again as a fresh starting point.
- Other content items are not affected.
- On a translated content item, every translation is reset, because the
  layout is shared (see below).

## Translations

A content item has one Canvas layout, shared by all its translations. The
Canvas editor edits the default translation, so a separate layout per language
could not be edited. Text that must differ per language belongs in content
fields linked to components (see Field Linking above): each translation shows
its own field values in the shared layout.

The Canvas tab on a translation opens the same editor and the same layout.

Sites that enabled Canvas Override before this change created the layout
field as translatable. To share the layout there too, untick **Canvas Layout**
for each content type at
`/admin/config/regional/content-language`. Each translation then shows the
default translation's layout; a layout stored only on a translation is no
longer used.

## Routes Reference

| Path | Description |
|------|-------------|
| `/node/{id}/canvas` | Open the per-content Canvas editor |
| `/node/{id}/canvas/reset` | Reset layout to the ContentTemplate default |

## Best Practices

### Start From the Default

The first time you open the editor, the ContentTemplate layout is copied for
you. Modify it rather than starting from scratch — this ensures consistency
with the rest of the site.

### Use Field Linking

Link component properties to entity fields so content updates are reflected
automatically. This avoids having to update content in two places.

### Keep Overrides Intentional

Only create per-content layouts for pages that truly need a unique
presentation. Too many overrides make it harder to maintain consistency when
the default template changes.

### Test Before Publishing

Preview the content to verify the layout looks correct before publishing.
Check both desktop and mobile viewports.

### Reset When Done

After a promotion, campaign, or event ends, reset the layout to reduce
maintenance overhead. The content reverts to the shared default.

## Troubleshooting

### Canvas Tab Not Visible

Check that:
1. Canvas Override is enabled on the content type.
2. Your user account has at least one Canvas Override permission.
3. The cache is cleared: `drush cr`

See [Troubleshooting](../2-admins/2-troubleshooting.md) for more details.

### Changes Not Appearing on the Front End

- Verify you clicked **Save** in the Canvas editor.
- Clear the Drupal cache: `drush cr`
- Check that the content is using the `full` view mode.

### Required Field Errors When Saving

Canvas Override handles required field validation automatically. If you see
errors, ensure both Canvas and Canvas Override are updated to the latest
version. See [Troubleshooting](../2-admins/2-troubleshooting.md).

## Next Steps

- [Use Cases](2-use-cases.md) — Real-world scenarios for per-content layouts
- [Permissions](../2-admins/1-permissions.md) — Understanding who can edit
  per-content layouts
- [Configuration](../2-admins/0-configuration.md) — Managing Canvas Override
  settings
