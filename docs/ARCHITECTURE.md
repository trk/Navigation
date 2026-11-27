# Navigation Architecture (`site/modules/Navigation`)

## 1. Layering & Dependency Boundaries

`Navigation` operates in the `Entries`-dependent domain layer and enforces strict dependency isolation via `tests/Unit/LayeringTest.php`:

- **Allowed Modules (`ALLOWED_MODULES`):** `["Navigation", "Entries", "React", "Inertia"]`
- **Direct Module Dependencies (`REQUIRED_DIRECT`):** `["Inertia", "React", "Entries"]`
- **Scoped CSS/`data-*` Prefixes (`ALLOWED_PREFIXES`):** `["nav-", "entries-", "rw-"]` (React admin UI uses scoped classes only; zero UIkit `uk-*` classes inside React/AppShell views, while `MarkupNavigation` optionally emits `'uikit'` CSS classes strictly for frontend HTML templates when configured)
- **Sibling Isolation (`ALLOW_SIBLING_INTEGRATIONS = true`):** Only `src/Integration/Headless/` may reference `Headless`; core classes (`Navigation`, `ProcessNavigation`, `MarkupNavigation`, `TreeBuilder`, `NodeHierarchyManager`) have zero sibling module references.

```mermaid
flowchart TD
    PW["ProcessWire Core (Pages, Hooks, Cache)"] --> Nav["Navigation (wire('navigation'))"]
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

---

## 2. Boot & Lifecycle Sequence

1. **`Navigation::__construct()`:** Single-point `WireClassLoader` registration for `Totoglu\Navigation` (`src/`) and `Totoglu\Navigation\Commands` (`commands/`). `getModuleInfo()` exposes literal metadata only.
2. **`Navigation::wired()`:** Binds the service instance to `$wire->navigation`.
3. **`Navigation::init()` (`autoload => true`, zero-query cold boot):**
   - Resolves `React` directly via fuel/instance checks to register `IconManager` admin icons when `$react->shouldRegisterFieldHooks()` is true, and inspects `$wire->fuel->get('entries')` to attach the lazy blueprint prefix `'navigation-'` (owner `'navigation'`) in `Entries` without triggering `MenuRegistry` or `Headless` initialization on cold frontend requests.
   - Defers workspace registration (`ProcessReactWorkspace` hub `'navigation'`), overview widget `'navigation-overview'`, and command search.
   - Attaches `PageSyncManager` lifecycle hooks on `Pages::savedPageOrField|sorted|statusChanged|moved|trashed|restored|deleteReady|deleted` and `Entries::saved|saveMany|updateMany|publishDraft|restoreRevision|restoreRevisionFields|processScheduledPublications|trash|restore|delete|deleteMany|emptyTrash` to automatically invalidate affected menu caches without manual cache flushes.
   - Invokes `bootIntegrations()`, loading `src/Integration/*/Integration.php` under `!is_link()`, `realpath()` containment, and `ReflectionClass` checks.
4. **`___install()` / `___uninstall()`:** Installs `MarkupNavigation` and `ProcessNavigation`, provisions `navigation` and `navigation-admin`, and calls `$entries->purgeTypes()` alongside cache, permission, log, and fuel cleanup on uninstall so zero `entries_*` records, history logs, or isolated media directories remain.

---

## 3. Multi-Depth Storage Model (`Entries`)

`Navigation` uses **zero custom SQL tables** (`NavigationBlueprints`):

- **`navigation-menus`:** Collection storing database-managed and hybrid menu schemas (`revisions: 10`, `sluggable: false`). `MenuRegistry` merges `site/navigation/*.{yaml,php}` schemas with database definitions.
- **`navigation-nodes` & `navigation-node-{handle}`:** Collection schemas for menu items (`sluggable: false`).
- **Why `parent_node_id` instead of `entries_items.parent_id`:** `Entries` caps native `parent_id` nesting at 2 levels on collections, whereas `Navigation` stores hierarchy relationships in an indexed `parent_node_id` UUID string and cached `node_depth` integer, enabling up to 10 nesting levels (`maxDepth: 1..10`) validated by `NodeHierarchyManager`.
- **Bidirectional `target_link` Projection:** `NodePayloadMapper::hydrateLinkFieldFromNode()` and `applyLinkFieldToNode()` translate the virtual standalone `InputfieldReactLink` UI value (`target_link`, never stored as a blueprint field) to and from canonical indexed target columns (`node_type`, `target_page`, `target_entry_type`, `target_entry_id`, `custom_url`, `url_suffix`, `open_new_tab`, `custom_attributes`), alongside `NodeType` and `PassiveKind` backed enums.

---

## 4. Target Resolution Pipeline & Caching

1. `TreeBuilder::loadRawNodes()` loads published (or all, when `includeHiddenNodes`) `EntryItem` nodes for `$menu` in a single query.
2. **N+1 Batch Preloading:** Before running adapters, `TreeBuilder::build()` collects referenced ProcessWire page IDs (`$pages->getById()`) and `Entries` UUIDs (`$entries->getMany()`) into `ResolutionContext` (`$preloadedPages`, `$preloadedEntries`), eliminating per-node database round-trips.
3. **Custom & Built-in Adapters:** Registered custom `NodeTargetResolverInterface` adapters are prepended via `array_unshift()` ahead of the five defaults (`PageTargetAdapter`, `UrlTargetAdapter`, `EntryTargetAdapter`, `PassiveTargetAdapter`, `PageChildrenTargetAdapter`).
4. **L1 & Role-Scoped L2 `WireCache` (`NavigationTreeCache`):** Resolved trees cache in memory (`L1`, bounded at 500 entries) keyed by menu handle, page ID, language, auth user/guest state, sorted role IDs, visibility flags, and URL hash, and persistently in role-scoped `WireCache` (`L2`, keyed by menu handle, language, `includeHiddenPages`, `auth` vs `guest` scope, and sorted role IDs) alongside reverse dependency indexes (`__menu_page_index`, `__menu_entry_index`, `__menu_children_parent_index`) for surgical page/entry invalidation, while active trail flags are overlaid per-request via `applyActiveContext()`.

---

## 5. Security Boundaries (`NavigationSelectorGuard`)

- **Scheme & Redirect Sanitization:** Iteratively HTML-entity decodes URLs to defeat obfuscated `javascript:`, `data:`, `vbscript:`, and protocol-relative (`//`, `/\`) injections.
- **Attribute Filtering:** Allowlists `class`, `id`, `title`, `target`, `rel`, `lang`, `hreflang`, `download`, `aria-*`, and `data-*` while stripping event attributes and foreign framework prefixes (`data-hx-*`, `data-x-*`), automatically appending `rel="noopener noreferrer"` on external `_blank` targets.
- **Entity & Selector Containment:** `isAllowedNavigationPage()` blocks admin pages, trash, 404, `FORBIDDEN_TEMPLATES`, and `Template::flagSystem` templates; `PageSyncManager` early-skips ignored system templates; `EntryTargetAdapter` blocks internal `hidden`/internal types and masks non-live entries to `(Restricted Entry)` / `#` whenever the current user lacks `$entries->can($targetEntry->type, 'view', $user)` (including in admin workspace tree preview `includeHiddenNodes`); `compileChildrenSelector()` allowlists sort columns and clamps `children_limit` (`1..100`).
- **RBAC, Lock & CSRF Discipline:** Pure-numeric permission names are rejected in `sanitizePermissionName()` to block ProcessWire numeric-ID RBAC spoofing; `NodeHierarchyManager::reorderTree()` blocks repositioning `STATUS_LOCKED` nodes across both UI and Headless routes; `EntryFormPipeline` handles POST-only `InputfieldFileAjax=1` custom field uploads with CSRF + menu-scoped UUID ownership checks; and all state-changing `ProcessNavigation` / `Entries\Bridge\DualSourceRecordEditor` / `NavigationHeadlessProvider` mutations verify CSRF tokens or scopes, demo mode, and DB transactions.
