---
description: "Architecture and engineering invariants for Totoglu\\Navigation (trk/processwire-navigation) in ProcessWire 3.0.271+."
---

# Navigation Architecture & Invariants

`Totoglu\Navigation` (`trk/processwire-navigation`) manages multi-menu schemas, arbitrary-depth (`1..10`) navigation trees, and Schema.org breadcrumbs on top of `Totoglu\Entries`, `Totoglu\Inertia`, and `Totoglu\React`.

## Non-Negotiable Invariants

1. **Single-Point `WireClassLoader` Registration & Safe Discovery:**
   - Only `Navigation::__construct()` registers `Totoglu\Navigation` (`__DIR__ . '/src/'`) and `Totoglu\Navigation\Commands` (`__DIR__ . '/commands/'`).
   - `Navigation` extends `WireData` with literal class constants so PHP compiles the class before `__construct()` runs. Submodules (`ProcessNavigation`, `MarkupNavigation`), `src/`, and `commands/` rely purely on `WireClassLoader` (`use ...;`) with zero `require_once`, `class_exists`, or `class_alias` shims.
   - `Navigation.info.php` keeps `'autoload' => true` (with `MarkupNavigation` and `ProcessNavigation` `'autoload' => false`) and declares pull-discovery keys (`reactCapabilities`, `entriesBlueprints`, `entriesHooks` including `Entries::save`, `headlessProviders`, `aiCapabilities`, `aiHooks`). `Navigation::__call()` lazily pulls installed `'navigationHooks'` listener modules, and `registerLifecycleHooks()` hooks `Modules::refresh`, `Modules::uninstall`, and `ProcessWire::finished` for deferred `WireCache` flushes.
   - `!is_link()` + `realpath()` directory containment is enforced in `MenuRegistry`, `Navigation::resolveModuleAssetUrl()`, `Navigation::bootIntegrations()` (plus concrete `ReflectionClass` checks), `CommandFileHelper`, `MakeNavigationCommand`, `NavigationExportCommand`, and `NavigationImportCommand`.

2. **Zero Custom SQL Tables, Flat Hierarchy & Custom Target Adapters:**
   - Menus and nodes live in hidden `Entries` collections (`navigation-menus` with `revisions: 10`, `navigation-nodes` and per-menu `navigation-node-{handle}` with `revisions: 10`, all `sluggable: false`).
   - Because `Entries` caps native `entries_items.parent_id` at 2 levels on collections, every node is stored as a root collection `EntryItem` and tracks nesting via indexed `parent_node_id` (UUID) and `node_depth` (`0..9`). `TreeBuilder::loadRawNodes()` queries the menu's 1 or 2 registered node blueprint types so unpublished parent subtrees are pruned before batch preloading.
   - Multi-language `title`, `description`, and `custom_url` live on `navigation-nodes` (`EntryLanguageValue`), while `navigation-menus` fields are single-language. Always read/write `EntryItem` blueprint fields via `$item->get()` / `$item->set()` instead of direct magic property assignment (`$item->title = ...`).
   - `panel_handle` (`NavigationSelectorGuard::sanitizePanelHandle()`) resolves only on root-level nodes (`depth === 0`); `NodeEditorFormBuilder` renders the `panel_handle` select only when `Navigation::___panelOptions()` returns options or the item already stores a handle.
   - `NodePayloadMapper::normalizeAndValidateNode()` accepts a lazy custom-type checker from `NodeHierarchyManager` (`TreeBuilder::supportsNodeType()` + `Navigation::ensureCustomAdaptersLoaded()`), and `Navigation` retains registered custom adapters across `resetServices()` so custom `NodeTargetResolverInterface` `node_type` slugs are preserved across cold `createNode()`, `saveNode()`, `export()`, and `import()`.
   - `Navigation::___upgrade()` idempotently clears `WireCache` (`CACHE_NAMESPACE`), resets pull-discovery caches, re-registers blueprints, and ensures `navigation` / `navigation-admin` permissions exist. `NavigationPorter::import(..., 'replace')` loads nodes with `includeTrash: true` so trashed rows respect `STATUS_LOCKED` and are purged cleanly.
   - `NodePayloadMapper::normalizeTitle()` and `EntryTargetAdapter::resolve()` suppress UUID-only `EntryItem::title()` fallbacks, and `EntryTargetAdapter` accepts `\Stringable` (`EntryLanguageValue`) `slug` values.
   - Standalone-collection `entry` targets (`kind === 'collection'`, `page_id === 0`, `depth === 0`) and fail-closed blueprint ACL (`$blueprint instanceof Blueprint && EntriesAccessPolicy::canAccessEmbeddedBlueprint(...)`) are enforced across `NodePayloadMapper`, `EntryTargetAdapter`, and `NodeEditorFormBuilder`. Divider nodes (`PassiveKind::Divider`) are blocked from having children across `NodeHierarchyManager`, `NavigationPorter`, and `NavigationTreePresenter`.

3. **Security, RBAC, Output Sanitization & Schema.org:**
   - `NavigationSelectorGuard::sanitizeUrl()` iteratively decodes entities and rejects dangerous schemes, protocol-relative URLs (`//`, `/\`), `@` userinfo, backslashes (`\`), and missing-host `http`/`https` URLs.
   - `isAllowedNavigationPage()` blocks admin root, trash, 404, admin descendants, `FORBIDDEN_TEMPLATES`, and `Template::flagSystem` templates (while allowing site root `id = 1`).
   - `resolveChildrenSortField()` rejects `FieldtypePassword` and non-viewable `Field::$useRoles` fields; `compileChildrenSelector()` clamps `children_limit` to `1..100`.
   - Menu permissions reject numeric strings (`ctype_digit`) via `sanitizePermissionName()` and verify `$permObj->name === $safePermName`. `MenuDefinition::$hasInvalidPermission` persists across L2 `WireCache` (`MenuRegistry::discoverFileMenus()`), fails closed in `canEditMenu()`, and is rejected in `saveMenu()`, `edit-menu`, and `NavigationPorter::import()` (including `--dry-run`). Menus cannot be moved to `STATUS_TRASH`, and drawer `_entries_item_status` omits `STATUS_HIDDEN` and `STATUS_TRASH`.
   - Custom HTML attributes are allowlisted (`class`, `id`, `title`, `target`, `rel`, `lang`, `hreflang`, `download`, `aria-*`, and `data-*` minus `data-hx-*` and `data-x-*`), and all non-passive `_blank` links enforce `rel="noopener noreferrer"`.
   - `NavigationBreadcrumbs::toSchemaOrg()` rejects `@` userinfo in `$httpUrlPrefix`, skips empty-title items, and omits non-last non-navigable `#` items; `MarkupNavigation::___renderJsonLd()` returns `''` when `itemListElement` is empty.

4. **Canonical Workspace UI, CLI & Optional Sibling Seam:**
   - `NodeEditorFormBuilder` powers the right-side `Sheet` drawer (`ProcessNavigationDrawerNodeForm`), combining `EntryEditorTabs` (`Content`, optional `Entries::collectEditorExtensions` tabs such as `ProcessEntriesAi`, and `Settings` with Danger Zone delete on saved items, `sluggable: false`) with a virtual `InputfieldReactLink` (`target_link`, never stored in blueprints), segmented controls, searchable comboboxes, class tags, and collapsible fieldsets; `buildCreateDrawerState()` and `buildEditDrawerState()` collect and return island/extension `scriptAssets` & `styleAssets` loaded dynamically on Inertia XHR open.
   - Menu creation and settings (`./edit-menu/`) delegate to `Entries` `DualSourceRecordEditor` (`Entries/RecordEditor`) with YAML override support, handle collision/rename handling, `revisions: 10`, `sluggable: false`, and DB-only delete.
   - `ProcessNavigation` uses `'permissionMethod' => 'checkAccess'` (matching `AdminIntegrationRegistrar` `accessCallback` for `navigation` OR `navigation-admin`), merges `Entries::requireInstance($this)->companionI18nProps()` inside `inertiaShared()`, shares categorized `AppShell` sidebar `sections` (`Menus` + admin-only `Manage`), strips full `AppShell` chrome and preserves `modal=1` links/redirects under `?modal=1`, uses `$this->inertia()->request->isInertia()`, handles `POST` `nav_action` mutations and `POST`-only `InputfieldFileAjax=1` uploads with cross-menu UUID ownership verification, sanitizes internal exceptions (`NavigationSelectorGuard::isInternalException()`) with `'navigation'` logging across workspace actions and `handleEditMenu()` `save`/`delete` closures when `$config->debug === false`, rejects unauthorized `?menu=` write targets and non-scalar query/POST arrays cleanly, enforces `$session->CSRF->validate()` when `$config->protectCSRF` is active, and emits co-editor presence notifications.
   - `resources/ts/entries/ProcessNavigation.tsx` consumes `@pw/react/*` SDK primitives, registers only `'Navigation/Workspace'`, renders categorized `AppShell` `sections` (and a frameless modal container when `isModal` is true), closes the Import dialog on `popstate` / navigation away from `?import=1`, surfaces network/transport failures in `role="alert"` while returning `false` from `onNetworkError`, buffers keyboard reorder commits until Space drop (`pendingGrabReorderRef`), guards single-flight actions (`pendingActionRef`), restores WCAG focus across `SchemaForm` remounts (`pendingDrawerReturnFocus`) and `Actions` dropdown mutations (`Refresh`/`Clear Cache`) with rAF unmount cleanup, avoids `aria-label` on generic `<span>` (and `MarkupNavigation` omits default `aria-label` on `navTag => 'div'`), sanitizes download/navigation URLs with `sanitizeSameOriginUrl()`, and compiles with `resources/css/entries/Navigation.css` into isolated `dist/ProcessNavigation.js` and `dist/Navigation.css` bundles.
   - `tests/Unit/LanguagePacksTest.php` enforces 6-locale CSV parity (`en,tr,de,fr,es,ru`), bidirectional `ProcessNavigation::___translations()` / TSX key parity, and runtime PHP `vsprintf()` specifier validation across all `%`-bearing rows.
   - `NavigationPorter::export()` omits `FieldSensitivityPolicy::isSensitive()` custom fields; `import()` validates fields, hierarchy depths, and menu permissions inside a transaction before deleting existing nodes in `replace` mode.
   - CLI commands (`commands/*Command.php`) compose `Totoglu\Console\Traits\InteractWithProcessWire` and `CommandFileHelper` for `--json`, `--dry-run`, and non-interactive `--force` (`CONFIRMATION_REQUIRED`) safety.
   - Optional `Headless` and `Ai` integrations live exclusively in `src/Integration/Headless/` and `src/Integration/Ai/`: `Headless` exposes sanitized public metadata, isolates missing/forbidden `page_id`/`path` queries with `newNullPage()`, parses `page_id` strictly without array-to-int coercion, requires authenticated `navigation:write` + `canEditMenu()` on `/reorder`, enforces demo mode and lock guards, and emits `navigation:tree:{handle}` notifications; `Ai` registers read-only `NavigationCapabilityProvider` (`navigation_list_menus`, `navigation_get_tree` with RBAC), opts editorial node blueprints (`navigation-nodes`, `navigation-node-{handle}`) into `Ai::collectEligibleBlueprints` while keeping `navigation-menus` closed, and clears `Ai`'s eligible blueprint cache on `navigation.saved` / `navigation.deleted`.

## Module & Namespace Layout

- **Core Module:** `ProcessWire\Navigation` (`Navigation.module.php`), API variable `$wire->navigation`.
- **Renderer Module:** `ProcessWire\MarkupNavigation` (`MarkupNavigation.module.php`).
- **Admin Module:** `ProcessWire\ProcessNavigation` (`ProcessNavigation.module.php`, `extends ProcessReact`).
- **Domain Classes:** `Totoglu\Navigation\*` (`src/`) and CLI commands `Totoglu\Navigation\Commands\*` (`commands/`).

## Verification Commands

Run sequentially from the repository root after changes:

```bash
php vendor/bin/wire version --json
composer validate --strict --no-check-publish --working-dir=site/modules/Navigation
./vendor/bin/phpstan analyse -c site/modules/Navigation/phpstan.neon --no-progress --memory-limit=1G
npm --prefix site/modules/Navigation run typecheck
npm --prefix site/modules/Navigation run build
./vendor/bin/pest site/modules/Navigation/tests
php vendor/bin/wire boost:validate --module=Navigation --strict --json
php vendor/bin/wire test:e2e --module=Navigation --json
```
