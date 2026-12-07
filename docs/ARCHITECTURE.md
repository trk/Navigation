# Navigation Architecture (`site/modules/Navigation`)

## 1. Layering & Dependency Boundaries

`Navigation` operates in the `Entries`-dependent domain layer and enforces dependency isolation via `tests/Unit/LayeringTest.php`:

- **Allowed Modules (`ALLOWED_MODULES`):** `["Navigation", "Entries", "React", "Inertia"]`
- **Direct Module Dependencies (`REQUIRED_DIRECT`):** `["Inertia", "React", "Entries"]`
- **Scoped CSS/`data-*` Prefixes (`ALLOWED_PREFIXES`):** `["nav-", "entries-", "rw-"]`. React admin views use scoped classes only with zero UIkit `uk-*` classes, while `MarkupNavigation` optionally emits `'uikit'` CSS classes strictly for frontend HTML templates when configured.
- **Sibling Isolation (`ALLOW_SIBLING_INTEGRATIONS = true`):** Only `src/Integration/Headless/` may reference `Headless`, and only `src/Integration/Ai/` may reference `Ai`. Core classes (`Navigation`, `ProcessNavigation`, `MarkupNavigation`, `TreeBuilder`, `NodeHierarchyManager`) have zero sibling module references.

```mermaid
flowchart TD
    PW["ProcessWire Core (Pages, Hooks, Cache)"] --> Nav["Navigation ($wire->navigation)"]
    Nav --> Registry["MenuRegistry (site/navigation/*.yaml + DB)"]
    Nav --> TreeCache["NavigationTreeCache (L1 + L2 Role-Scoped WireCache)"]
    TreeCache --> TreeBuilder["TreeBuilder + Preload Batcher"]
    TreeBuilder --> Adapters["NodeTargetResolverInterface Adapters"]
    Adapters --> PageAdapter["PageTargetAdapter / PageChildrenTargetAdapter"]
    Adapters --> EntryAdapter["EntryTargetAdapter / UrlTargetAdapter / PassiveTargetAdapter"]
    Nav --> Hierarchy["NodeHierarchyManager + NodePayloadMapper"]
    Nav --> Guard["NavigationSelectorGuard"]
    Nav --> Entries["Entries (Blueprint Storage + DualSourceRecordEditor)"]
    ProcessNav["ProcessNavigation (Setup > Navigation)"] --> Presenter["NavigationTreePresenter + NodeEditorFormBuilder"]
    ProcessNav --> React["React (ProcessReact / AppShell)"]
    React --> Inertia["Inertia"]
    Integrations["Optional src/Integration/*"] -.-> Headless["Headless (/api/v1/navigation/*)"]
```

## 2. Boot, Pull-Discovery & Lifecycle Sequence

1. **`Navigation::__construct()` & `Navigation.info.php`:** Registers `Totoglu\Navigation` (`src/`) and `Totoglu\Navigation\Commands` (`commands/`) once via `WireClassLoader`. `Navigation.info.php` exposes literal metadata only, including pull-discovery keys:
   - `reactCapabilities`: `['workspace', 'icons', 'commandSearch']`
   - `entriesBlueprints`: `['navigation-']`
   - `entriesHooks`: 13 `Entries::*` mutation hooks (including `Entries::save`)
   - `headlessProviders`: `['navigation']`
   - `aiCapabilities`: `['navigation']`
   - `aiHooks`: `['collectEligibleBlueprints']`
   - `MarkupNavigation` and `ProcessNavigation` remain `autoload => false`.
2. **`Navigation::wired()`:** Binds the service instance to `$wire->navigation`.
3. **`Navigation::init()` (`autoload => true`, zero-query cold boot):**
   - Resolves `React` via fuel to register `IconManager` admin icons when `$react->shouldRegisterFieldHooks()` is true, and inspects `$wire->fuel->get('entries')` to attach the lazy blueprint prefix `'navigation-'` (owner `'navigation'`) without triggering `MenuRegistry` or `Headless` on cold frontend requests.
   - Defers workspace registration (`ProcessReactWorkspace` hub `'navigation'`), overview widget `'navigation-overview'`, and command search.
   - Attaches `PageSyncManager` lifecycle hooks on `Pages::savedPageOrField|renamed|sorted|statusChanged|moved|trashed|restored|deleteReady|deleted` (including ancestor-page invalidation via `invalidateForAncestorPage()`) and `Entries::save|saved|saveMany|updateMany|publishDraft|restoreRevision|restoreRevisionFields|processScheduledPublications|trash|restore|delete|deleteMany|emptyTrash` to invalidate affected menu caches automatically.
   - Attaches `registerLifecycleHooks()` on `Modules::refresh` and `Modules::uninstall` (resets `'navigationHooks'` pull-discovery caches) and `ProcessWire::finished` (flushes deferred `PageSyncManager`, `NavigationTreeCache`, and `MenuRegistry` `WireCache` updates).
   - Invokes `bootIntegrations()`, loading `src/Integration/*/Integration.php` under `!is_link()`, `realpath()` containment, and concrete `ReflectionClass` checks.
4. **External `navigationHooks` Pull-Discovery:** `Navigation::__call()` intercepts hookable `Navigation::*` calls (`tree`, `render`, `breadcrumbs`, `renderBreadcrumbs`, `renderJsonLd`, `panelOptions`, `export`, `exportJson`, `dispatchEvent`) and lazily pulls installed modules declaring `'navigationHooks'` before `WireHooks::runHooks()` executes.
5. **`___install()` / `___upgrade()` / `___uninstall()`:** Installs `MarkupNavigation` and `ProcessNavigation`, provisions `navigation` and `navigation-admin`, idempotently clears `WireCache` (`CACHE_NAMESPACE`), re-registers blueprints, and ensures permissions on `___upgrade()`, and calls `$entries->purgeTypes()` alongside cache, permission, log, `React::forgetSharedWorkspace/Widget/DeferredRegistrations`, and fuel cleanup on uninstall so zero `entries_*` records, history logs, or isolated media directories remain.

## 3. Multi-Depth Storage Model (`Entries`)

`Navigation` uses zero custom SQL tables (`NavigationBlueprints`):

- **`navigation-menus`:** Collection storing database-managed and hybrid menu schemas (`revisions: 10`, `sluggable: false`). `MenuRegistry` merges `site/navigation/*.{yaml,php}` schemas with database definitions and caches YAML discovery in L2 `WireCache` (including `hasInvalidPermission`).
- **`navigation-nodes` & `navigation-node-{handle}`:** Collection schemas for menu items (`revisions: 10`, `sluggable: false`).
- **Flat Collection Hierarchy (`parent_node_id`):** Because `Entries` caps native `entries_items.parent_id` nesting at 2 levels on collections, every navigation node is stored as a root collection `EntryItem` and tracks nesting via indexed `parent_node_id` (UUID) and cached `node_depth` (`0..9`), supporting up to 10 nesting levels (`maxDepth: 1..10`) validated by `NodeHierarchyManager`.
- **Bidirectional `target_link` Projection & Custom Adapters:** `NodePayloadMapper::hydrateLinkFieldFromNode()` and `applyLinkFieldToNode()` translate the virtual standalone `InputfieldReactLink` UI value (`target_link`, never stored in blueprints) to and from canonical indexed target columns (`node_type`, `target_page`, `target_entry_type`, `target_entry_id`, `custom_url`, `url_suffix`, `open_new_tab`, `custom_attributes`). When `NodeHierarchyManager` delegates to `NodePayloadMapper::normalizeAndValidateNode()`, any unrecognized safe `node_type` slug supported by a registered custom `NodeTargetResolverInterface` adapter (after lazy `Navigation::tree` pull-discovery) is preserved instead of coerced to `'page'`.

## 4. Target Resolution Pipeline & Caching

1. **Raw Node Loading:** `TreeBuilder::build()` always calls `loadRawNodes($menu, true)` across the menu's 1 or 2 registered node blueprint types (`navigation-nodes` and, when custom YAML fields exist, `navigation-node-{handle}`) so subtrees under unpublished parents can be pruned cleanly before batch preloading.
2. **N+1 Batch Preloading:** Before running adapters, `TreeBuilder::build()` collects referenced ProcessWire page IDs (`$pages->getById()`) and `Entries` UUIDs (`$entries->getMany()`) into `ResolutionContext` (`$preloadedPages`, `$preloadedEntries`), eliminating per-node database round trips.
3. **Custom & Built-in Adapters:** Registered custom `NodeTargetResolverInterface` adapters are prepended via `array_unshift()` ahead of the five defaults (`PageTargetAdapter`, `UrlTargetAdapter`, `EntryTargetAdapter`, `PassiveTargetAdapter`, `PageChildrenTargetAdapter`). `EntryTargetAdapter` suppresses UUID-only `EntryItem::title()` fallbacks and resolves `\Stringable` (`EntryLanguageValue`) `slug` fields.
4. **L1 & Role-Scoped L2 `WireCache` (`NavigationTreeCache`):**
   - `L1` caches resolved trees in memory (bounded at 500 entries) keyed by menu handle, page ID, language, auth user/guest state, sorted role IDs, visibility flags, and URL hash.
   - `L2` persists trees in role-scoped `WireCache` keyed by menu handle, language, `includeHiddenPages`, `auth` vs `guest` scope, and sorted role IDs alongside reverse dependency indexes (`__menu_page_index`, `__menu_entry_index`, `__menu_children_parent_index`) for surgical page and entry invalidation. Active trail flags are overlaid per request via `applyActiveContext()`.

## 5. Security & Structured Data Boundaries (`NavigationSelectorGuard`)

- **URL & Attribute Sanitization:** URLs are iteratively HTML-entity decoded to block obfuscated `javascript:`, `data:`, `vbscript:`, protocol-relative (`//`, `/\`), userinfo (`@`), backslash (`\`), and missing-host `http`/`https` inputs. Custom attributes allowlist `class`, `id`, `title`, `target`, `rel`, `lang`, `hreflang`, `download`, `aria-*`, and `data-*` minus `data-hx-*` and `data-x-*`. All non-passive `_blank` links (internal and external) enforce `rel="noopener noreferrer"`.
- **Entity, Entry & Selector Containment:** `isAllowedNavigationPage()` blocks admin root, trash, 404, admin descendants, `FORBIDDEN_TEMPLATES`, and `Template::flagSystem` templates. `EntryTargetAdapter` and `NodePayloadMapper` require standalone collection entries (`kind === 'collection'`, `page_id === 0`, `depth === 0`), reject internal/unregistered blueprints fail-closed via `EntriesAccessPolicy::canAccessEmbeddedBlueprint()`, and mask non-live entries to `(Restricted Entry)` / `#` when the user lacks view permission. `resolveChildrenSortField()` rejects `FieldtypePassword` and non-viewable `Field::$useRoles` fields, and `compileChildrenSelector()` clamps `children_limit` to `1..100`.
- **RBAC, Lock, Demo & Input Hardening:** Pure-numeric permission names are rejected in `sanitizePermissionName()` and invalid YAML/DB permissions persist `hasInvalidPermission = true` across L2 `WireCache` so `canEditMenu()` fails closed and `saveMenu()` / `import()` (including `--dry-run`) reject them. `ProcessNavigation.info.php` uses `'permissionMethod' => 'checkAccess'` and `AdminIntegrationRegistrar` uses `'accessCallback'` + `User`-scoped callbacks so `navigation-admin`-only users have full workspace access. `ProcessNavigation::inertiaShared()` merges `Entries::requireInstance($this)->companionI18nProps()` and shares categorized `AppShell` sidebar `sections` (`Menus` + admin-only `Manage`) across Workspace and `./edit-menu/`, while `?modal=1` strips full `AppShell` chrome and preserves `modal=1` on links and redirects. Internal database/filesystem exceptions (`NavigationSelectorGuard::isInternalException()`) are logged to `navigation` and sanitized across workspace actions, node drawer saves/deletes, menu settings saves/deletes, and Headless `/reorder` when `$config->debug === false`. Menus cannot be moved to `STATUS_TRASH`, unauthorized `?menu=` write targets fail closed in `ProcessNavigation`, non-scalar query/POST arrays are rejected without warnings or `(int)` coercion to page `1`, `NodeHierarchyManager::reorderTree()` blocks repositioning `STATUS_LOCKED` nodes, and `NavigationHeadlessProvider` isolates missing or forbidden `page_id`/`path` queries with `$pages->newNullPage()`.
- **Schema.org `BreadcrumbList`:** `NavigationBreadcrumbs::toSchemaOrg()` rejects `@` userinfo in `$httpUrlPrefix`, skips empty-title items, omits non-last non-navigable `#` items while allowing the final current-page item to omit `item`, and `MarkupNavigation::___renderJsonLd()` returns `''` if `itemListElement` is empty.
