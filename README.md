# Navigation (`ProcessWire\Navigation`)

> **Documentation:** [docs.totoglu.com/navigation/](https://docs.totoglu.com/navigation/)

`Navigation` (`trk/processwire-navigation`) is a multi-menu, hierarchical navigation tree and Schema.org breadcrumb module suite for ProcessWire. Menus live in version-controlled YAML/PHP files (`site/navigation/*.yaml`) or in the database through `Setup > Navigation`, supporting up to 10 nesting levels, per-menu custom fields, multi-language node labels, automatic page and entry cache invalidation, and semantic HTML rendering (`MarkupNavigation`).

See [API.md](API.md) for complete public signatures and [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for layering boundaries, target adapters, and security rules.

## Requirements

- **PHP:** `>= 8.4`
- **ProcessWire:** `>= 3.0.271`
- **Required Modules:** `Inertia`, `React`, `Entries`
- **Optional CLI Integration:** `trk/processwire-console` (`php vendor/bin/wire`) for `navigation:*` and `make:navigation` commands

## Installation

```bash
composer require trk/processwire-navigation
php vendor/bin/wire module:refresh --json
php vendor/bin/wire module:install --name=Navigation --json
```

> [!NOTE]
> Installing `Navigation` automatically installs `MarkupNavigation` and `ProcessNavigation` (`Setup > Navigation`) and provisions the `navigation` and `navigation-admin` permissions.

## Quick Start

### 1. Define a Menu Schema (`site/navigation/main.yaml`)

Starter examples are bundled in [examples/main.yaml](examples/main.yaml) and [examples/footer.yaml](examples/footer.yaml).

```yaml
title: "Main Header Navigation"
description: "Primary site navigation bar with promotional badges and icons."
icon: menu-2
maxDepth: 3
cacheTtl: 3600
includeHiddenPages: false
permission: navigation
fields:
  subtitle:
    type: text
    label: "Subtitle / Promo Tagline"
    icon: typography
    useLanguages: true
    inheritLanguage: true
  badge_text:
    type: text
    label: "Badge Pill Text"
    icon: tag
    useLanguages: true
    inheritLanguage: true
```

### 2. Render Menus and Breadcrumbs in Templates

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

/** @var ProcessWire $wire */
/** @var Page $page */
/** @var Sanitizer $sanitizer */
/** @var Navigation $navigation */
$navigation = $wire->navigation;

// 1. Render semantic HTML menu with a built-in class preset and inline vector icons
echo $navigation->render('main', [
	'preset' => 'tailwind',
	'maxDepth' => 2,
	'renderIcons' => true,
]);

// 2. Render breadcrumbs + Schema.org BreadcrumbList JSON-LD
echo $navigation->renderBreadcrumbs($page, [
	'menu' => 'main',
	'schemaJsonLd' => true,
]);

// 3. Traverse the resolved NavigationTree directly for custom mega-menus
$tree = $navigation->tree('main');
foreach ($tree->nodes() as $node) {
	$activeClass = $node->isActiveTrail() ? ' is-active' : '';
	$url = $sanitizer->entities($node->url);
	$title = $sanitizer->entities($node->title);
	$badge = $sanitizer->entities((string) $node->getCustom('badge_text', ''));
	echo "<a href=\"{$url}\" class=\"nav-link{$activeClass}\">{$node->iconSvg(16)}{$title}</a>";
	if ($badge !== '') {
		echo "<span class=\"nav-badge\">{$badge}</span>";
	}
}
```

### 3. Manage Menus and Trees in `Setup > Navigation`

`ProcessNavigation` (`extends ProcessReact`) renders an AppShell React workspace integrated with `ProcessReactWorkspace`:

- **Categorized Menu Sidebar and Actions:** Each permitted menu appears under the **Menus** sidebar section with its icon and live node count, while administrators (`navigation-admin`) also see the **Manage** section (**New Menu** and **Import JSON**) across both the Workspace and Menu Settings screens, plus an **Actions** dropdown with **Menu Settings**, **Refresh**, **Clear Cache**, **Import** (JSON modal or `?import=1`), **Export JSON**, and **Export All**.
- **Interactive Tree Builder:** Drag-and-drop and buffered keyboard reordering (`Space` to grab, `Arrow` keys to move, `Space` to commit in one request, `Escape` to cancel) run alongside inline row controls (`indent`, `outdent`, `toggleNode`, `duplicateNode`, `deleteNode`) guarded by a single-flight action lock and WCAG focus restoration (including across drawer saves and deletes). `STATUS_LOCKED` nodes display a `Locked` badge and block drag, indent, outdent, toggle, and delete mutations.
- **Node Drawer and Menu Settings:** Adding or editing nodes opens the right-side `Sheet` drawer (`ProcessNavigationDrawerNodeForm`) with a virtual `InputfieldReactLink` control (`target_link`), searchable `combobox` for `children_sort_field`, `EntryEditorTabs` (`Content` and `Settings` with Danger Zone delete on saved items), and `POST` `InputfieldFileAjax=1` uploads for custom YAML fields. Menu creation and settings (`./edit-menu/`) delegate to `Entries` `DualSourceRecordEditor` with 10-version revision history, YAML override support, DB-only deletion, and co-editor `EditPresenceBanner` notifications.

## Configuration

Menu definitions (`site/navigation/{handle}.yaml` or database collection `navigation-menus`) accept these settings:

| Setting | Type | Default | Description |
|---|---|---|---|
| `title` | `string` | Handle title-cased | Display name shown in `Setup > Navigation` and default `<nav aria-label>`. |
| `handle` | `string` | Filename slug | Lowercase identifier (`[a-z0-9_-]`) used in `$navigation->tree($handle)` and `$navigation->render($handle)`. |
| `description` | `string` | `''` | Optional administrative note describing where the menu is rendered. |
| `icon` | `string` | `'menu-2'` | Vector icon identifier displayed on workspace tabs and dashboard cards. |
| `maxDepth` | `int` | `3` | Maximum nesting levels allowed in this menu (`1..10`). |
| `cacheTtl` | `int` | `3600` | `WireCache` lifetime in seconds for resolved trees (`0` disables persistent caching). |
| `includeHiddenPages` | `bool` | `false` | Whether nodes targeting `Page::statusHidden` pages remain visible on the frontend. |
| `permission` | `string` | `''` | Optional non-numeric ProcessWire permission required to edit items in this menu (invalid names fail closed). |
| `fields` | `array` | `[]` | Optional custom `Entries` field definitions attached to nodes of this menu (`navigation-node-{handle}`). |

### Built-in Node Types (`node_type`) and Target Adapters

Nodes support multi-language `title` and `description` fields, an optional root-level (`depth === 0`) `panel_handle` populated via `Navigation::panelOptions` hooks, custom `NodeTargetResolverInterface` adapters, and five built-in adapters:

- **`page` (`PageTargetAdapter`):** Links to a ProcessWire `Page` with localized title inheritance, optional `override_title`, `?query#hash` URL suffix, and automatic `sync_status` visibility tracking.
- **`url` (`UrlTargetAdapter`):** Custom internal, external, `#anchor`, `mailto:`, or `tel:` links sanitized by `NavigationSelectorGuard` (blocking dangerous schemes, protocol-relative URLs, `@` userinfo, backslashes, and missing hosts).
- **`entry` (`EntryTargetAdapter`):** Links to a standalone collection `Entries` `EntryItem` (`kind === 'collection'`, `page_id === 0`, `depth === 0`), failing closed on internal, unregistered, or unviewable blueprints and resolving `Blueprint::formatPreviewUrl()` or localized `slug` values.
- **`passive` (`PassiveTargetAdapter`):** Non-clickable section headings (`heading`), `<li aria-hidden="true"><span role="separator"></span></li>` dividers (`divider`, cannot have children), or plain text items (`text`).
- **`children` (`PageChildrenTargetAdapter`):** Dynamically expands child `Page` items under `target_page` (or splices siblings inline when `children_inline=true`), enforcing `FieldtypePassword` and `Field::$useRoles` sort-field checks, `children_sort_dir` (`asc` or `desc`), and `children_limit` (`1..100`).

## Hooks & Events

Primary service and rendering methods are hookable: `Navigation::tree`, `Navigation::breadcrumbs`, `Navigation::render`, `Navigation::renderBreadcrumbs`, `Navigation::renderJsonLd`, `Navigation::saveMenu`, `Navigation::deleteMenu`, `Navigation::createNode`, `Navigation::saveNode`, `Navigation::moveNode`, `Navigation::indentNode`, `Navigation::outdentNode`, `Navigation::moveNodeSibling`, `Navigation::reorderTree`, `Navigation::duplicateNode`, `Navigation::deleteNode`, `Navigation::clearCache`, `Navigation::export`, `Navigation::exportJson`, `Navigation::import`, `Navigation::dispatchEvent`, `Navigation::panelOptions`, `MarkupNavigation::renderTree`, `MarkupNavigation::renderBreadcrumbs`, and `MarkupNavigation::renderJsonLd`.

External modules with `'autoload' => false` can declare `'navigationHooks' => ['Navigation::panelOptions']` (or `true`) in `getModuleInfo()` so `Navigation` loads them lazily on first matching hook call.

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

/** @var ProcessWire $wire */
$wire->addHookAfter('Navigation::dispatchEvent', function (HookEvent $event): void {
	$eventName = (string) $event->arguments(0);
	/** @var array<string, mixed> $data */
	$data = (array) $event->arguments(1);

	$event->wire()->log->save(
		'navigation-audit',
		sprintf('Event %s triggered for menu %s', $eventName, (string) ($data['menu'] ?? 'all'))
	);
});
```

### Optional Headless REST Integration (`src/Integration/Headless/`)

When `Headless` is installed, `Navigation` declares `'headlessProviders' => ['navigation']` and mounts:
- `GET /api/v1/navigation` (sanitized metadata via `MenuDefinition::toPublicArray()`, omitting internal permission, blueprint, cache TTL, hidden-page flags, source, entry ID, and sensitive/role-restricted custom fields)
- `GET /api/v1/navigation/breadcrumbs` and `GET /api/v1/navigation/{handle}/breadcrumbs` (isolating missing or forbidden `page_id`/`path` queries with `newNullPage()`)
- `GET /api/v1/navigation/{handle}` (resolved public tree)
- `POST /api/v1/navigation/{handle}/reorder` (flat `{"nodes": [...]}` payload requiring an authenticated principal, `navigation:write` scope, and `canEditMenu()`)

Lifecycle events (`navigation.saved`, `navigation.reordered`, `navigation.deleted`) forward automatically as Headless webhooks.

## CLI Integration

Run CLI commands through `php vendor/bin/wire`:

| Command | Arguments & Options | Description |
|---|---|---|
| `php vendor/bin/wire navigation:list` | `[--json]` | List registered menus, sources (`yaml`, `db`, `hybrid`), max depth, cache TTL, and node counts. |
| `php vendor/bin/wire make:navigation` | `<handle> [--title=...] [--max-depth=3] [--icon=menu-2] [--db] [--dry-run] [--force] [--json]` | Scaffold `site/navigation/<handle>.yaml` or create a database-backed menu (`--force` updates existing). |
| `php vendor/bin/wire navigation:clear` | `[--menu=<handle>] [--json]` | Clear L1 in-memory, `WireCache`, and menu registry caches for one or all menus. |
| `php vendor/bin/wire navigation:export` | `[path] [--menu=<handle>] [--stdout] [--json]` | Export one or all menus and hierarchical node trees to portable JSON. |
| `php vendor/bin/wire navigation:import` | `<path> [--mode=upsert\|replace\|skip] [--dry-run] [--force] [--json]` | Import menus and node trees from JSON (up to 10 MB, 500 menus, 5,000 nodes per menu, 20,000 total). |

> [!WARNING]
> Running `php vendor/bin/wire navigation:import <path> --mode=replace` deletes existing nodes in imported menus before writing. In non-interactive shells or with `--json`, `--force` (or `--dry-run`) is required or the command returns `CONFIRMATION_REQUIRED`.

## Security & Permissions

- **RBAC and Fail-Closed Menu Permissions:** `navigation` grants workspace access for permitted menus; `navigation-admin` grants schema creation, editing, import, export, and deletion. Per-menu `permission` values reject numeric strings (`ctype_digit`) via `NavigationSelectorGuard::sanitizePermissionName()`, persist `hasInvalidPermission = true` across L2 `WireCache`, and fail closed on `canEditMenu()`, `saveMenu()`, and `import()` (including `--dry-run`). Guest users are blocked across admin, workspace, and write endpoints.
- **URL, Attribute, Entity and Selector Hardening:** `NavigationSelectorGuard` iteratively decodes URLs to block `javascript:`, `data:`, `vbscript:`, protocol-relative (`//`, `/\`), `@` userinfo, backslashes, and missing hosts. Custom attributes are allowlisted (`class`, `id`, `title`, `target`, `rel`, `lang`, `hreflang`, `download`, `aria-*`, and `data-*` minus `data-hx-*` and `data-x-*`), and all non-passive `_blank` links enforce `rel="noopener noreferrer"`. System/admin/trash/404 pages, `FORBIDDEN_TEMPLATES`, `Template::flagSystem` templates, internal/non-standalone entries, and non-viewable `FieldtypePassword` / `Field::$useRoles` sort fields are blocked.
- **Filesystem, CSRF, Trash and Import Bounds:** YAML discovery and CLI file I/O enforce `!is_link()` and `realpath()` directory containment. State-changing workspace actions verify `$session->CSRF`, respect `$config->demo`, reject moving menus to `STATUS_TRASH`, reject non-scalar query/POST arrays cleanly, and enforce `NavigationPorter` caps (10 MB, 500 menus, 5,000 nodes/menu, 20,000 nodes total).
