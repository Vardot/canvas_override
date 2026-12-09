# Canvas Override

Lets site builders enable per-content Canvas-based layout editing on the full content view mode for selected content types.

## Overview

Canvas Override provides Layout Builder-style per-content layout overrides using the [Canvas](https://www.drupal.org/project/canvas) module. When enabled for a content type, each content item can have its own Canvas layout stored in a `field_canvas_layout` field. Content without a custom layout falls back to the shared ContentTemplate default for the content type.

## Requirements

- Drupal ^11.4.8 (the minimum Canvas 1.14 requires) or ^12
- [drupal/canvas](https://www.drupal.org/project/canvas) ~1.14

## Installation

```bash
composer require drupal/canvas_override
drush en canvas_override
```

### Canvas without the #3567225 patch

Canvas ships `Drupal\canvas\Storage\ComponentTreeLoader` as a `final` class, and
several Canvas services type-hint that concrete class. The
[#3567225](https://www.drupal.org/project/canvas/issues/3567225) patch that
un-finalises it is **optional**: stock Canvas works, and that is what CI tests.

When that patch is **not** applied, Canvas Override ships its own copy of that
class (`canvas-compat/ComponentTreeLoader.php` — Canvas's file with `final`
removed and the constructor properties made `protected`) and loads it under
Canvas's own class name through a prepended autoloader registered in
`canvas_override.class_override.php`. Everything else then behaves exactly as it
does on a patched site.

This only happens when the installed Canvas actually declares the class as
`final`. On a patched Canvas — or any Canvas release that no longer marks it
`final` — the autoloader stands aside and Canvas's real class is used, so a
patched site never runs the copy.

Consequences worth knowing:

- The copy must be re-synced with Canvas's `src/Storage/ComponentTreeLoader.php`
  on every Canvas release (re-apply the same two changes).
- The module must be installed **with Composer**, because the autoloader is
  registered through this package's `autoload.files` entry. Dropping the module
  into `web/modules/contrib/` by hand skips it, and the module then behaves as it
  does on any unpatched Canvas (per-content editing stays off).
- The copy is used only when Canvas's class is the one it was taken from: the
  same code apart from the two changes (comments and formatting are ignored).
  On any other Canvas release the replacement stands aside, Canvas's own class
  is used and per-content editing stays off, instead of a stale copy breaking
  Canvas. The copy is synced with Canvas 1.14.0, and `composer.json` requires
  `drupal/canvas` `~1.14`.
- If Canvas's class is already in memory before Composer's autoloader runs — for
  example under `opcache.preload` — the replacement stands aside and per-content
  editing stays off. It does not fail hard.

Verified on Drupal CMS 2.1 (Drupal 11.4.6) with an unpatched Canvas 1.10.1,
including with an optimized autoloader (`composer dump-autoload -o`). Note that
`--classmap-authoritative` is not usable with Drupal at all — core's database
driver classes are not in the Composer classmap — so it is not a supported
configuration for any Drupal site.

The durable fix remains upstream: land #3567225, ideally alongside a
`ComponentTreeLoaderInterface`.

### Moving a site to Canvas 1.14

Canvas Override 1.0.5 and earlier break on Canvas 1.14: their copy of
`ComponentTreeLoader` predates it. Update both packages in one Composer run,
then run the database updates:

```bash
composer require drupal/canvas:~1.14 drupal/canvas_override:<this release> -W
drush updatedb
drush cache:rebuild
```

No patch is needed. A site that applies the optional Canvas #3567225 PHP patch
must drop it or replace it with one rerolled for Canvas 1.14 in the same run:
the earlier patch does not apply to 1.14.

On Canvas 1.14, exposed slots belong to Canvas: each is a `canvas_slot_`
component tree field that Canvas edits and renders itself, and Canvas Override
steps aside for a content template that exposes one. `drush updatedb` moves a
slot stored by earlier versions into such a field, with each content item's
slot content. Canvas Override keeps the full per-content layout.

## Configuration

1. Go to **Structure > Content types** and edit a content type.
2. Open the **Canvas layout** fieldset in the vertical tabs.
3. Check **Enable per-node Canvas layout editing on the full content view mode**.
4. Save the content type.

This automatically:
- Creates a `field_canvas_layout` (component_tree) field on the content type.
- Configures the `full` and `default` view displays to render it.

## Usage

Once enabled for a content type, editors see a **Canvas** tab on each content item. Clicking it opens the per-content Canvas editor where they can visually compose a unique page layout.

### Routes

| Path | Description |
|------|-------------|
| `/node/{node}/canvas` | Open the per-content Canvas editor |
| `/node/{node}/canvas/reset` | Confirm and reset the content layout to the content type default |

The shared ContentTemplate default layout is edited through the **Edit
template** tab that Canvas itself provides on content. Canvas Override limits
that tab to users with the **Edit Canvas default template** permission (or the
per-type variant). That permission only hides the tab: opening and saving the
template still needs Canvas's **Administer content templates**.

### Permissions

Canvas Override provides three permission levels:

- **Administer Canvas Override** — Enable or disable Canvas Override on content types.
- **Use Canvas Override for all content types** — Edit per-content layouts on any enabled content type.
- **Use Canvas Override for [type]** — Edit per-content layouts for a specific content type (generated dynamically).

## How It Works

- When content has a non-empty `field_canvas_layout`, its rendered output is
  replaced entirely with the per-content Canvas layout. Content without a
  custom layout falls back to the shared ContentTemplate default.
- Content type forms include a **Canvas layout** fieldset where administrators
  can enable or disable per-content layout editing.
- The `field_canvas_layout` field is created automatically when Canvas Override
  is enabled on a content type, including during config imports and recipe
  installations.
- Content fields (body, images, etc.) are hidden from the Canvas editor's Page
  data panel. Editors use the standard Drupal edit form for field data and the
  Canvas editor for layout.
- A **Canvas** operation link appears in content listings for users with the
  appropriate permission who can also edit that content item.

For more details, see the [documentation](docs/index.md).

## Testing

Canvas Override ships two layers of automated tests:

- **Automated functional acceptance testing** with
  [varbase-e2e](https://www.npmjs.com/package/varbase-e2e) (Playwright +
  Cucumber-js) under `tests/features/`, split into a Drupal Standard suite and
  a Drupal CMS suite. It drives a real browser to verify the content type form,
  the Canvas tabs, the per-content editor redirect, the reset action, tab
  access control, permission registration and accessibility.
- **PHPUnit** kernel / functional-javascript / unit coverage under `tests/src/`.

```bash
corepack enable && yarn install
yarn playwright install --with-deps chromium
LAUNCH_URL="https://your-site.ddev.site" yarn test            # Drupal Standard
LAUNCH_URL="https://your-site.ddev.site" yarn test:drupalcms  # Drupal CMS
```

See the [Testing documentation](docs/4-testing/0-overview.md) for setup, the
GitLab CI pipeline and the `gitlab-ci-local` runner.

## Maintainer

[Vardot](https://www.drupal.org/vardot)

## License

GPL-2.0-or-later
