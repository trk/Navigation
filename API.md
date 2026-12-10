# Navigation

Developer API reference for `ProcessWire\Navigation` (`$wire->navigation` / `$this->wire()->navigation`), `MarkupNavigation`, `ProcessNavigation`, value objects (`MenuDefinition`, `NavigationTree`, `NavigationNode`, `NavigationBreadcrumbs`, `BreadcrumbItem`), `NodeTargetResolverInterface`, `NavigationBlueprints`, `NavigationSelectorGuard`, `NodePayloadMapper`, and optional `Headless` REST endpoints.

## 1. Core Service: `ProcessWire\Navigation`

`Navigation` (`singular => true`, `autoload => true`) binds to `$wire->navigation` while `MarkupNavigation` and `ProcessNavigation` remain `autoload => false`. `MenuRegistry`, blueprint compilation, and optional `Headless` integration stay lazy until requested.

### Module Metadata & Pull-Discovery Declarations (`Navigation.info.php`)

- **Constants:** `Navigation::CACHE_NAMESPACE` (`'navigation'`), `Navigation::ADMIN_ICONS` (`list<string>`, 50 icon names registered into `IconManager`).
- **Pull-Discovery Keys:**
  - `reactCapabilities`: `['workspace', 'icons', 'commandSearch']`
  - `entriesBlueprints`: `['navigation-']`
  - `entriesHooks`: `['Entries::save', 'Entries::saved', 'Entries::saveMany', 'Entries::updateMany', 'Entries::publishDraft', 'Entries::restoreRevision', 'Entries::restoreRevisionFields', 'Entries::processScheduledPublications', 'Entries::trash', 'Entries::restore', 'Entries::delete', 'Entries::deleteMany', 'Entries::emptyTrash']`
  - `headlessProviders`: `['navigation']`
  - `aiCapabilities`: `['navigation']`
  - `aiHooks`: `['collectEligibleBlueprints']`
- **External `navigationHooks` Pull-Discovery:** External modules hooking `Navigation::*` (`tree`, `render`, `breadcrumbs`, `renderBreadcrumbs`, `renderJsonLd`, `panelOptions`, `export`, `exportJson`, `dispatchEvent`) declare `'navigationHooks'` (`true | string | list<string>`) in `getModuleInfo()`. `Navigation::__call()` lazily loads matching listeners before `WireHooks::runHooks()` runs.

### Menu & Tree Resolution Methods

| Method | Signature | Return | Description |
|---|---|---|---|
| `__invoke` | `$navigation(string $key, array $options = [])` | `NavigationTree` | Shortcut alias for `$navigation->tree($key, $options)`. |
| `instance` | `Navigation::instance(?Wire $context = null)` | `Navigation` | Resolve the active `Navigation` service instance. |
| `menus` | `$navigation->menus()` | `array<string, MenuDefinition>` | Return all discovered YAML, DB, and hybrid `MenuDefinition` schemas keyed by handle. |
| `menu` | `$navigation->menu(string $handle)` | `?MenuDefinition` | Retrieve a single `MenuDefinition` by handle, or `null` if not registered. |
| `countNodes` | `$navigation->countNodes(string $menuHandle, bool $includeUnpublished = true)` | `int` | Count persisted nodes for `$menuHandle` directly via `Entries::count()` without invoking target adapters. |
| `countNodesByMenus` | `$navigation->countNodesByMenus(array $menus, bool $includeUnpublished = true)` | `array<string, int>` | Batch-count persisted nodes across multiple menus in one grouped SQL query (`Entries::groupBy()`). |
| `tree` / `___tree` | `$navigation->tree(string $handle, array $options = [])` | `NavigationTree` | Hookable tree resolver (`$options`: `currentPage`, `currentUrl`, `includeHiddenPages`, `includeHiddenNodes`, `noCache`, `language`). |
| `breadcrumbs` / `___breadcrumbs` | `$navigation->breadcrumbs(?Page $page = null, array $options = [])` | `NavigationBreadcrumbs` | Hookable breadcrumb resolver (`$options`: `menu`, `prependHome`, `homeLabel`, `includeCurrent`, `language`). |
| `render` / `___render` | `$navigation->render(string $handle, array $options = [])` | `string` | Render menu `$handle` as semantic HTML via `MarkupNavigation`. |
| `renderBreadcrumbs` / `___renderBreadcrumbs` | `$navigation->renderBreadcrumbs(?Page $page = null, array $options = [])` | `string` | Render breadcrumbs and optional Schema.org JSON-LD for `$page`. |
| `renderJsonLd` / `___renderJsonLd` | `$navigation->renderJsonLd(?Page $page = null, array $options = [])` | `string` | Render standalone Schema.org `BreadcrumbList` `<script type="application/ld+json">` tag. |
| `entries` | `$navigation->entries()` | `Entries` | Return the bound `Entries` storage instance. |
| `markup` | `$navigation->markup()` | `MarkupNavigation` | Return the active `MarkupNavigation` HTML renderer instance. |
| `react` | `$navigation->react()` | `React` | Return the active `React` runtime instance. |
| `addPath` | `$navigation->addPath(string $path)` | `self` | Register an additional directory path for `*.yaml` / `*.php` menu definitions. |
| `registerAdapter` | `$navigation->registerAdapter(NodeTargetResolverInterface $adapter)` | `self` | Register a custom `NodeTargetResolverInterface` adapter (retained across `resetServices()` and prepended ahead of default adapters). |
| `ensureCustomAdaptersLoaded` | `$navigation->ensureCustomAdaptersLoaded(?MenuDefinition $menu = null)` | `void` | Memoized pull-discovery trigger for lazy sibling modules registering custom target adapters via `Navigation::tree` / `Navigation::panelOptions` hooks. |
| `resolveModuleAssetUrl` | `$navigation->resolveModuleAssetUrl(string $relativePath)` | `string` | Resolve a versioned URL for an allowlisted `.js`/`.mjs`/`.css` asset inside `Navigation/`. |
| `getModuleScriptAssets` | `$navigation->getModuleScriptAssets(bool $includeEntriesAssets = true)` | `list<string>` | Return `dist/ProcessNavigation.js` and optionally `$entries->getEditorScriptAssets()` (excluding `ProcessEntries.js`). |
| `getModuleStyleAssets` | `$navigation->getModuleStyleAssets(bool $includeEntriesAssets = true)` | `list<string>` | Return `dist/Navigation.css` and optionally `$entries->getEditorStyleAssets()` (`dist/Entries.css`). |

### Node, Menu, Import/Export, Permission & Pull-Discovery Methods

| Method | Signature | Return | Description |
|---|---|---|---|
| `___saveMenu` | `$navigation->saveMenu(MenuDefinition\|array $menu, array $saveMeta = [])` | `EntryItem` | Create or update a database-backed menu in `navigation-menus` with optional `status`, `revisionNote`, and `expectedModified` metadata. |
| `___deleteMenu` | `$navigation->deleteMenu(string $handle, bool $deleteNodes = true)` | `bool` | Delete a database-backed menu and optionally all its nodes. |
| `___createNode` | `$navigation->createNode(string $menuHandle, array $data = [])` | `EntryItem` | Instantiate a new node `EntryItem` for `$menuHandle`, validating `parent_node_id`, divider parent blocks, and `maxDepth`. |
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
| `invalidateForAncestorPage` | `$navigation->invalidateForAncestorPage(int $ancestorPageId)` | `void` | Invalidate cached menus referencing any descendant of `$ancestorPageId` (triggered on ancestor rename, move, trash, or restore). |
| `invalidateForEntry` | `$navigation->invalidateForEntry(EntryItem $entry)` | `void` | Invalidate cached menus whose `entry` nodes reference `$entry`. |
| `___export` | `$navigation->export(?string $menuHandle = null)` | `array<string, mixed>` | Export one or all menus and their node trees as an associative array. |
| `___exportJson` | `$navigation->exportJson(?string $menuHandle = null)` | `string` | Export one or all menus and their node trees to portable JSON (`JSON_HEX_*` hardened). |
| `___import` | `$navigation->import(array\|string $payload, string $mode = 'upsert', bool $dryRun = false)` | `array{menus: int, nodes: int, skipped: int}` | Import or dry-run validate menus and node trees (`upsert` \| `replace` \| `skip`; max 10 MB `NavigationPorter::MAX_IMPORT_BYTES`). |
| `canAdminister` | `$navigation->canAdminister(?User $user = null)` | `bool` | Check whether `$user` holds `navigation-admin`. |
| `canEditMenu` | `$navigation->canEditMenu(MenuDefinition\|string $menu, ?User $user = null)` | `bool` | Check whether `$user` has permission to edit nodes in `$menu` (fails closed when `$hasInvalidPermission` is true). |
| `manageableMenus` | `$navigation->manageableMenus(?User $user = null)` | `array<string, MenuDefinition>` | Return all `MenuDefinition` schemas editable/manageable by `$user` (or current user), keyed by handle. |
| `___dispatchEvent` | `$navigation->dispatchEvent(string $event, array $payload = [])` | `void` | Hookable lifecycle seam for `'navigation.saved'`, `'navigation.reordered'`, and `'navigation.deleted'`. |
| `___panelOptions` | `$navigation->panelOptions(MenuDefinition $menu)` | `array<string, string>` | Hookable seam returning selectable `panel_handle => label` options for root-level nodes (`depth === 0`). |
| `discoverPullModules` | `$navigation->discoverPullModules()` | `array<string, true\|list<string>>` | Discover installed modules declaring `'navigationHooks'` pull-discovery metadata. |
| `pullHookModulesForTarget` | `$navigation->pullHookModulesForTarget(string $target)` | `list<string>` | Lazily boot pull-discovery modules hooked to `$target` (e.g., `Navigation::panelOptions`) and return loaded module names. |
| `resetPullDiscoveryCache` | `$navigation->resetPullDiscoveryCache()` | `void` | Clear cached `'navigationHooks'` pull-discovery metadata and idempotency guards. |
| `___upgrade` | `$navigation->___upgrade(int\|string $fromVersion, int\|string $toVersion)` | `void` | Idempotently resets pull-discovery, clears `WireCache` (`CACHE_NAMESPACE`), re-registers blueprints, and ensures `navigation` / `navigation-admin` permissions exist. |

## 2. Value Objects (`Totoglu\Navigation\Entity\*`)

- **`MenuDefinition`:**
  - Readonly properties: `$handle`, `$title`, `$description`, `$icon`, `$maxDepth`, `$cacheTtl`, `$includeHiddenPages`, `$permission`, `$fields`, `$source` (`'yaml' | 'db' | 'hybrid'`), `$entryId`, `$sourceFile`, `$hasInvalidPermission`.
  - Methods: `MenuDefinition::normalizeHandle(string $handle): string`, `MenuDefinition::fromArray(string $handle, array $data, string $source = 'yaml', string $sourceFile = '', string $entryId = ''): self`, `MenuDefinition::fromEntryItem(EntryItem $item, ?self $yamlMenu = null): ?self`, `toEntrySeedArray(): array`, `nodeBlueprintName(): string`, `isFileBacked(): bool`, `isDatabaseBacked(): bool`, `toArray(): array`, `toPublicArray(): array`.
- **`NodeType` & `PassiveKind` (Backed Enums):**
  - `NodeType` (`string`): `'page'`, `'url'`, `'entry'`, `'children'`, `'passive'` (`values()`, `tryFromInput()`, `isLinkLike()`).
  - `PassiveKind` (`string`): `'heading'`, `'divider'`, `'text'` (`values()`, `fromInput()`).
- **`NavigationTree`:**
  - Readonly property: `$menu` (`MenuDefinition`).
  - Methods: `nodes(): list<NavigationNode>`, `flatten(): list<NavigationNode>`, `findById(string $id): ?NavigationNode`, `findByPage(Page|int $page): ?NavigationNode`, `activeNode(): ?NavigationNode`, `activeTrail(): list<NavigationNode>`, `isEmpty(): bool`, `count(): int`, `totalCount(): int`, `referencedPageIds(): list<int>`, `referencedEntryKeys(): list<string>`, `childrenParentIds(): list<int>`, `toArray(): array`, `toPublicArray(): array`, `toCachePayload(): array`, `fromCachePayload(MenuDefinition $menu, array $data): self`.
- **`NavigationNode`:**
  - Readonly properties: `$id`, `$menuHandle`, `$parentId`, `$type`, `$title`, `$description`, `$panelHandle`, `$icon`, `$url`, `$depth`, `$sort`, `$openNewTab`, `$isExternal`, `$isPassive`, `$passiveKind`, `$pageId`, `$entryId`, `$entryType`, `$itemClasses`, `$linkClasses`, `$attributes`, `$customData`, `$visible`, `$targetPublished`.
  - Methods: `children(): list<NavigationNode>`, `hasChildren(): bool`, `addChild(self $child): self`, `parent(): ?NavigationNode`, `ancestors(): list<NavigationNode>`, `isActive(): bool`, `setActive(bool $active): self`, `isActiveTrail(): bool`, `setActiveTrail(bool $activeTrail): self`, `isDivider(): bool`, `iconSvg(int $size = 16, string $extraClass = ''): string`, `getCustom(string $field, mixed $default = null): mixed` (reads strictly from the redacted `customData` map), `entryItem(): ?EntryItem`, `NavigationNode::fromArray(array $data): self`, `toArray(): array`, `toPublicArray(): ?array`.
  - `$panelHandle` resolves strictly on root-level items (`$depth === 0`); nested items resolve `''`.
- **`NavigationBreadcrumbs` & `BreadcrumbItem`:**
  - Methods: `items(): list<BreadcrumbItem>`, `first(): ?BreadcrumbItem`, `last(): ?BreadcrumbItem`, `isEmpty(): bool`, `count(): int`, `toArray(): list<array{title: string, url: string, isCurrent: bool, pageId: int, nodeId: string}>`, `toSchemaOrg(?string $httpUrlPrefix = null): array` (filters empty titles, omits non-last non-navigable `#` items, rejects userinfo `@` in prefixes).

## 3. HTML Renderer: `ProcessWire\MarkupNavigation`

### `renderTree(NavigationTree $tree, array $options = []): string`

| Option | Type | Default | Description |
|---|---|---|---|
| `preset` | `string` | `'default'` | Built-in class preset: `'default'`, `'uikit'`, `'tailwind'`, or `'plain'`. |
| `navTag` | `string` | `'nav'` | Outer wrapper tag (`'nav'`, `'div'`, `'aside'`, `'header'`, `'footer'`, `'section'`, or `''` to omit; `null` falls back to `'nav'`). |
| `ariaLabel` | `string` | `$menu->title` (`''` on `div`) | `aria-label` on semantic landmark wrappers. When `navTag => 'div'`, default `aria-label` is suppressed; passing an explicit non-empty `ariaLabel` emits `role="navigation" aria-label="..."`. |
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
| `dividerClass` | `string` | Preset value | CSS class added to passive `<li aria-hidden="true"><span role="separator"></span></li>` dividers. |
| `dropdownAria` | `bool` | `true` | Emit `aria-haspopup="true"` and `aria-expanded` on parent links. |
| `renderIcons` | `bool` | `false` | Prepend sanitized inline vector `<svg>` (`$node->iconSvg()`). |
| `iconSize` | `int` | `16` | Pixel size for rendered icons. |
| `iconClass` | `string` | `'nav-icon'` | CSS class applied to rendered `<svg>` icons. |
| `maxDepth` | `int` | `0` (menu max) | Override max rendered depth (`<= 0` inherits `$tree->menu->maxDepth`). |
| `itemCallback` | `?callable` | `null` | `fn(NavigationNode $node, string $defaultInnerHtml, int $depth): string` callback. |

### `renderBreadcrumbs(NavigationBreadcrumbs $breadcrumbs, array $options = []): string`

Rendering options: `navClass` (`'nav-breadcrumbs'`), `ariaLabel` (`'Breadcrumb'`), `listClass` (`'nav-breadcrumb-list'`), `itemClass` (`'nav-breadcrumb-item'`), `activeClass` (`'is-active'`), `linkClass` (`'nav-breadcrumb-link'`), `separator` (`''`), `schemaJsonLd` (`bool = false`). Pass trail resolution options (`menu`, `prependHome`, `homeLabel`, `includeCurrent`, `language`) to `Navigation::breadcrumbs()` or `Navigation::renderBreadcrumbs()`.

### `renderJsonLd(NavigationBreadcrumbs $breadcrumbs): string`

Renders a standalone `<script type="application/ld+json">` Schema.org `BreadcrumbList` block (`JSON_HEX_*` hardened). Returns `''` when `$breadcrumbs->isEmpty()` or `itemListElement` is empty.

## 4. Custom Node Target Adapters (`NodeTargetResolverInterface`)

Implement `Totoglu\Navigation\Contracts\NodeTargetResolverInterface` and register via `$wire->navigation->registerAdapter($adapter)` (or declare `'navigationHooks' => ['Navigation::tree']` in `getModuleInfo()` for lazy loading):

- `supports(string $nodeType): bool`
- `resolve(EntryItem $rawNode, ResolutionContext $context): ResolvedTarget`
- `TreeBuilder::supportsNodeType(string $nodeType): bool` checks registered adapters; `NodeHierarchyManager` and `NodePayloadMapper` preserve supported custom `node_type` slugs across `createNode()`, `saveNode()`, `export()`, and `import()`.

`ResolvedTarget` is an immutable `readonly class` holding `$title`, `$url`, `$visible`, `$targetPublished`, `$isExternal`, `$isPassive`, `$passiveKind`, `$pageId`, `$entryId`, `$entryType`, and `$dynamicChildren`.

## 5. Storage Blueprints, `target_link` Mapping & Guardrails

### `NavigationBlueprints` (`Totoglu\Navigation\Schema\NavigationBlueprints`)

- Constants: `TYPE_MENUS = 'navigation-menus'` (`revisions: 10`, `sluggable: false`), `TYPE_NODES = 'navigation-nodes'` (`revisions: 10`, `sluggable: false`), `NODE_TYPE_PREFIX = 'navigation-node-'`.
- Methods: `register(Entries $entries, bool $force = false): void`, `registerMenuNodeBlueprint(Entries $entries, MenuDefinition $menu, bool $force = false): string`, `isNavigationType(string $type): bool`, `isInternalSystemType(Entries $entries, string $type): bool`, `isNodeType(string $type): bool`, `registeredNodeTypes(Entries $entries, ?MenuDefinition $menu = null, array $menus = []): list<string>`, `baseNodeFieldNames(): list<string>`.

### `NodePayloadMapper` & Canonical `target_link` Structure

- `NodePayloadMapper::hydrateLinkFieldFromNode(EntryItem $node): array` / `applyLinkFieldToNode(EntryItem $node, mixed $rawLink): void` / `normalizeAndValidateNode(EntryItem $node, MenuDefinition $menu, bool $applyFallbackTitle = true, ?callable $customTypeChecker = null): void`.
- Canonical virtual `target_link` keys (projected onto indexed columns, never stored in blueprints):
  - `page`: `['type' => 'page', 'pageId' => int, 'query' => string, 'anchor' => string, 'target' => '_self'|'_blank', 'rel' => string]`
  - `entry`: `['type' => 'entry', 'resourceType' => string, 'resourceId' => string, 'query' => string, 'anchor' => string, 'target' => '_self'|'_blank', 'rel' => string]`
  - `url` / `email` / `tel`: `['type' => 'url'|'email'|'tel', 'url' => string, 'query' => string, 'anchor' => string, 'target' => '_self'|'_blank', 'rel' => string]`
- `PageTargetAdapter::extractPageId(EntryItem $rawNode): int` / `extractPageIdFromValue(mixed $raw): int`.
- `NavigationPorter`: `MAX_IMPORT_BYTES = 10485760` (10 MB), `MAX_IMPORT_MENUS = 500`, `MAX_IMPORT_NODES_PER_MENU = 5000`, `MAX_IMPORT_TOTAL_NODES = 20000`.

### `NavigationSelectorGuard` (`Totoglu\Navigation\Security\NavigationSelectorGuard`)

- Constants: `FORBIDDEN_TEMPLATES` (`admin`, `user`, `role`, `permission`, `language`), `ALLOWED_ATTRIBUTES`, `ALLOWED_ATTRIBUTE_PATTERN`, `BUILTIN_SORT_FIELDS`, `FORBIDDEN_SORT_FIELDS`.
- Methods: `scalarInput(mixed $value): string`, `toBool(mixed $value): bool`, `sanitizeUrl(string $url): string`, `sanitizeUrlSuffix(string $suffix): string`, `sanitizePermissionName(mixed $raw): string`, `sanitizePanelHandle(mixed $raw): string`, `sanitizeIconName(mixed $raw): string`, `sanitizeAttributes(mixed $raw): array`, `sanitizeKeyValueAttributes(mixed $raw): array`, `isAllowedAttributeName(string $name): bool`, `isAllowedNavigationPage(Page $page, ?Config $config = null): bool`, `isSystemPage(Page $page, ?Config $config = null): bool`, `resolveViewablePage(Pages $pages, ?Sanitizer $sanitizer, int|string $idOrPath): ?Page`, `filterAllowedNodeFields(array $data, MenuDefinition $menu): array`, `sanitizeSortField(string $field): string`, `resolveChildrenSortField(string $raw, ?Fields $fields = null): string`, `sanitizeSortDirection(string $dir): string`, `compileChildrenSelector(int $parentPageId, int $limit = 10, string $sortField = 'sort', string $sortDir = 'asc', bool $includeHidden = false, ?Config $config = null, ?Fields $fields = null): string`, `parseCssClasses(mixed $raw): list<string>`, `decodePageTitle(Page $page, string $fallback = '', ?Page $language = null): string`.

## 6. Admin Controller, Form Builder & Presenter

`ProcessNavigation` (`extends ProcessReact`, installed under `Setup > Navigation`) provides:
- `___execute()`: Menu tree workspace (`./?menu=...` and `?import=1`, `Navigation/Workspace`), CSRF-validated `nav_action` mutations (slide-over `Sheet` node drawer and `importJson` Dialog), `POST` `InputfieldFileAjax=1` uploads on custom menu fields, and co-editor `navigation:tree:{handle}` + `entry:{blueprint}:{id}` presence notifications.
- `___executeEditMenu()`: Menu schema create/settings route (`./edit-menu/?id=...` or `?handle=...`) rendered via `Entries` `DualSourceRecordEditor` (`DualSourceEditorSpec` rendering `Entries/RecordEditor`), supporting YAML overrides, handle collision checks, handle rename migration, revisions (`revisions: 10`), and DB-only delete.
- `___executeExport()`: Read-only JSON export download (`navigation-{handle}.json` or `navigation-all.json`) emitting `Content-Type: application/json; charset=utf-8`, `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`, and `Content-Disposition: attachment`.
- `___executeNavJSON()` / `___translations()`: Admin dropdown quick links (linking Import to `?import=1`) and static localization catalog (`'ProcessNavigation'`).
- `getModuleScriptAssets(bool $includeEntriesAssets = true): list<string>` / `getModuleStyleAssets(bool $includeEntriesAssets = true): list<string>`.

`NodeEditorFormBuilder` (`Totoglu\Navigation\Support\NodeEditorFormBuilder`) provides `buildForm()`, `serializeForm()`, `processSubmission()`, and `populateFromInput()`.

`NavigationTreePresenter` (`Totoglu\Navigation\Support\NavigationTreePresenter`) provides `buildMenuTabs()`, `buildAppShellNavItems()`, and `serializeTreeBranch()` (emitting `locked`, `draggable`, `canIndent`, `canOutdent`, and `canAddChild` row states).

## 7. Optional Sibling Integrations (`src/Integration/*`)

### `Headless` (`Totoglu\Navigation\Integration\Headless\Integration` & `NavigationHeadlessProvider`)

Mounts under `/api/v1/navigation/*` when `Headless` is installed via `'headlessProviders' => ['navigation']`. Forwarded webhook events: `navigation.saved`, `navigation.reordered`, `navigation.deleted`. Supports `TransformationContext::$language`, OpenAPI 3.1 (`schema()`, `componentSchemas()`, `resourceSchema('navigation')`), and TypeScript generation (`typeScript('navigation')`).

Scope rules: public read endpoints allow anonymous access; authenticated principals require `navigation:read`, `navigation:write` (implies `navigation:read`), `navigation:*`, or `*`. Missing or forbidden `page_id`/`path` queries isolate against `$pages->newNullPage()`, and `page_id` accepts only strict integers or digit-only strings.

| Method | Endpoint | Scope / Permission | Query / Body Parameters | Response Payload |
|---|---|---|---|---|
| `GET` | `/api/v1/navigation` | `navigation:read` (when authenticated) | None | `{"menus": [...], "total": int}` (`MenuDefinition::toPublicArray()`) |
| `GET` | `/api/v1/navigation/breadcrumbs` | `navigation:read` (when authenticated) | `path`, `page_id`, `prepend_home`, `include_current` | `{"breadcrumbs": [...], "schema": {...}}` |
| `GET` | `/api/v1/navigation/{handle}` | `navigation:read` (when authenticated) | `path`, `page_id` | `NavigationTree::toPublicArray()` |
| `GET` | `/api/v1/navigation/{handle}/breadcrumbs` | `navigation:read` (when authenticated) | `path`, `page_id`, `prepend_home`, `include_current` | `{"breadcrumbs": [...], "schema": {...}}` |
| `POST` | `/api/v1/navigation/{handle}/reorder` | Authenticated principal + `navigation:write` + `canEditMenu()` | `{"nodes": [{"id": "...", "parent_id": "...", "sort": 0}]}` (flat list) | `{"menu": string, "updated": int}` |

HTTP error codes: `400` (`invalid_handle`), `401` (`unauthorized`), `403` (`forbidden`, `demo_mode`), `404` (`menu_not_found`, `not_found`), `405` (`method_not_allowed`), `422` (`invalid_payload`, `validation_error`), `500` (`internal_error`, sanitized when `$config->debug === false`).

## 8. Admin Controller & Presenter Helpers

- **`ProcessNavigation::checkAccess(array $data): bool`:** `permissionMethod` callback declared in `ProcessNavigation.info.php` allowing users with either `navigation` or `navigation-admin` (matching `AdminIntegrationRegistrar` workspace/widget `accessCallback`).
- **`ProcessNavigation::inertiaShared(): array`:** Merges `parent::inertiaShared()` with `Entries::requireInstance($this)->companionI18nProps()` so `Navigation/Workspace` and `Entries/RecordEditor` (`./edit-menu/`) share canonical `workspace` and `i18n` context. Under `?modal=1`, both routes suppress full `AppShell` workspace chrome (`isModal: true` on `Navigation/Workspace`, `inlineSingle: true` + `modal: true` without `workspace` on `Entries/RecordEditor`) and preserve `modal=1` across links and redirects.
- **`NavigationTreePresenter::buildAppShellNavSections(...)`:** Builds categorized `AppShell` sidebar sections (`Menus` + admin-only `Manage` with `New Menu` and `Import JSON`) mirrored across Workspace and Menu Settings.
- **`NavigationSelectorGuard::isInternalException(\Throwable $e): bool`:** Classifies internal database (`WireDatabaseException`, `PDOException`), filesystem (`WireFilesException`), and non-domain exceptions so `ProcessNavigation`, `NodeEditorFormBuilder`, and `NavigationHeadlessProvider` log them to `navigation` and return safe messages when `$config->debug === false`.
- **`TreeBuilder::loadRawNodes(MenuDefinition $menu, bool $includeUnpublished = false, bool $includeTrash = false): array`:** Optional `$includeTrash = true` is used by `NavigationPorter::import(..., 'replace')` to enforce `STATUS_LOCKED` on and purge trashed nodes cleanly.
