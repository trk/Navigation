---
name: pw-navigation
description: "Use when working with ProcessWire Navigation (Totoglu\\Navigation), defining menus in site/navigation/*.yaml, querying or mutating navigation trees via $wire->navigation, rendering semantic menus or Schema.org breadcrumbs via MarkupNavigation, customizing ProcessNavigation or /api/v1/navigation endpoints, extending NodeTargetResolverInterface adapters or navigationHooks, or running make:navigation and navigation:* CLI commands."
risk: safe
source: processwire-boost
date_added: "2026-04-08"
---

# ProcessWire Navigation (`Totoglu\Navigation`)

`Navigation` (`site/modules/Navigation/`) provides hierarchical navigation menus (up to 10 depths), Schema.org `BreadcrumbList` breadcrumbs, multi-language node labels, automatic page and entry cache invalidation, and a React/AppShell tree editor (`Setup > Navigation`) backed by `Entries` with zero custom SQL tables.

## Context & Source of Truth Pointers

Read local documentation before customizing or extending `Navigation`:
- Public API, value objects, renderer options, `target_link` schema, and adapters: `site/modules/Navigation/API.md`
- Layering boundaries, boot/pull-discovery lifecycle, and `NavigationSelectorGuard` rules: `site/modules/Navigation/docs/ARCHITECTURE.md`
- Module invariants and sequential verification commands: `site/modules/Navigation/AGENTS.md`

## Implementation Workflow

1. **Inspect Existing Menus:** Run `php vendor/bin/wire navigation:list --json` to verify handles and active `source` (`yaml`, `db`, `hybrid`).
2. **Define Schema (`site/navigation/{handle}.yaml` or `saveMenu()`):** Keep versioned menu config (`maxDepth`, `cacheTtl`, `includeHiddenPages`, `permission`, `icon`) and custom node `fields:` in `site/navigation/{handle}.yaml`, or persist DB menus via `$this->wire()->navigation->saveMenu([...])`.
3. **Create & Mutate Nodes via `Navigation`:** Use `$navigation->createNode($handle, $data)` and `$navigation->saveNode($node)` so `NodeHierarchyManager` enforces `maxDepth`, cycle detection, divider childless rules, `target_link` projection, custom adapter `node_type` preservation, and `NavigationSelectorGuard` sanitization inside transactions.
4. **Render or Traverse:** Output accessible HTML via `$navigation->render($handle, $options)` and `$navigation->renderBreadcrumbs($page, $options)`, or iterate `$navigation->tree($handle)->nodes()` for custom markup.

## Canonical Usage

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

/** @var ProcessWire $wire */
/** @var Page $page */
/** @var Navigation $navigation */
$navigation = $wire->navigation;

// Render accessible <nav> markup with built-in preset and inline vector SVG icons
echo $navigation->render('main', [
	'preset' => 'tailwind',
	'maxDepth' => 3,
	'renderIcons' => true,
]);

// Render breadcrumbs with Schema.org BreadcrumbList JSON-LD
echo $navigation->renderBreadcrumbs($page, [
	'menu' => 'main',
	'schemaJsonLd' => true,
]);

// Programmatically create a link node using canonical target_link keys
$node = $navigation->createNode('main', [
	'title' => 'Contact Us',
	'icon' => 'compass',
	'target_link' => [
		'type' => 'page',
		'pageId' => 1024,
		'anchor' => 'form',
	],
]);
$navigation->saveNode($node);
```

## Reference

### Node Types (`node_type`), Canonical `target_link` Keys & Metadata

- **`page`:** ProcessWire `Page` target (`target_page`, `override_title`, `sync_status`, `url_suffix`). Canonical `target_link`: `['type' => 'page', 'pageId' => int, 'query' => string, 'anchor' => string, 'target' => '_self'|'_blank', 'rel' => string]`.
- **`url`:** Internal, external, `#anchor`, `mailto:`, or `tel:` target (`custom_url`, `open_new_tab`). Canonical `target_link`: `['type' => 'url'|'email'|'tel', 'url' => string, 'query' => string, 'anchor' => string, 'target' => '_self'|'_blank', 'rel' => string]`.
- **`entry`:** Standalone collection `Entries` `EntryItem` target (`kind === 'collection'`, `page_id === 0`, `depth === 0`; `target_entry_type`, `target_entry_id`, `url_suffix`). Fails closed on internal, unregistered, or unviewable blueprints. Canonical `target_link`: `['type' => 'entry', 'resourceType' => string, 'resourceId' => string, 'query' => string, 'anchor' => string, 'target' => '_self'|'_blank', 'rel' => string]`.
- **`passive`:** Non-clickable item (`passive_kind`: `heading`, `divider`, `text`). Divider items cannot have children.
- **`children`:** Automatic child page branch for `target_page` (`children_sort_field` searchable `combobox` with `allowCustom: true`, `children_sort_dir`: `'asc' | 'desc'`, `children_limit`: `1..100`, `children_inline`: bool for inline sibling splicing vs nested children).
- **Custom Adapters & Pull-Discovery:** Register custom `NodeTargetResolverInterface` adapters via `$navigation->registerAdapter($adapter)` (retained across `resetServices()`). External modules with `'autoload' => false` declare `'navigationHooks' => ['Navigation::tree', 'Navigation::panelOptions']` (or `true`) in `getModuleInfo()` so `Navigation::ensureCustomAdaptersLoaded()` loads them lazily and preserves their custom `node_type` values on cold create, save, and import.
- **Root-Level Panel Metadata:** Multi-language `description` (`EntryLanguageValue`) and root-only `panel_handle` (`$node->panelHandle` is `''` when `depth >= 1`) are populated via `Navigation::panelOptions` hooks.

### Admin Workspace (`ProcessNavigation`)

- **Tree & Node Drawer:** `Setup > Navigation` (`permissionMethod => 'checkAccess'` allowing `navigation` or `navigation-admin`) renders `Navigation/Workspace` with categorized `AppShell` sidebar sections (`Menus` + admin-only `Manage`, suppressed to a frameless modal container under `?modal=1`), shared `Entries` `companionI18nProps()` via `inertiaShared()`, drag-and-drop and buffered keyboard reordering (`Space` + `Arrow` + `Space`, `Escape` cancel), locked-node guards (`STATUS_LOCKED`), WCAG focus restoration across drawer saves/deletes and `Actions` menu mutations, transport error alerts, and a slide-over `Sheet` drawer (`ProcessNavigationDrawerNodeForm`) hosting virtual `InputfieldReactLink`, `EntryEditorTabs` (`sluggable: false`), and `POST` `InputfieldFileAjax=1` uploads on custom YAML fields.
- **Menu Settings & Import:** `./edit-menu/` delegates to `Entries` `DualSourceRecordEditor` (`Entries/RecordEditor`, `revisions: 10`, `sluggable: false`, DB-only delete, `STATUS_TRASH` blocked). JSON import runs in the Workspace `<Dialog>` (`?import=1`). Invalid menu permissions fail closed across L2 `WireCache`, `canEditMenu()`, `saveMenu()`, and `import()`.

### CLI Commands (`php vendor/bin/wire`)

- `php vendor/bin/wire navigation:list [--json]`
- `php vendor/bin/wire make:navigation <handle> [--title=...] [--max-depth=3] [--icon=menu-2] [--db] [--dry-run] [--force] [--json]` (`--force` required to update an existing menu)
- `php vendor/bin/wire navigation:clear [--menu=<handle>] [--json]`
- `php vendor/bin/wire navigation:export [path] [--menu=<handle>] [--stdout] [--json]`
- `php vendor/bin/wire navigation:import <path> [--mode=upsert|replace|skip] [--dry-run] [--force] [--json]`

### Optional Sibling Integrations (`src/Integration/*`)

- **`Headless` (`src/Integration/Headless/`):** Declares `'headlessProviders' => ['navigation']` for lazy pull-discovery and mounts `GET /api/v1/navigation`, `GET /api/v1/navigation/breadcrumbs`, `GET /api/v1/navigation/{handle}`, `GET /api/v1/navigation/{handle}/breadcrumbs`, and `POST /api/v1/navigation/{handle}/reorder` (flat `nodes` array with authenticated principal, `navigation:write` scope, and `canEditMenu()`).
- **`Ai` (`src/Integration/Ai/`):** Declares `'aiCapabilities' => ['navigation']` and `'aiHooks' => ['collectEligibleBlueprints']` to register the read-only `NavigationCapabilityProvider` (`navigation_list_menus`, `navigation_get_tree` with `navigation` / `navigation-admin` RBAC), opt editorial node blueprints (`navigation-nodes`, `navigation-node-{handle}`) into AI Studio while keeping `navigation-menus` closed, and sync `Ai`'s eligible-blueprint cache on `navigation.saved` / `navigation.deleted`.

## Anti-Patterns & Loophole Closing

- **Setting `entries_items.parent_id` on navigation nodes:** `Entries` caps native `parent_id` nesting at 2 levels on collections. Always use `parent_node_id` (UUID string) or call `$navigation->moveNode($id, $newParentId)`.
- **Passing non-canonical `entryType`/`entryId` inside `target_link`:** `InputfieldReactLink` uses canonical `resourceType` and `resourceId` keys for `'type' => 'entry'`.
- **Assigning `$node->title = 'Label'` directly on `EntryItem`:** Overwrites multi-language `EntryLanguageValue` objects via magic `__set`. Always read via `$node->get('title')` and mutate via `$node->set('title', ...)`.
- **Saving navigation nodes via raw `$entries->save()` when mutating hierarchy:** Bypasses `maxDepth`, cycle detection, divider parent checks, and `target_link` projection. Persist via `$navigation->saveNode($node)` or `$navigation->reorderTree($handle, $order)`.
- **Passing `snake_case` keys (`max_depth`, `cache_ttl`, `include_hidden_pages`) to `$navigation->saveMenu(array)`:** Pass canonical `camelCase` keys (`maxDepth`, `cacheTtl`, `includeHiddenPages`) matching `MenuDefinition::fromArray()`.
- **Running `navigation:import --mode=replace` non-interactively or with `--json` without `--force`:** `replace` deletes existing nodes in imported menus and returns `CONFIRMATION_REQUIRED` unless `--force` (or `--dry-run`) is supplied.
