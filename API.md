# Navigation

> Developer API reference for `ProcessWire\Navigation` (`$wire->navigation` / `wire('navigation')`), `MarkupNavigation`, `ProcessNavigation`, value objects (`MenuDefinition`, `NavigationTree`, `NavigationNode`, `NavigationBreadcrumbs`, `BreadcrumbItem`), `NodeTargetResolverInterface`, `NavigationBlueprints`, and optional REST integration endpoints.

---

## 1. Core Service: `ProcessWire\Navigation`

`Navigation` (`singular => true`, `autoload => true`) boots cleanly alongside `React` and `Entries` (`autoload => true` prerequisites) while keeping `MenuRegistry`, blueprint compilation, and optional `Headless` integrations lazy until requested, binding itself to `$wire->navigation` (`wire('navigation')`). External modules hooking `Navigation::*` (`tree`, `render`, `breadcrumbs`, `renderBreadcrumbs`, `renderJsonLd`, `panelOptions`, `export`, `exportJson`, `dispatchEvent`) declare `'navigationHooks'` (`true | string | list<string>`) in `getModuleInfo()`, and `Navigation::__call()` lazily pulls matching listeners before `WireHooks::runHooks()` runs.

### Menu & Tree Resolution Methods

| Method | Signature | Return | Description |
|---|---|---|---|
| `__invoke` | `$navigation(string $key, array $options = [])` | `NavigationTree` | Shortcut alias for `$navigation->tree($key, $options)`. |
| `instance` | `Navigation::instance(?Wire $context = null)` | `Navigation` | Resolve the active `Navigation` service instance. |
| `menus` | `$navigation->menus()` | `array<string, MenuDefinition>` | Return all discovered YAML, DB, and hybrid `MenuDefinition` schemas keyed by handle. |
| `menu` | `$navigation->menu(string $handle)` | `?MenuDefinition` | Retrieve a single `MenuDefinition` by handle, or `null` if not registered. |
| `countNodes` | `$navigation->countNodes(string $menuHandle, bool $includeUnpublished = true)` | `int` | Count persisted nodes for `$menuHandle` directly via `Entries::count()` without invoking target adapters. |
| `countNodesByMenus` | `$navigation->countNodesByMenus(array $menus, bool $includeUnpublished = true)` | `array<string, int>` | Batch-count persisted nodes across multiple menus in a single grouped SQL query (`Entries::groupBy()`). |
| `tree` / `___tree` | `$navigation->tree(string $handle, array $options = [])` | `NavigationTree` | Hookable tree resolver (`$options`: `currentPage`, `currentUrl`, `includeHiddenPages`, `includeHiddenNodes`, `noCache`, `language`). |
| `breadcrumbs` / `___breadcrumbs` | `$navigation->breadcrumbs(?Page $page = null, array $options = [])` | `NavigationBreadcrumbs` | Hookable breadcrumb resolver (`$options`: `menu`, `prependHome`, `homeLabel`, `includeCurrent`, `language`). |
| `render` / `___render` | `$navigation->render(string $handle, array $options = [])` | `string` | Render menu `$handle` as semantic HTML via `MarkupNavigation`. |
| `renderBreadcrumbs` / `___renderBreadcrumbs` | `$navigation->renderBreadcrumbs(?Page $page = null, array $options = [])` | `string` | Render breadcrumbs and optional Schema.org JSON-LD for `$page`. |
| `renderJsonLd` / `___renderJsonLd` | `$navigation->renderJsonLd(?Page $page = null, array $options = [])` | `string` | Render standalone Schema.org `BreadcrumbList` `<script type="application/ld+json">` tag. |
| `entries` | `$navigation->entries()` | `Entries` | Return the bound `Entries` storage instance. |
| `markup` | `$navigation->markup()` | `MarkupNavigation` | Return the active `MarkupNavigation` HTML renderer instance. |
| `react` | `$navigation->react()` | `React` | Return the active `React` runtime instance. |
| `addPath` | `$navigation->addPath(string $path)` | `self` | Register an additional directory path for `*.yaml` / `*.php` menu definitions. |
| `registerAdapter` | `$navigation->registerAdapter(NodeTargetResolverInterface $adapter)` | `self` | Register a custom `NodeTargetResolverInterface` adapter (prepended ahead of default adapters). |
| `resolveModuleAssetUrl` | `$navigation->resolveModuleAssetUrl(string $relativePath)` | `string` | Resolve a versioned URL for an allowlisted `.js`/`.mjs`/`.css` asset inside `Navigation/`. |
| `getModuleScriptAssets` | `$navigation->getModuleScriptAssets(bool $includeEntriesAssets = true)` | `list<string>` | Return `dist/ProcessNavigation.js` and optionally `$entries->getEditorScriptAssets()` (`EntriesEditor.js`, `InputfieldEntriesBlocks.js`, `InputfieldEntries.js`, excluding `ProcessEntries.js`). |
| `getModuleStyleAssets` | `$navigation->getModuleStyleAssets(bool $includeEntriesAssets = true)` | `list<string>` | Return `dist/Navigation.css` and optionally `$entries->getEditorStyleAssets()` (`dist/Entries.css`). |

### Node, Menu, Import/Export & Permission Methods

| Method | Signature | Return | Description |
|---|---|---|---|
| `___saveMenu` | `$navigation->saveMenu(MenuDefinition\|array $menu, array $saveMeta = [])` | `EntryItem` | Create or update a database-backed menu in `navigation-menus` with optional `status`, `revisionNote`, and `expectedModified` metadata. |
| `___deleteMenu` | `$navigation->deleteMenu(string $handle, bool $deleteNodes = true)` | `bool` | Delete a database-backed menu and optionally all its nodes. |
| `___createNode` | `$navigation->createNode(string $menuHandle, array $data = [])` | `EntryItem` | Instantiate a new node `EntryItem` for `$menuHandle`, validating `parent_node_id` and `maxDepth`. |
| `___saveNode` | `$navigation->saveNode(EntryItem $node)` | `bool` | Validate hierarchy constraints (`maxDepth`, parent existence, cycle prevention) and persist `$node`. |
| `___moveNode` | `$navigation->moveNode(string $nodeId, ?string $newParentId, ?int $newSort = null)` | `bool` | Move `$nodeId` to a new parent (`''`/`null` for root) and recalculate descendant depths. |
| `___indentNode` | `$navigation->indentNode(string $nodeId)` | `bool` | Indent `$nodeId` one level deeper under its immediate previous sibling. |
| `___outdentNode` | `$navigation->outdentNode(string $nodeId)` | `bool` | Outdent `$nodeId` one level up after its current parent. |
| `___moveNodeSibling` | `$navigation->moveNodeSibling(string $nodeId, int $direction)` | `bool` | Shift `$nodeId` up (`-1`) or down (`+1`) among its siblings. |
| `___reorderTree` | `$navigation->reorderTree(string $menuHandle, array $treeOrder)` | `int` | Batch-reorder a menu's entire node tree inside a single transaction. |
| `___duplicateNode` | `$navigation->duplicateNode(string $nodeId)` | `?EntryItem` | Clone a navigation node at the same parent level immediately after the original. |
| `___deleteNode` | `$navigation->deleteNode(string $nodeId, bool $cascadeChildren = true)` | `int` | Delete a node and either cascade-delete its descendants or promote them to its parent. |
| `___clearCache` | `$navigation->clearCache(?string $menuHandle = null)` | `void` | Clear in-memory, `WireCache`, and registry caches for `$menuHandle` or all menus. |
| `invalidateForPage` | `$navigation->invalidateForPage(int $pageId, int $parentPageId = 0)` | `void` | Invalidate cached menus referencing `$pageId` or tracking child branches. |
| `invalidateForEntry` | `$navigation->invalidateForEntry(EntryItem $entry)` | `void` | Invalidate cached menus whose `entry` nodes reference `$entry`. |
| `___export` | `$navigation->export(?string $menuHandle = null)` | `array<string, mixed>` | Export one or all menus and their node trees as an associative array. |
| `___exportJson` | `$navigation->exportJson(?string $menuHandle = null)` | `string` | Export one or all menus and their node trees to portable JSON (`JSON_HEX_*` hardened). |
| `___import` | `$navigation->import(array\|string $payload, string $mode = 'upsert', bool $dryRun = false)` | `array{menus: int, nodes: int, skipped: int}` | Import or dry-run validate menus and node trees (`upsert` \| `replace` \| `skip`; max 10 MB `NavigationPorter::MAX_IMPORT_BYTES`). |
| `canAdminister` | `$navigation->canAdminister(?User $user = null)` | `bool` | Check whether `$user` holds `navigation-admin`. |
| `canEditMenu` | `$navigation->canEditMenu(MenuDefinition\|string $menu, ?User $user = null)` | `bool` | Check whether `$user` has permission to edit nodes in `$menu`. |
| `manageableMenus` | `$navigation->manageableMenus(?User $user = null)` | `array<string, MenuDefinition>` | Return all `MenuDefinition` schemas editable/manageable by `$user` (or current user), keyed by handle. |
| `___dispatchEvent` | `$navigation->dispatchEvent(string $event, array $payload = [])` | `void` | Hookable lifecycle seam for `'navigation.saved'`, `'navigation.reordered'`, and `'navigation.deleted'`. |
| `___panelOptions` | `$navigation->panelOptions(MenuDefinition $menu)` | `array<string, string>` | Hookable seam returning selectable `panel_handle => label` options for root-level nodes (`depth === 0`). |
| `discoverPullModules` | `$navigation->discoverPullModules()` | `array<string, array<string, mixed>>` | Discover installed modules declaring `'navigationHooks'` pull-discovery metadata. |
| `pullHookModulesForTarget` | `$navigation->pullHookModulesForTarget(string $target)` | `void` | Lazily boot pull-discovery modules hooked to `$target` (e.g. `Navigation::panelOptions`). |
| `resetPullDiscoveryCache` | `$navigation->resetPullDiscoveryCache()` | `void` | Clear cached `'navigationHooks'` pull-discovery metadata. |

---

## 2. Value Objects (`Totoglu\Navigation\Entity\*`)

- **`MenuDefinition`:**
  - Readonly properties: `$handle`, `$title`, `$description`, `$icon`, `$maxDepth`, `$cacheTtl`, `$includeHiddenPages`, `$permission`, `$fields`, `$source` (`'yaml' | 'db' | 'hybrid'`), `$entryId`, `$sourceFile`.
  - Methods: `MenuDefinition::normalizeHandle(string $handle): string`, `nodeBlueprintName(): string`, `isFileBacked(): bool`, `isDatabaseBacked(): bool`, `toArray(): array`, `toPublicArray(): array`.
- **`NodeType` & `PassiveKind` (Backed Enums):**
  - `NodeType` (`string`): `'page'`, `'url'`, `'entry'`, `'children'`, `'passive'` (`values()`, `tryFromInput()`, `isLinkLike()`).
  - `PassiveKind` (`string`): `'heading'`, `'divider'`, `'text'` (`values()`, `fromInput()`).
- **`NavigationTree`:**
  - Readonly property: `$menu` (`MenuDefinition`).
  - Methods: `nodes(): list<NavigationNode>`, `flatten(): list<NavigationNode>`, `findById(string $id): ?NavigationNode`, `findByPage(Page|int $page): ?NavigationNode`, `activeNode(): ?NavigationNode`, `activeTrail(): list<NavigationNode>`, `count(): int`, `totalCount(): int`, `toArray(): array`, `toPublicArray(): array`, `toCachePayload(): array`, `fromCachePayload(MenuDefinition $menu, array $data): self`.
- **`NavigationNode`:**
  - Readonly properties: `$id`, `$menuHandle`, `$parentId`, `$type`, `$title`, `$description`, `$panelHandle`, `$icon`, `$url`, `$depth`, `$sort`, `$openNewTab`, `$isExternal`, `$isPassive`, `$passiveKind`, `$pageId`, `$entryId`, `$entryType`, `$itemClasses`, `$linkClasses`, `$attributes`, `$customData`, `$visible`, `$targetPublished`.
  - Methods: `children(): list<NavigationNode>`, `hasChildren(): bool`, `parent(): ?NavigationNode`, `ancestors(): list<NavigationNode>`, `isActive(): bool`, `isActiveTrail(): bool`, `isDivider(): bool`, `iconSvg(int $size = 16, string $extraClass = ''): string`, `getCustom(string $field, mixed $default = null): mixed` _(reads strictly from the redacted `customData` map)_, `entryItem(): ?EntryItem`.
  - `$panelHandle` is resolved strictly on root-level items (`$depth === 0`); nested items always resolve `$panelHandle === ''`.
- **`NavigationBreadcrumbs` & `BreadcrumbItem`:**
  - Methods: `items(): list<BreadcrumbItem>`, `first(): ?BreadcrumbItem`, `last(): ?BreadcrumbItem`, `isEmpty(): bool`, `count(): int`, `toArray(): list<array{title: string, url: string, isCurrent: bool, pageId: int, nodeId: string}>`, `toSchemaOrg(?string $httpUrlPrefix = null): array`.

---

## 3. HTML Renderer: `ProcessWire\MarkupNavigation`

### `renderTree(NavigationTree $tree, array $options = []): string`

| Option | Type | Default | Description |
|---|---|---|---|
| `preset` | `string` | `'default'` | Built-in class preset: `'default'`, `'uikit'`, `'tailwind'`, or `'plain'`. |
| `navTag` | `string` | `'nav'` | Outer wrapper tag (`'nav'`, `'div'`, `'aside'`, `'header'`, `'footer'`, `'section'`, or `''` to omit; `null` falls back to `'nav'`). |
| `ariaLabel` | `string` | `$menu->title` | `aria-label` attribute on `<nav>`. |
| `navClass` | `string` | Preset value | Additional CSS classes on `<nav>`. |
| `listClass` | `string` | Preset value | CSS classes on root `<ul>`. |
| `subListClass` | `string` | Preset value | CSS classes on nested `<ul>`. |
| `itemClass` | `string` | Preset value | CSS classes on every `<li>`. |
| `linkClass` | `string` | Preset value | CSS classes on every `<a>`. |
| `activeClass` | `string` | `'is-active'` | CSS class added to active `<li>`. |
| `activeTrailClass` | `string` | `'is-active-trail'` | CSS class added to ancestor trail `<li>`. |
| `activeLinkClass` | `string` | `'is-current'` | CSS class added to active `<a>`. |
| `parentClass` | `string` | `'has-children'` | CSS class added to parent `<li>`. |
| `headingClass` | `string` | Preset value | CSS class added to passive heading/text `<span>`. |
| `dividerClass` | `string` | Preset value | CSS class added to passive `<li role="separator">`. |
| `dropdownAria` | `bool` | `true` | Emit `aria-haspopup="true"` and `aria-expanded` on parent links. |
| `renderIcons` | `bool` | `false` | Prepend sanitized inline vector `<svg>` (`$node->iconSvg()`). |
| `iconSize` | `int` | `16` | Pixel size for rendered icons. |
| `iconClass` | `string` | `'nav-icon'` | CSS class applied to rendered `<svg>` icons. |
| `maxDepth` | `int` | `0` (menu max) | Override max rendered depth (`<= 0` inherits `$tree->menu->maxDepth`). |
| `itemCallback` | `?callable` | `null` | `fn(NavigationNode $node, string $defaultInnerHtml, int $depth): string` callback. |

### `renderBreadcrumbs(NavigationBreadcrumbs $breadcrumbs, array $options = []): string`

Rendering options: `navClass` (`'nav-breadcrumbs'`), `ariaLabel` (`'Breadcrumb'`), `listClass` (`'nav-breadcrumb-list'`), `itemClass` (`'nav-breadcrumb-item'`), `activeClass` (`'is-active'`), `linkClass` (`'nav-breadcrumb-link'`), `separator` (`''`), `schemaJsonLd` (`bool = false`). Pass trail resolution options (`menu`, `prependHome`, `homeLabel`, `includeCurrent`, `language`) to `Navigation::breadcrumbs()` or `Navigation::renderBreadcrumbs()`.

### `renderJsonLd(NavigationBreadcrumbs $breadcrumbs): string`

Renders a standalone `<script type="application/ld+json">` Schema.org `BreadcrumbList` block.

---

## 4. Custom Node Target Adapters (`NodeTargetResolverInterface`)

Implement `Totoglu\Navigation\Contracts\NodeTargetResolverInterface` and register via `$wire->navigation->registerAdapter($adapter)`:
- `supports(string $nodeType): bool`
- `resolve(EntryItem $rawNode, ResolutionContext $context): ResolvedTarget`

`ResolvedTarget` is an immutable `readonly class` holding `$title`, `$url`, `$visible`, `$targetPublished`, `$isExternal`, `$isPassive`, `$passiveKind`, `$pageId`, `$entryId`, `$entryType`, and `$dynamicChildren`.

---

## 5. Storage Blueprints (`NavigationBlueprints`) & Guardrails (`NavigationSelectorGuard`)

- `NavigationBlueprints::TYPE_MENUS = 'navigation-menus'` (`revisions: 10`, `sluggable: false`)
- `NavigationBlueprints::TYPE_NODES = 'navigation-nodes'` (`sluggable: false`)
- `NavigationPorter::MAX_IMPORT_BYTES = 10485760` (10 MB), `MAX_IMPORT_MENUS = 500`, `MAX_IMPORT_NODES_PER_MENU = 5000`, `MAX_IMPORT_TOTAL_NODES = 20000`
- `NodePayloadMapper::hydrateLinkFieldFromNode(EntryItem $node): array` / `applyLinkFieldToNode(EntryItem $node, mixed $rawLink): void`
- `PageTargetAdapter::extractPageId(EntryItem $rawNode): int` / `extractPageIdFromValue(mixed $raw): int`

---

## 6. Admin Controller & Presenter (`ProcessNavigation`, `NavigationTreePresenter`)

`ProcessNavigation` (`extends ProcessReact`, installed under `Setup > Navigation`) provides:
- `___execute()` — Menu tree workspace (`./?menu=...` and `?import=1`, `Navigation/Workspace`), CSRF-validated `nav_action` mutations (including slide-over `Sheet` node drawer actions and `importJson` Dialog action), `POST` `InputfieldFileAjax=1` uploads on custom menu fields, and co-editor `navigation:tree:{handle}` + `entry:{blueprint}:{id}` presence notifications.
- `___executeEditMenu()` — Menu schema create/settings route (`./edit-menu/?id=...` or `?handle=...`) rendered via `Entries` `DualSourceRecordEditor` (`DualSourceEditorSpec` -> `Entries/RecordEditor`), supporting YAML overrides, handle collision checks, handle rename migration, revisions (`revisions: 10`), and DB-only delete.
- `___executeExport()` — Transactional JSON export download (`navigation-{handle}.json` or `navigation-all.json`).
- `___executeNavJSON()` / `___translations()` — Admin dropdown quick links (linking Import to `?import=1`) and localization catalog (`'ProcessNavigation'`).

`NavigationTreePresenter` (`Totoglu\Navigation\Support\NavigationTreePresenter`) provides `buildMenuTabs()`, `buildAppShellNavItems()`, and `serializeTreeBranch()` (emitting `locked`, `draggable`, `canIndent`, `canOutdent`, and `canAddChild` tree row states).

---

## 7. Optional Sibling Integrations (`src/Integration/*`)

### `Headless` (`Totoglu\Navigation\Integration\Headless\Integration` & `NavigationHeadlessProvider`)

Automatically mounts under `/api/v1/navigation/*` when `Headless` is installed:

| Method | Endpoint | Scope / Permission | Query / Body Parameters |
|---|---|---|---|
| `GET` | `/api/v1/navigation` | `navigation:read` (when authenticated) | — (public metadata via `MenuDefinition::toPublicArray()`) |
| `GET` | `/api/v1/navigation/breadcrumbs` | `navigation:read` (when authenticated) | `path`, `page_id`, `prepend_home`, `include_current` |
| `GET` | `/api/v1/navigation/{handle}` | `navigation:read` (when authenticated) | `path`, `page_id` |
| `GET` | `/api/v1/navigation/{handle}/breadcrumbs` | `navigation:read` (when authenticated) | `path`, `page_id`, `prepend_home`, `include_current` |
| `POST` | `/api/v1/navigation/{handle}/reorder` | Authenticated principal + `navigation:write` + `canEditMenu()` | `{"nodes": [{"id": "...", "parent_id": "...", "sort": 0}]}` (flat list) |
