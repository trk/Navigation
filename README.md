# Navigation (`ProcessWire\Navigation`)

**Navigation** (`trk/processwire-navigation`) is a multi-menu, hierarchical navigation tree and Schema.org breadcrumb management module suite for ProcessWire. Menus can be defined declaratively in version-controlled YAML/PHP files (`site/navigation/*.yaml`) or managed in the database through `Setup > Navigation`, with support for up to 10 hierarchy levels, per-menu custom fields, localized node labels, automatic page lifecycle synchronization, and semantic HTML rendering (`MarkupNavigation`).

See [API.md](API.md) for complete public signatures and [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for layering boundaries, target adapters, and security guardrails.

## Requirements

- **PHP:** `>= 8.4`
- **ProcessWire:** `>= 3.0.271`
- **Required Modules:** `Inertia`, `React`, `Entries`
- **Optional CLI Integration:** `trk/processwire-console` (`vendor/bin/wire`) for `navigation:*` and `make:navigation` commands

## Installation

```bash
composer require trk/processwire-navigation
php vendor/bin/wire module:refresh --json
php vendor/bin/wire module:install --name=Navigation --json
```

Installing `Navigation` automatically installs `MarkupNavigation` and `ProcessNavigation` (`Setup > Navigation`) and creates the `navigation` and `navigation-admin` permissions.

## Quick Start

### 1. Define a Menu Schema (`site/navigation/main.yaml`)

```yaml
title: "Main Header Navigation"
description: "Primary site navigation bar supporting promotional badges and icons."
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

### 2. Render Menus & Breadcrumbs in Templates

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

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

## Admin Workspace & AppShell (`Setup > Navigation`)

`ProcessNavigation` (`extends ProcessReact`) exposes an AppShell React control plane integrated with `ProcessReactWorkspace`:

- **Menu Sidebar Navigation (`Navigation/Workspace`):** `AppShell` displays each permitted menu in `navItems` with its icon and live node count badge.
- **Record Header & Actions:** Administrators have quick access to a primary **New Menu** (`./edit-menu/`) button and a single consolidated **Actions** dropdown containing **Menu Settings** (`./edit-menu/?handle=...`), **Refresh**, **Clear Cache**, and (with separator) **Import** (Workspace JSON Import dialog or `?import=1`), **Export JSON**, and **Export All**.
- **Interactive Tree Builder:** Drag-and-drop / keyboard `SortableHandle` sorting (`reorderTree`) and inline row controls (`indent`, `outdent`, `toggleNode`, `duplicateNode`, `deleteNode`, `openEditNode`, `openCreateNode`) mutate the tree atomically inside a transaction, while `STATUS_LOCKED` nodes show a `Locked` badge and block drag/indent/outdent/toggle/delete/cascade-delete mutations.
- **Slide-Over Node Drawer & `Entries/RecordEditor` Menu Settings:** Creating (`Add Link`, `Add Page Children`, `Add Heading`, `Add Divider`, `Add Text`) or editing nodes opens the canonical slide-over `Sheet` drawer (`ProcessNavigationDrawerNodeForm`), instantiating standalone virtual `InputfieldReactLink` (`target_link` projected to/from indexed columns by `NodePayloadMapper`), projecting `EntryEditorTabs` (`Content`, and `Settings` with `_entries_item_status` plus Danger Zone `_entries_delete_confirm` confirmation modal on saved items, `sluggable: false`) alongside `POST` `InputfieldFileAjax=1` uploads on custom YAML menu fields. Menu creation and settings (`./edit-menu/`) delegate to `$entries->recordEditor()` (`DualSourceRecordEditor` rendering `Entries/RecordEditor`) with revisions (`revisions: 10`), DB-only delete, YAML override support, and real-time co-editor `EditPresenceBanner` notifications.

## Configuration

Menu definitions (`site/navigation/{handle}.yaml` or database collection `navigation-menus`) support:

| Setting | Type | Default | Description |
|---|---|---|---|
| `title` | `string` | Handle title-cased | Display name shown in `Setup > Navigation` and default `<nav aria-label>`. |
| `handle` | `string` | Filename slug | Lowercase identifier (`[a-z0-9_-]`) used in `$navigation->tree($handle)` and `$navigation->render($handle)`. |
| `description` | `string` | `''` | Optional administrative note describing where the menu is rendered. |
| `icon` | `string` | `'menu-2'` | Vector icon identifier displayed on workspace tabs and dashboard cards. |
| `maxDepth` | `int` | `3` | Maximum nesting levels allowed in this menu (`1..10`). |
| `cacheTtl` | `int` | `3600` | `WireCache` lifetime in seconds for resolved trees (`0` disables persistent caching). |
| `includeHiddenPages` | `bool` | `false` | Whether nodes targeting `Page::statusHidden` pages remain visible on the frontend. |
| `permission` | `string` | `''` | Optional ProcessWire permission name required to edit items in this menu. |
| `fields` | `array` | `[]` | Optional custom `Entries` field definitions attached to nodes of this menu (`navigation-node-{handle}`). |

### Built-in Node Types (`node_type`) & Target Adapters

Navigation nodes support multi-language `title` and `description` fields, an optional root-level (`depth === 0`) `panel_handle` supplied via `Navigation::panelOptions` hooks, and five built-in target adapters:

- **`page` (`PageTargetAdapter`):** Links to a ProcessWire `Page` with localized title inheritance, optional `override_title`, `?query#hash` URL suffix, and automatic `sync_status` visibility tracking.
- **`url` (`UrlTargetAdapter`):** Custom internal, external, `#anchor`, `mailto:`, or `tel:` links sanitized by `NavigationSelectorGuard`.
- **`entry` (`EntryTargetAdapter`):** Links to a `Entries` `EntryItem` (rejecting internal `hidden`/internal types) with localized title inheritance and `Blueprint::formatPreviewUrl()` resolution.
- **`passive` (`PassiveTargetAdapter`):** Non-clickable section headings (`heading`), `<li role="separator">` dividers (`divider`), or plain text items (`text`).
- **`children` (`PageChildrenTargetAdapter`):** Dynamically expands child `Page` items under `target_page` (or splices siblings inline when `children_inline=true`), with allowlisted `children_sort_field`, `children_sort_dir` (`asc` | `desc`), and clamped `children_limit` (`1..100`).

## Hooks & Events

All primary service and rendering methods are hookable: `Navigation::tree`, `Navigation::breadcrumbs`, `Navigation::render`, `Navigation::renderBreadcrumbs`, `Navigation::renderJsonLd`, `Navigation::saveMenu`, `Navigation::deleteMenu`, `Navigation::createNode`, `Navigation::saveNode`, `Navigation::moveNode`, `Navigation::indentNode`, `Navigation::outdentNode`, `Navigation::moveNodeSibling`, `Navigation::reorderTree`, `Navigation::duplicateNode`, `Navigation::deleteNode`, `Navigation::clearCache`, `Navigation::export`, `Navigation::exportJson`, `Navigation::import`, `Navigation::dispatchEvent`, `Navigation::panelOptions`, `MarkupNavigation::renderTree`, `MarkupNavigation::renderBreadcrumbs`, and `MarkupNavigation::renderJsonLd`.

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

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

## CLI Integration (`vendor/bin/wire`)

| Command | Arguments & Options | Description |
|---|---|---|
| `navigation:list` | `[--json]` | List all registered menus, sources (`yaml`, `db`, `hybrid`), max depth, cache TTL, and node counts. |
| `make:navigation` | `<handle> [--title=...] [--max-depth=3] [--icon=menu-2] [--db] [--dry-run] [--force] [--json]` | Scaffold `site/navigation/<handle>.yaml` or create a database-backed menu. |
| `navigation:clear` | `[--menu=<handle>] [--json]` | Clear L1 in-memory, `WireCache`, and menu registry caches for one or all menus. |
| `navigation:export` | `[path] [--menu=<handle>] [--stdout] [--json]` | Export one or all menus and hierarchical node trees to portable JSON. |
| `navigation:import` | `<path> [--mode=upsert\|replace\|skip] [--dry-run] [--force] [--json]` | Import menus and node trees from JSON (`--mode=replace` non-interactively or with `--json` requires `--force`; max 10 MB). |

## Optional Sibling Integrations (`src/Integration/*`)

- **`Headless` (`src/Integration/Headless/Integration.php` & `NavigationHeadlessProvider`):** When `Headless` is installed, automatically exposes `GET /api/v1/navigation` (public metadata via `MenuDefinition::toPublicArray()`, omitting internal `permission`, `nodeBlueprint`, `source`, and `entryId`), `/api/v1/navigation/breadcrumbs`, `/api/v1/navigation/{handle}`, `/api/v1/navigation/{handle}/breadcrumbs`, and `POST /api/v1/navigation/{handle}/reorder` (flat `nodes` array with authenticated principal + `navigation:write` + `canEditMenu()`), and forwards `navigation.saved`, `navigation.reordered`, and `navigation.deleted` events as webhooks.

## Security & Permissions

- **RBAC Permissions & Guest Rejection:**
  - `navigation`: Access `Setup > Navigation` and edit nodes in menus permitted to the user's role.
  - `navigation-admin`: Create, edit, import, export, and delete menu definitions.
  - Per-menu `permission`: Enforced via `NavigationSelectorGuard::sanitizePermissionName()`, rejecting numeric strings (`ctype_digit`) and verifying resolved `Permission->name`. Guest users are blocked across admin, workspace, and write endpoints.
- **URL, Attribute, System Page & Selector Hardening (`NavigationSelectorGuard`):**
  - Blocks dangerous URI schemes (`javascript:`, `data:`, `vbscript:`) and protocol-relative (`//`, `/\`) targets even under iterative HTML-entity encoding.
  - Allowlists custom HTML attributes (`class`, `id`, `title`, `target`, `rel`, `lang`, `hreflang`, `download`, `aria-*`, and `data-*` minus `data-hx-*` and `data-x-*`) and enforces `rel="noopener noreferrer"` on external `_blank` links.
  - Blocks admin root, trash root, 404 page, admin descendants, `FORBIDDEN_TEMPLATES` (`admin`, `user`, `role`, `permission`, `language`), and `Template::flagSystem` templates via `isAllowedNavigationPage()`, blocks internal `hidden`/internal entry targets in `EntryTargetAdapter`, and compiles allowlisted selectors in `compileChildrenSelector()`.
  - Enforces `!is_link()` + `realpath()` directory containment on `site/navigation/` discovery and exports/imports, `$session->CSRF` checks on state-changing POST actions, and 10 MB import caps (`NavigationPorter::MAX_IMPORT_BYTES`).
