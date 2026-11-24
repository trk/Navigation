---
name: pw-navigation
description: "Use when working with ProcessWire Navigation (Totoglu\\Navigation), defining menus in site/navigation/*.yaml, querying or mutating navigation trees via wire('navigation'), rendering semantic menus or Schema.org breadcrumbs via MarkupNavigation, extending NodeTargetResolverInterface adapters, or running make:navigation and navigation:* CLI commands."
risk: safe
source: processwire-boost
date_added: "2026-04-08"
---

# ProcessWire Navigation (`Totoglu\Navigation`)

`Navigation` (`site/modules/Navigation/`) provides hierarchical navigation menus (up to 10 depths), Schema.org breadcrumbs, localization, automatic page lifecycle cache invalidation, and a React/AppShell tree editor (`Setup > Navigation`) backed by `Entries` with zero custom SQL tables.

## Context & Source of Truth Pointers

Read local documentation before customizing or extending `Navigation`:
- Public API, tree entities, renderer options, and adapters: `site/modules/Navigation/API.md`
- Layering boundaries, boot lifecycle, and `NavigationSelectorGuard` security: `site/modules/Navigation/docs/ARCHITECTURE.md`
- Module invariants and test commands: `site/modules/Navigation/AGENTS.md`

## Implementation Workflow

1. **Inspect Existing Menus:** Run `php vendor/bin/wire navigation:list --json` to verify handles and active `source` (`yaml`, `db`, `hybrid`).
2. **Define Schema (`site/navigation/{handle}.yaml` or `saveMenu()`):** Keep versioned menu config (`maxDepth`, `cacheTtl`, `includeHiddenPages`, `permission`, `icon`) and custom node `fields:` in `site/navigation/{handle}.yaml`, or persist DB menus via `$this->wire()->navigation->saveMenu([...])`.
3. **Create & Mutate Nodes via `Navigation`:** Use `$navigation->createNode($handle, $data)` and `$navigation->saveNode($node)` so `NodeHierarchyManager` enforces `maxDepth`, cycle detection, `target_link` projection, and `NavigationSelectorGuard` sanitization inside transactions.
4. **Render or Traverse:** Output accessible HTML via `$navigation->render($handle, $options)` and `$navigation->renderBreadcrumbs($page, $options)`, or iterate `$navigation->tree($handle)->nodes()` for custom markup.

## Canonical Usage

```php
<?php

declare(strict_types=1);

namespace ProcessWire;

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

// Programmatically create a link node using the unified target_link structure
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

### Node Types (`node_type`) & Core Metadata
- `page`: ProcessWire `Page` target (`target_page`, `override_title`, `sync_status`, `url_suffix`).
- `url`: Internal, external, `#anchor`, `mailto:`, or `tel:` target (`custom_url`, `open_new_tab`).
- `entry`: `Entries` `EntryItem` target (`target_entry_type`, `target_entry_id`, `url_suffix`; internal `hidden`/internal types blocked).
- `passive`: Non-clickable item (`passive_kind`: `heading`, `divider`, `text`).
- `children`: Automatic child page branch for `target_page` (`children_sort_field`, `children_sort_dir`: `'asc' | 'desc'`, `children_limit`: `1..100`, `children_inline`: bool for inline sibling splicing vs nested children).
- Root-level item metadata: multi-language `description` (`EntryLanguageValue`) and `panel_handle` (`NavigationSelectorGuard::sanitizePanelHandle()`), exposed on `NavigationNode` as `$node->description` and `$node->panelHandle` (`$panelHandle` is strictly empty for `depth >= 1`). External panel providers hook `Navigation::panelOptions` to supply `handle => label` choices to `NodeEditorFormBuilder`.
- Admin Editors (`ProcessNavigation`, `NodeEditorFormBuilder`, & `NavigationTreePresenter`): Node creation/editing runs inside the canonical workspace `Sheet` drawer (`ProcessNavigationDrawerNodeForm`), instantiating standalone virtual `InputfieldReactLink` (`target_link` via `NodePayloadMapper`, not stored in blueprints), unified `EntryEditorTabs` (`Content` and `Settings` including `_entries_item_status` and bottom Danger Zone `_entries_delete_confirm` modal on saved items with `sluggable: false`), `POST`-only `InputfieldFileAjax=1` uploads for custom YAML `fields:`, co-editor `navigation:tree:{handle}` + `entry:{blueprint}:{id}` presence notifications, and locked drag/toggle/delete/cascade controls on `STATUS_LOCKED` nodes (`NodeHierarchyManager`). JSON import opens in the Workspace `<Dialog>` (`?import=1` / `importJson`). Menu create & settings (`./edit-menu/`) delegate to `$entries->recordEditor()` (`DualSourceRecordEditor` -> `Entries/RecordEditor`, `revisions: 10`, `sluggable: false`, DB-only delete). Uninstall cleans up all `navigation-*` blueprints, entries, history logs, and isolated media via `$entries->purgeTypes()`.

### CLI Commands (`php vendor/bin/wire`)
- `navigation:list [--json]`
- `make:navigation <handle> [--title=...] [--max-depth=3] [--icon=menu-2] [--db] [--dry-run] [--force] [--json]` (passing `--force` is required to update an existing YAML or DB menu)
- `navigation:clear [--menu=<handle>] [--json]`
- `navigation:export [path] [--menu=<handle>] [--stdout] [--json]`
- `navigation:import <path> [--mode=upsert|replace|skip] [--dry-run] [--force] [--json]`

### Optional Sibling Integrations (`src/Integration/*`)
- **`Headless` (`src/Integration/Headless/Integration.php` & `NavigationHeadlessProvider`):** Declares `'headlessProviders' => ['navigation']` in `Navigation::getModuleInfo()` for lazy pull-discovery and exposes `GET /api/v1/navigation` (public metadata via `MenuDefinition::toPublicArray()`), `GET /api/v1/navigation/breadcrumbs`, `GET /api/v1/navigation/{handle}`, `GET /api/v1/navigation/{handle}/breadcrumbs`, and `POST /api/v1/navigation/{handle}/reorder` (flat `nodes` array with authenticated principal + `navigation:write` + `canEditMenu()`).

## Anti-Patterns & Loophole Closing

- **Setting `entries_items.parent_id` on navigation nodes:** `Entries` caps native `parent_id` nesting at 2 levels on collections. Always use `parent_node_id` (UUID string) or call `$navigation->moveNode($id, $newParentId)`.
- **Assigning `$node->title = 'Label'` directly on `EntryItem`:** Overwrites multi-language `EntryLanguageValue` objects via magic `__set`. Always read via `$node->get('title')` and mutate via `$node->set('title', ...)`.
- **Saving navigation nodes via raw `$entries->save()` when mutating hierarchy:** Bypasses `maxDepth`, cycle detection, and `target_link` projection. Persist hierarchy changes via `$navigation->saveNode($node)` or `$navigation->reorderTree($handle, $order)`.
- **Passing `snake_case` keys (`max_depth`, `cache_ttl`, `include_hidden_pages`) to `$navigation->saveMenu(array)`:** Pass canonical `camelCase` keys (`maxDepth`, `cacheTtl`, `includeHiddenPages`) matching `MenuDefinition::fromArray()`.
- **Running `navigation:import --mode=replace` non-interactively or with `--json` without `--force`:** `replace` deletes existing nodes in imported menus and returns `CONFIRMATION_REQUIRED` unless `--force` (or `--dry-run`) is supplied.
