<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\React\Icon\IconManager;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Navigation\Cache\NavigationTreeCache;
use Totoglu\Navigation\Contracts\NodeTargetResolverInterface;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NavigationBreadcrumbs;
use Totoglu\Navigation\Entity\NavigationTree;
use Totoglu\Navigation\Hierarchy\NodeHierarchyManager;
use Totoglu\Navigation\Resolution\BreadcrumbBuilder;
use Totoglu\Navigation\Resolution\TreeBuilder;
use Totoglu\Navigation\Schema\MenuRegistry;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;
use Totoglu\Navigation\Support\AdminIntegrationRegistrar;
use Totoglu\Navigation\Sync\PageSyncManager;
use Totoglu\Navigation\Transfer\NavigationPorter;

/**
 * Core Navigation service module registered at `$wire->navigation` (`wire('navigation')`).
 *
 * @method NavigationTree tree(string $handle, array<string, mixed> $options = [])
 * @method NavigationBreadcrumbs breadcrumbs(?Page $page = null, array<string, mixed> $options = [])
 * @method string render(string $handle, array<string, mixed> $options = [])
 * @method string renderBreadcrumbs(?Page $page = null, array<string, mixed> $options = [])
 * @method string renderJsonLd(?Page $page = null, array<string, mixed> $options = [])
 * @method EntryItem saveMenu(MenuDefinition|array<string, mixed> $menu, array<string, mixed> $saveMeta = [])
 * @method bool deleteMenu(string $handle, bool $deleteNodes = true)
 * @method EntryItem createNode(string $menuHandle, array<string, mixed> $data = [])
 * @method bool saveNode(EntryItem $node)
 * @method bool moveNode(string $nodeId, ?string $newParentId, ?int $newSort = null)
 * @method bool indentNode(string $nodeId)
 * @method bool outdentNode(string $nodeId)
 * @method bool moveNodeSibling(string $nodeId, int $direction)
 * @method int reorderTree(string $menuHandle, array<int, array<string, mixed>> $treeOrder)
 * @method ?EntryItem duplicateNode(string $nodeId)
 * @method int deleteNode(string $nodeId, bool $cascadeChildren = true)
 * @method void clearCache(?string $menuHandle = null)
 * @method array{version: int, exportedAt: string, menus: list<array<string, mixed>>} export(?string $menuHandle = null)
 * @method string exportJson(?string $menuHandle = null)
 * @method array{menus: int, nodes: int, skipped: int} import(array<string, mixed>|string $payload, string $mode = 'upsert', bool $dryRun = false)
 * @method void dispatchEvent(string $event, array<string, mixed> $payload = [])
 * @method array<string, string> panelOptions(MenuDefinition $menu)
 */
class Navigation extends WireData implements Module
{
	public const CACHE_NAMESPACE = 'navigation';

	/**
	 * Icon names used across Navigation React UI, Blueprints, and Admin menus.
	 *
	 * @var list<string>
	 */
	public const array ADMIN_ICONS = [
		'adjustments-horizontal',
		'alert-triangle',
		'align-left',
		'arrow-down',
		'arrow-up',
		'arrows-sort',
		'arrows-up-down',
		'binary-tree-2',
		'brackets-contain',
		'category',
		'chevron-down',
		'chevron-left',
		'chevron-right',
		'circle-plus',
		'clock',
		'code',
		'compass',
		'copy',
		'corner-down-right',
		'dots-vertical',
		'download',
		'external-link',
		'eye',
		'eye-off',
		'file-import',
		'file-text',
		'folder-open',
		'hash',
		'heading',
		'home',
		'icons',
		'layout-dashboard',
		'layout-grid',
		'link',
		'list',
		'list-details',
		'list-tree',
		'lock',
		'menu-2',
		'pencil',
		'plus',
		'refresh',
		'separator-horizontal',
		'settings',
		'sitemap',
		'sparkles',
		'stack-2',
		'tag',
		'trash',
		'typography',
		'upload',
		'world',
		'x',
	];

	/**
	 * Hookable `Navigation::*` methods that trigger lazy loading of installed `'navigationHooks'` modules.
	 *
	 * @var list<string>
	 */
	private const array HOOK_PULL_METHODS = [
		'tree',
		'render',
		'breadcrumbs',
		'renderBreadcrumbs',
		'renderJsonLd',
		'panelOptions',
		'export',
		'exportJson',
		'dispatchEvent',
	];

	private ?MenuRegistry $menuRegistry = null;
	private ?TreeBuilder $treeBuilder = null;
	private ?NavigationTreeCache $treeCache = null;
	private ?NodeHierarchyManager $hierarchyManager = null;
	private ?BreadcrumbBuilder $breadcrumbBuilder = null;
	private ?PageSyncManager $pageSyncManager = null;
	private ?NavigationPorter $porter = null;
	private ?Entries $boundEntries = null;
	private int $lazyBlueprintsEntriesObjectId = 0;
	private bool $integrationsBooted = false;
	private bool $uninstalling = false;

	/** @var list<class-string> */
	private array $bootedIntegrations = [];
	private bool $hooksRegistered = false;
	/** @var list<string> */
	private array $hookIds = [];
	/** @var array<string, true|list<string>>|null */
	private ?array $pullDiscoveryIndex = null;
	/** @var array<string, bool> */
	private array $pulledModules = [];
	/** @var array<string, bool> */
	private array $pullingModules = [];
	/** @var array<string, bool> */
	private array $pulledHookTargets = [];
	/** @var list<NodeTargetResolverInterface> */
	private array $customAdapters = [];
	private bool $customAdapterPullAttempted = false;

	public function __construct()
	{
		parent::__construct();
		$this->registerAutoloading();
	}

	public function wired(): void
	{
		parent::wired();
		$this->registerAutoloading();
		$this->uninstalling = false;
		$this->wire('navigation', $this);
	}

	private function registerAutoloading(): void
	{
		$classLoader = $this->wire()->classLoader;
		$classLoader->addNamespace('Totoglu\\Navigation', __DIR__ . '/src/');
		$classLoader->addNamespace('Totoglu\\Navigation\\Commands', __DIR__ . '/commands/');
	}

	public function init(): void
	{
		$this->uninstalling = false;
		$wire = $this->wire();
		$react = $wire->fuel->get('react');
		if ($react instanceof React && $react->shouldRegisterFieldHooks()) {
			IconManager::registerAdminIcons(self::ADMIN_ICONS);
			$registrar = new AdminIntegrationRegistrar($this);
			$this->wire($registrar);
			$registrar->registerDeferredIntegrations();
		}

		$entries = $wire->fuel->get('entries');
		if ($entries instanceof Entries) {
			$this->registerLazyBlueprints($entries);
		}

		$this->pageSyncManager()->registerHooks();
		$this->bootIntegrations();
		$this->registerLifecycleHooks();
	}

	private function registerLifecycleHooks(): void
	{
		if ($this->hooksRegistered) {
			return;
		}
		$this->hooksRegistered = true;

		$this->hookIds[] = (string) $this->addHookAfter('Modules::refresh', function (): void {
			$this->resetPullDiscoveryCache();
		});
		$this->hookIds[] = (string) $this->addHookAfter('Modules::uninstall', function (): void {
			$this->resetPullDiscoveryCache();
		});
		$this->hookIds[] = (string) $this->addHookAfter('ProcessWire::finished', function (): void {
			$this->pageSyncManager?->flushPendingSaveMany();
			$this->treeCache?->flushPendingWireCache();
			$this->menuRegistry?->flushPendingWireCache();
		});
	}

	private function registerLazyBlueprints(Entries $entries): void
	{
		if ($this->uninstalling) {
			return;
		}

		$objectId = spl_object_id($entries);
		if ($this->lazyBlueprintsEntriesObjectId === $objectId) {
			return;
		}
		$this->lazyBlueprintsEntriesObjectId = $objectId;

		$entries->registry()->registerLazyResolver('navigation-', function (string $name) use ($entries): void {
			$activeNav = $entries->wire()->fuel->get('navigation');
			$nav = $activeNav instanceof self ? $activeNav : $this;
			NavigationBlueprints::register($entries);
			if (str_starts_with($name, NavigationBlueprints::NODE_TYPE_PREFIX)) {
				$handle = substr($name, strlen(NavigationBlueprints::NODE_TYPE_PREFIX));
				if ($handle !== '') {
					$menu = $nav->menu($handle);
					if ($menu instanceof MenuDefinition) {
						NavigationBlueprints::registerMenuNodeBlueprint($entries, $menu);
					}
				}
			}
		}, 'navigation');
	}

	/**
	 * Intercept hookable `Navigation::*` calls before `WireHooks::runHooks()` snapshots hooks
	 * so installed `navigationHooks` listener modules load lazily on demand.
	 *
	 * @param string $method
	 * @param array<int|string, mixed> $arguments
	 */
	public function __call($method, $arguments): mixed
	{
		if (in_array($method, self::HOOK_PULL_METHODS, true)) {
			$this->pullHookModulesForTarget('Navigation::' . $method);
		}

		return parent::__call($method, $arguments);
	}

	/**
	 * Build a memoized index of installed modules declaring `'navigationHooks'` in `getModuleInfo()`.
	 *
	 * @return array<string, true|list<string>>
	 */
	public function discoverPullModules(): array
	{
		if ($this->pullDiscoveryIndex !== null) {
			return $this->pullDiscoveryIndex;
		}

		$index = [];
		$modules = $this->wire()->modules;
		$allInfo = $modules->getModuleInfo('*');
		if (!is_array($allInfo)) {
			return $this->pullDiscoveryIndex = $index;
		}

		foreach ($allInfo as $key => $info) {
			if (!is_array($info)) {
				continue;
			}
			$modName = isset($info['name']) && is_string($info['name']) && trim($info['name']) !== ''
				? trim($info['name'])
				: (is_string($key) ? trim($key) : '');
			if ($modName === '' || $modName === 'Navigation' || !$modules->isInstalled($modName)) {
				continue;
			}

			$hookSpec = $info['navigationHooks'] ?? null;
			if ($hookSpec === true) {
				$index[$modName] = true;
			} elseif (is_string($hookSpec)) {
				$norm = self::normalizeHookTarget($hookSpec);
				if ($norm !== '') {
					$index[$modName] = [$norm];
				}
			} elseif (is_array($hookSpec)) {
				$targets = [];
				foreach ($hookSpec as $rawTarget) {
					if (is_string($rawTarget)) {
						$norm = self::normalizeHookTarget($rawTarget);
						if ($norm !== '') {
							$targets[] = $norm;
						}
					}
				}
				if ($targets !== []) {
					$index[$modName] = array_values(array_unique($targets));
				}
			}
		}

		ksort($index);

		return $this->pullDiscoveryIndex = $index;
	}

	/**
	 * Lazily load installed `navigationHooks` modules targeting `$target` (idempotent & re-entrancy safe).
	 *
	 * @return list<string> Module names loaded during this call
	 */
	public function pullHookModulesForTarget(string $target): array
	{
		$cleanTarget = self::normalizeHookTarget($target);
		if ($cleanTarget === '' || isset($this->pulledHookTargets[$cleanTarget])) {
			return [];
		}

		$this->pulledHookTargets[$cleanTarget] = true;
		$hooks = $this->discoverPullModules();
		if ($hooks === []) {
			return [];
		}

		$pulled = [];
		foreach ($hooks as $modName => $spec) {
			if ($spec !== true && !in_array($cleanTarget, $spec, true)) {
				continue;
			}
			if ($this->loadPullModule($modName)) {
				$pulled[] = $modName;
			}
		}

		return $pulled;
	}

	/**
	 * Reset cached pull-discovery indexes and idempotency guards.
	 */
	public function resetPullDiscoveryCache(): void
	{
		$this->pullDiscoveryIndex = null;
		$this->pulledModules = [];
		$this->pullingModules = [];
		$this->pulledHookTargets = [];
		$this->customAdapterPullAttempted = false;
	}

	/**
	 * Ensure lazy sibling modules declaring `navigationHooks` have attached and executed
	 * their custom `NodeTargetResolverInterface` registration hooks before node normalization.
	 */
	public function ensureCustomAdaptersLoaded(?MenuDefinition $menu = null): void
	{
		if ($this->customAdapterPullAttempted) {
			return;
		}
		$this->customAdapterPullAttempted = true;

		$this->pullHookModulesForTarget('Navigation::tree');
		$this->pullHookModulesForTarget('Navigation::panelOptions');
		$this->panelOptions($menu ?? MenuDefinition::fromArray('default', []));
	}

	private function loadPullModule(string $modName): bool
	{
		if (isset($this->pulledModules[$modName]) || isset($this->pullingModules[$modName])) {
			return false;
		}

		$modules = $this->wire()->modules;
		if (!$modules->isInstalled($modName)) {
			return false;
		}

		$this->pullingModules[$modName] = true;
		try {
			$mod = $modules->getModule($modName, [
				'noPermissionCheck' => true,
				'noInstall' => true,
				'noThrow' => true,
			]);
			if ($mod instanceof Module) {
				$this->pulledModules[$modName] = true;

				return true;
			}

			return false;
		} finally {
			unset($this->pullingModules[$modName]);
		}
	}

	private static function normalizeHookTarget(string $raw): string
	{
		$clean = trim($raw);
		if ($clean === '') {
			return '';
		}
		if (str_starts_with($clean, '\\ProcessWire\\')) {
			$clean = substr($clean, strlen('\\ProcessWire\\'));
		} elseif (str_starts_with($clean, 'ProcessWire\\')) {
			$clean = substr($clean, strlen('ProcessWire\\'));
		}

		if (str_contains($clean, '::')) {
			[$owner, $method] = explode('::', $clean, 2);
			$owner = trim($owner);
			$method = ltrim(trim($method), '_');
			if ($owner === '' || $method === '') {
				return '';
			}

			return $owner . '::' . $method;
		}

		$method = ltrim($clean, '_');

		return $method !== '' ? 'Navigation::' . $method : '';
	}

	/**
	 * Direct invocation shortcut: `$navigation('main')` returns `NavigationTree`.
	 *
	 * @param string $key
	 * @param array<string, mixed> $options
	 */
	public function __invoke($key, array $options = []): NavigationTree
	{
		return $this->tree((string) $key, $options);
	}

	/**
	 * Resolve a module asset URL with a filemtime cache-buster, enforcing extension allowlist and directory containment.
	 */
	public function resolveModuleAssetUrl(string $relativePath): string
	{
		$cleanRelative = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
		if ($cleanRelative === '' || str_contains($cleanRelative, '..') || str_contains($cleanRelative, "\0")) {
			return '';
		}

		$ext = strtolower(pathinfo($cleanRelative, PATHINFO_EXTENSION));
		if (!in_array($ext, ['js', 'mjs', 'css'], true)) {
			return '';
		}

		$fullPath = __DIR__ . '/' . $cleanRelative;
		if (is_link($fullPath) || !is_file($fullPath)) {
			return '';
		}

		$realModuleDir = realpath(__DIR__);
		$realFile = realpath($fullPath);
		if ($realModuleDir === false || $realFile === false || !str_starts_with($realFile, $realModuleDir . DIRECTORY_SEPARATOR)) {
			return '';
		}

		$url = rtrim((string) ($this->wire()->config->urls->siteModules ?: '/site/modules/'), '/') . '/Navigation/' . $cleanRelative;
		$mtime = @filemtime($realFile);
		if (is_int($mtime) && $mtime > 0) {
			$url .= '?v=' . $mtime;
		}

		return $url;
	}

	/**
	 * Return bundled frontend script assets for the Navigation workspace and optional Entries node islands.
	 *
	 * @return list<string>
	 */
	public function getModuleScriptAssets(bool $includeEntriesAssets = true): array
	{
		$assets = [];
		$js = $this->resolveModuleAssetUrl('dist/ProcessNavigation.js');
		if ($js !== '') {
			$assets[] = $js;
		}

		if ($includeEntriesAssets) {
			$entries = Entries::instance($this);
			if ($entries instanceof Entries) {
				foreach ($entries->getEditorScriptAssets() as $editorScriptUrl) {
					if ($editorScriptUrl === '' || str_ends_with($editorScriptUrl, '/ProcessEntries.js') || str_contains($editorScriptUrl, '/ProcessEntries.js?')) {
						continue;
					}
					if (!in_array($editorScriptUrl, $assets, true)) {
						$assets[] = $editorScriptUrl;
					}
				}
			}
		}

		return $assets;
	}

	/**
	 * Return bundled stylesheet assets for the Navigation workspace and optional Entries node islands.
	 *
	 * @return list<string>
	 */
	public function getModuleStyleAssets(bool $includeEntriesAssets = true): array
	{
		$assets = [];
		$css = $this->resolveModuleAssetUrl('dist/Navigation.css');
		if ($css !== '') {
			$assets[] = $css;
		}

		if ($includeEntriesAssets) {
			$entries = Entries::instance($this);
			if ($entries instanceof Entries) {
				foreach ($entries->getEditorStyleAssets() as $entryCss) {
					if ($entryCss !== '' && !in_array($entryCss, $assets, true)) {
						$assets[] = $entryCss;
					}
				}
			}
		}

		return $assets;
	}

	/**
	 * Resolve the active `Navigation` service instance.
	 */
	public static function instance(?Wire $context = null): self
	{
		$wire = $context?->wire() ?? ProcessWire::getCurrentInstance();
		if ($wire !== null) {
			$nav = $wire->fuel->get('navigation');
			if ($nav instanceof self) {
				return $nav;
			}

			$modules = $wire->modules;
			if ($modules->isInstalled('Navigation')) {
				$mod = $modules->getModule('Navigation', ['noPermissionCheck' => true]);
				if ($mod instanceof self) {
					return $mod;
				}
			}
		}

		$instance = new self();
		if ($wire !== null) {
			$wire->wire($instance);
		}

		return $instance;
	}

	/**
	 * Return the active `React` engine instance.
	 */
	public function react(): React
	{
		return React::instance($this);
	}

	/**
	 * Boot optional sibling integrations shipped under `src/Integration/<Module>/Integration.php`.
	 * Each integration decides on its own whether its sibling module is available.
	 */
	private function bootIntegrations(): void
	{
		if ($this->integrationsBooted) {
			return;
		}
		$this->integrationsBooted = true;

		$integrationDir = __DIR__ . '/src/Integration';
		if (is_link($integrationDir) || !is_dir($integrationDir)) {
			return;
		}
		$realBase = realpath($integrationDir);
		if ($realBase === false) {
			return;
		}

		foreach (\glob($realBase . '/*/Integration.php') ?: [] as $file) {
			if (is_link($file) || is_link(\dirname($file)) || !is_file($file)) {
				continue;
			}
			$realFile = realpath($file);
			if ($realFile === false || !str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)) {
				continue;
			}
			$segment = \basename(\dirname($realFile));
			if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment) !== 1) {
				continue;
			}
			$class = 'Totoglu\\Navigation\\Integration\\' . $segment . '\\Integration';
			if (preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*$/', $class) !== 1 || !is_callable([$class, 'boot'])) {
				continue;
			}
			/** @var class-string $class */
			$ref = new \ReflectionClass($class);
			if (
				$ref->isAbstract()
				|| $ref->isInterface()
				|| $ref->isTrait()
				|| !$ref->hasMethod('boot')
				|| !$ref->getMethod('boot')->isPublic()
				|| !$ref->getMethod('boot')->isStatic()
			) {
				continue;
			}

			$class::boot($this);
			$this->bootedIntegrations[] = $class;
		}
	}

	/**
	 * Remove any hooks registered by booted optional sibling integrations during uninstall.
	 */
	private function unhookIntegrations(): void
	{
		foreach ($this->bootedIntegrations as $class) {
			$ref = new \ReflectionClass($class);
			if (
				$ref->hasMethod('unhook')
				&& $ref->getMethod('unhook')->isPublic()
				&& $ref->getMethod('unhook')->isStatic()
			) {
				$class::unhook($this);
			}
		}
		$this->bootedIntegrations = [];
		$this->integrationsBooted = false;
	}

	/**
	 * Register an additional directory path for `*.yaml` / `*.php` menu definitions.
	 */
	public function addPath(string $path): self
	{
		$this->menuRegistry()->addPath($path);
		$this->clearCache();
		return $this;
	}

	/**
	 * Register a custom `NodeTargetResolverInterface` adapter with `TreeBuilder`.
	 */
	public function registerAdapter(NodeTargetResolverInterface $adapter): self
	{
		if (!in_array($adapter, $this->customAdapters, true)) {
			$this->customAdapters[] = $adapter;
		}
		$this->treeBuilder()->registerAdapter($adapter);
		$this->clearCache();
		return $this;
	}

	/**
	 * Return all registered `MenuDefinition` schemas keyed by handle.
	 *
	 * @return array<string, MenuDefinition>
	 */
	public function menus(): array
	{
		if ($this->uninstalling) {
			return [];
		}

		return $this->menuRegistry()->all();
	}

	/**
	 * Retrieve a single `MenuDefinition` by handle (or null if not registered).
	 */
	public function menu(string $handle): ?MenuDefinition
	{
		if ($this->uninstalling) {
			return null;
		}

		return $this->menuRegistry()->get($handle);
	}

	/**
	 * Count persisted navigation nodes belonging to `$menuHandle` without resolving target adapters.
	 */
	public function countNodes(string $menuHandle, bool $includeUnpublished = true): int
	{
		$normalized = MenuDefinition::normalizeHandle($menuHandle);
		if ($normalized === '') {
			return 0;
		}

		$menu = $this->menuRegistry()->get($normalized) ?? MenuDefinition::fromArray($normalized, []);
		return $this->treeBuilder()->countRawNodes($menu, $includeUnpublished);
	}

	/**
	 * Batch-count persisted navigation nodes across multiple menus (`handle => count`) in one grouped SQL query.
	 *
	 * @param array<int|string, MenuDefinition|string> $menus
	 * @return array<string, int>
	 */
	public function countNodesByMenus(array $menus, bool $includeUnpublished = true): array
	{
		if ($menus === []) {
			return [];
		}

		$menuRegistry = $this->menuRegistry();
		/** @var array<string, MenuDefinition> $resolvedMenus */
		$resolvedMenus = [];
		foreach ($menus as $key => $menuOrHandle) {
			if ($menuOrHandle instanceof MenuDefinition) {
				$handle = $menuOrHandle->handle !== '' ? $menuOrHandle->handle : MenuDefinition::normalizeHandle((string) $key);
				if ($handle !== '') {
					$resolvedMenus[$handle] = $menuOrHandle;
				}
			} elseif (is_string($menuOrHandle)) {
				$handle = MenuDefinition::normalizeHandle($menuOrHandle);
				if ($handle !== '') {
					$resolvedMenus[$handle] = $menuRegistry->get($handle) ?? MenuDefinition::fromArray($handle, []);
				}
			}
		}

		return $this->treeBuilder()->countRawNodesByMenus($resolvedMenus, $includeUnpublished);
	}

	/**
	 * Check whether `$user` (or the current user) has permission to administer navigation schemas (`navigation-admin`).
	 */
	public function canAdminister(?User $user = null): bool
	{
		$user ??= $this->wire()->user;
		if (!$user->id || $user->isGuest()) {
			return false;
		}

		return $user->isSuperuser() || $user->hasPermission('navigation-admin');
	}

	/**
	 * Check whether `$user` (or the current user) has permission to edit nodes in `$menu`.
	 */
	public function canEditMenu(MenuDefinition|string $menu, ?User $user = null): bool
	{
		$user ??= $this->wire()->user;
		if (!$user->id || $user->isGuest()) {
			return false;
		}
		if ($user->isSuperuser() || $user->hasPermission('navigation-admin')) {
			return true;
		}
		if (!$user->hasPermission('navigation')) {
			return false;
		}

		$menuDef = $menu instanceof MenuDefinition ? $menu : $this->menu($menu);
		if ($menuDef === null || $menuDef->hasInvalidPermission) {
			return false;
		}
		if ($menuDef->permission !== '') {
			$safePermName = NavigationSelectorGuard::sanitizePermissionName($menuDef->permission);
			if ($safePermName === '') {
				return false;
			}
			$safePermSelector = $this->wire()->sanitizer->selectorValue($safePermName);
			$permObj = $this->wire()->permissions->get("name={$safePermSelector}");
			if (
				!$permObj instanceof Permission
				|| !$permObj->id
				|| $permObj->name !== $safePermName
				|| !$user->hasPermission($permObj)
			) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Return all `MenuDefinition` schemas editable/manageable by `$user` (or current user), keyed by handle.
	 *
	 * @return array<string, MenuDefinition>
	 */
	public function manageableMenus(?User $user = null): array
	{
		return array_filter(
			$this->menus(),
			fn(MenuDefinition $menu): bool => $this->canEditMenu($menu, $user)
		);
	}

	/**
	 * Resolve the hierarchical `NavigationTree` for menu `$handle`.
	 *
	 * @param array{currentPage?: ?Page, currentUrl?: string, includeHiddenPages?: bool, includeHiddenNodes?: bool, noCache?: bool, language?: Page|int|string|null} $options
	 */
	public function ___tree(string $handle, array $options = []): NavigationTree
	{
		$normalized = MenuDefinition::normalizeHandle($handle);
		$menu = $this->menuRegistry()->get($normalized);
		if ($menu === null) {
			$menu = MenuDefinition::fromArray($normalized !== '' ? $normalized : 'default', []);
		}

		return $this->treeCache()->resolve($menu, $options, $this->treeBuilder());
	}

	/**
	 * Resolve `NavigationBreadcrumbs` for `$page` (matching across specified `menu` handle or all registered menus).
	 *
	 * @param array{menu?: string, prependHome?: bool, homeLabel?: string, includeCurrent?: bool, language?: Page|int|string|null} $options
	 */
	public function ___breadcrumbs(?Page $page = null, array $options = []): NavigationBreadcrumbs
	{
		$targetPage = $page ?? $this->wire()->page;
		$builder = $this->breadcrumbBuilder();
		if (!$targetPage instanceof Page || !$targetPage->id) {
			return $builder->build($targetPage, [], $options);
		}

		$trees = [];
		$treeOptions = ['currentPage' => $targetPage];
		if (array_key_exists('language', $options)) {
			$treeOptions['language'] = $options['language'];
		}

		$menuHandle = isset($options['menu']) && is_string($options['menu']) ? trim($options['menu']) : '';
		$allowedParents = null;
		if ($menuHandle !== '') {
			$trees[] = $this->tree($menuHandle, $treeOptions);
		} else {
			$allowedParents = $builder->allowedBreadcrumbParents($targetPage);
			$candidatePageIds = [(int) $targetPage->id];
			foreach ($allowedParents as $allowedParent) {
				$candidatePageIds[] = (int) $allowedParent->id;
			}

			foreach ($this->menus() as $handle => $menuDef) {
				$candidateTree = $this->tree($handle, $treeOptions);
				if (array_intersect($candidatePageIds, $candidateTree->referencedPageIds()) === []) {
					continue;
				}
				if ($builder->treeContainsTrail($targetPage, $candidateTree, $allowedParents)) {
					$trees[] = $candidateTree;
					break;
				}
			}
		}

		return $builder->build($targetPage, $trees, $options, $allowedParents);
	}

	/**
	 * Render menu `$handle` as semantic HTML via `MarkupNavigation`.
	 *
	 * @param array<string, mixed> $options
	 */
	public function ___render(string $handle, array $options = []): string
	{
		$tree = $this->tree($handle, $options);
		return $this->markup()->renderTree($tree, $options);
	}

	/**
	 * Render breadcrumbs for `$page` as semantic HTML via `MarkupNavigation`.
	 *
	 * @param array<string, mixed> $options
	 */
	public function ___renderBreadcrumbs(?Page $page = null, array $options = []): string
	{
		$crumbs = $this->breadcrumbs($page, $options);
		return $this->markup()->renderBreadcrumbs($crumbs, $options);
	}

	/**
	 * Render Schema.org `BreadcrumbList` JSON-LD `<script>` tag for `$page`.
	 *
	 * @param array<string, mixed> $options
	 */
	public function ___renderJsonLd(?Page $page = null, array $options = []): string
	{
		$crumbs = $this->breadcrumbs($page, $options);
		return $this->markup()->renderJsonLd($crumbs);
	}

	/**
	 * Create or update a database-backed `MenuDefinition` in `navigation-menus`.
	 *
	 * @param MenuDefinition|array<string, mixed> $menu
	 * @param array{status?: int, revisionNote?: string, expectedModified?: ?int} $saveMeta
	 */
	public function ___saveMenu(MenuDefinition|array $menu, array $saveMeta = []): EntryItem
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation changes are disabled in demo mode.');
		}
		$saved = $this->menuRegistry()->saveMenu($menu, $saveMeta);
		$this->clearCache();
		$this->dispatchEvent('navigation.saved', [
			'kind' => 'menu',
			'handle' => (string) $saved->get('handle'),
			'id' => $saved->id,
		]);
		return $saved;
	}

	/**
	 * Delete a database-backed menu definition (and optionally all its nodes).
	 */
	public function ___deleteMenu(string $handle, bool $deleteNodes = true): bool
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation changes are disabled in demo mode.');
		}
		$normalized = MenuDefinition::normalizeHandle($handle);
		$deleted = $this->menuRegistry()->deleteMenu($normalized, $deleteNodes);
		$this->clearCache($normalized);

		if ($deleted) {
			$this->dispatchEvent('navigation.deleted', [
				'kind' => 'menu',
				'handle' => $normalized,
			]);
		}

		return $deleted;
	}

	/**
	 * Instantiate a new navigation node `EntryItem` for `$menuHandle` (does not persist until `saveNode()`).
	 *
	 * @param array<string, mixed> $data
	 */
	public function ___createNode(string $menuHandle, array $data = []): EntryItem
	{
		return $this->hierarchyManager()->createNode($menuHandle, $data);
	}

	/**
	 * Validate hierarchy constraints (`maxDepth`, parent existence, cycle safety) and persist `$node`.
	 */
	public function ___saveNode(EntryItem $node): bool
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation changes are disabled in demo mode.');
		}
		$saved = $this->hierarchyManager()->saveNode($node);
		if ($saved) {
			$menuHandle = MenuDefinition::normalizeHandle((string) $node->get('menu_handle'));
			$this->clearCache($menuHandle);
			$this->dispatchEvent('navigation.saved', [
				'kind' => 'node',
				'menu' => $menuHandle,
				'id' => $node->id,
			]);
		}

		return $saved;
	}

	/**
	 * Move `$nodeId` to a new parent (`null` or `''` for root) and optional sort position.
	 */
	public function ___moveNode(string $nodeId, ?string $newParentId, ?int $newSort = null): bool
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation changes are disabled in demo mode.');
		}
		return $this->finalizeNodeReorder($this->hierarchyManager()->moveNode($nodeId, $newParentId, $newSort), $nodeId);
	}

	/**
	 * Indent `$nodeId` one level deeper by making it the last child of its immediate previous sibling.
	 */
	public function ___indentNode(string $nodeId): bool
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation changes are disabled in demo mode.');
		}
		return $this->finalizeNodeReorder($this->hierarchyManager()->indentNode($nodeId), $nodeId);
	}

	/**
	 * Outdent `$nodeId` one level up by making it the next sibling after its current parent.
	 */
	public function ___outdentNode(string $nodeId): bool
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation changes are disabled in demo mode.');
		}
		return $this->finalizeNodeReorder($this->hierarchyManager()->outdentNode($nodeId), $nodeId);
	}

	/**
	 * Shift `$nodeId` up (`$direction = -1`) or down (`$direction = 1`) among its siblings.
	 */
	public function ___moveNodeSibling(string $nodeId, int $direction): bool
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation changes are disabled in demo mode.');
		}
		return $this->finalizeNodeReorder($this->hierarchyManager()->moveNodeSibling($nodeId, $direction), $nodeId);
	}

	private function finalizeNodeReorder(?string $menuHandle, string $nodeId): bool
	{
		if ($menuHandle === null) {
			return false;
		}
		$this->clearCache($menuHandle);
		$this->dispatchEvent('navigation.reordered', [
			'menu' => $menuHandle,
			'nodeId' => strtolower(trim($nodeId)),
		]);

		return true;
	}

	/**
	 * Batch-reorder a menu's entire node tree from a canonical flat list `[{'id': '...', 'parent_id': '...', 'sort': 0}]`.
	 *
	 * @param list<array<string, mixed>> $treeOrder
	 */
	public function ___reorderTree(string $menuHandle, array $treeOrder): int
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation changes are disabled in demo mode.');
		}
		$normalized = MenuDefinition::normalizeHandle($menuHandle);
		$savedCount = $this->hierarchyManager()->reorderTree($normalized, $treeOrder);
		if ($savedCount > 0) {
			$this->clearCache($normalized);
			$this->dispatchEvent('navigation.reordered', [
				'menu' => $normalized,
				'updatedCount' => $savedCount,
			]);
		}

		return $savedCount;
	}

	/**
	 * Duplicate a navigation node (at the same parent level, immediately after the original).
	 */
	public function ___duplicateNode(string $nodeId): ?EntryItem
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation changes are disabled in demo mode.');
		}
		$cloned = $this->hierarchyManager()->duplicateNode($nodeId);
		if ($cloned instanceof EntryItem) {
			$menuHandle = MenuDefinition::normalizeHandle((string) $cloned->get('menu_handle'));
			$this->clearCache($menuHandle);
			$this->dispatchEvent('navigation.saved', [
				'kind' => 'node',
				'menu' => $menuHandle,
				'id' => $cloned->id,
			]);
		}

		return $cloned;
	}

	/**
	 * Delete a navigation node and either cascade-delete its descendants or promote them to its parent.
	 */
	public function ___deleteNode(string $nodeId, bool $cascadeChildren = true): int
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation changes are disabled in demo mode.');
		}
		$targetId = strtolower(trim($nodeId));
		$result = $this->hierarchyManager()->deleteNode($targetId, $cascadeChildren);
		$deletedCount = $result['deletedCount'];
		$menuHandle = $result['menuHandle'];

		if ($menuHandle !== '') {
			$this->clearCache($menuHandle);
		}
		if ($deletedCount > 0) {
			$this->dispatchEvent('navigation.deleted', [
				'kind' => 'node',
				'menu' => $menuHandle,
				'id' => $targetId,
				'deletedCount' => $deletedCount,
			]);
		}

		return $deletedCount;
	}

	/**
	 * Clear in-memory, WireCache, and Entries navigation caches.
	 */
	public function ___clearCache(?string $menuHandle = null): void
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation cache clear is disabled in demo mode.');
		}
		$this->treeCache()->clear($menuHandle);
		$this->menuRegistry()->clearCache();
	}

	/**
	 * Targeted cache invalidation: invalidate only cached menus whose trees reference `$pageId`
	 * or track `$pageId` / `$parentPageId` via `Page Children` (`children`) branches.
	 */
	public function invalidateForPage(int $pageId, int $parentPageId = 0): void
	{
		$this->treeCache()->invalidateForPage($pageId, $parentPageId);
	}

	/**
	 * Targeted ancestor cache invalidation: invalidate cached menus referencing any descendant of `$ancestorPageId`.
	 */
	public function invalidateForAncestorPage(int $ancestorPageId): void
	{
		$this->treeCache()->invalidateForAncestorPage($ancestorPageId);
	}

	/**
	 * Targeted cache invalidation: invalidate cached menus whose `entry` nodes reference `$entry`.
	 */
	public function invalidateForEntry(EntryItem $entry): void
	{
		$this->treeCache()->invalidateForEntry($entry);
	}

	/**
	 * Export one or all menus and their node hierarchies as an associative array.
	 *
	 * @return array<string, mixed>
	 */
	public function ___export(?string $menuHandle = null): array
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation export is disabled in demo mode.');
		}
		return $this->porter()->export($menuHandle);
	}

	/**
	 * Export one or all menus and their node hierarchies as a formatted JSON string.
	 */
	public function ___exportJson(?string $menuHandle = null): string
	{
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation export is disabled in demo mode.');
		}
		return $this->porter()->exportJson($menuHandle);
	}

	/**
	 * Import menus and node hierarchies from an array or JSON string (`$mode = 'upsert' | 'replace' | 'skip'`).
	 *
	 * @param array<string, mixed>|string $payload
	 * @return array{menus: int, nodes: int, skipped: int}
	 */
	public function ___import(array|string $payload, string $mode = 'upsert', bool $dryRun = false): array
	{
		if (!$dryRun && (bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Navigation import is disabled in demo mode.');
		}
		$stats = $this->porter()->import($payload, $mode, $dryRun);
		if ($dryRun) {
			return $stats;
		}
		$this->clearCache();
		if ($stats['menus'] > 0 || $stats['nodes'] > 0) {
			$this->dispatchEvent('navigation.saved', [
				'kind' => 'import',
				'menus' => $stats['menus'],
				'nodes' => $stats['nodes'],
			]);
		}
		return $stats;
	}

	/**
	 * Return available panel options (`handle => label`) for root-level navigation items.
	 * Hookable by sibling layout or panel modules to provide selectable panel handles.
	 *
	 * @return array<string, string>
	 */
	public function ___panelOptions(MenuDefinition $menu): array
	{
		return [];
	}

	public function entries(): Entries
	{
		$entries = Entries::requireInstance($this);
		$this->registerLazyBlueprints($entries);

		return $entries;
	}

	protected function menuRegistry(): MenuRegistry
	{
		$currentEntries = $this->entries();
		if ($this->boundEntries !== $currentEntries) {
			$this->resetServices($currentEntries);
		}
		if ($this->menuRegistry === null) {
			$this->menuRegistry = new MenuRegistry($currentEntries);
			$this->wire($this->menuRegistry);
		}
		return $this->menuRegistry;
	}

	protected function treeBuilder(): TreeBuilder
	{
		$currentEntries = $this->entries();
		if ($this->boundEntries !== $currentEntries) {
			$this->resetServices($currentEntries);
		}
		if ($this->treeBuilder === null) {
			$this->treeBuilder = new TreeBuilder($currentEntries);
			$this->wire($this->treeBuilder);
			foreach ($this->customAdapters as $adapter) {
				$this->treeBuilder->registerAdapter($adapter);
			}
		}
		return $this->treeBuilder;
	}

	protected function treeCache(): NavigationTreeCache
	{
		if ($this->treeCache === null) {
			$this->treeCache = new NavigationTreeCache();
			$this->wire($this->treeCache);
		}
		return $this->treeCache;
	}

	protected function hierarchyManager(): NodeHierarchyManager
	{
		$currentEntries = $this->entries();
		if ($this->boundEntries !== $currentEntries) {
			$this->resetServices($currentEntries);
		}
		if ($this->hierarchyManager === null) {
			$this->hierarchyManager = new NodeHierarchyManager(
				$currentEntries,
				$this->menuRegistry(),
				$this->treeBuilder(),
			);
			$this->wire($this->hierarchyManager);
		}
		return $this->hierarchyManager;
	}

	protected function breadcrumbBuilder(): BreadcrumbBuilder
	{
		if ($this->breadcrumbBuilder === null) {
			$this->breadcrumbBuilder = new BreadcrumbBuilder();
			$this->wire($this->breadcrumbBuilder);
		}
		return $this->breadcrumbBuilder;
	}

	protected function pageSyncManager(): PageSyncManager
	{
		if ($this->pageSyncManager === null) {
			$this->pageSyncManager = new PageSyncManager(
				$this,
				fn(): MenuRegistry => $this->menuRegistry(),
				fn(): NavigationTreeCache => $this->treeCache(),
			);
			$this->wire($this->pageSyncManager);
		}
		return $this->pageSyncManager;
	}

	protected function porter(): NavigationPorter
	{
		$currentEntries = $this->entries();
		if ($this->boundEntries !== $currentEntries) {
			$this->resetServices($currentEntries);
		}
		if ($this->porter === null) {
			$this->porter = new NavigationPorter(
				$currentEntries,
				$this->menuRegistry(),
				$this->treeBuilder(),
				$this->hierarchyManager(),
			);
			$this->wire($this->porter);
		}
		return $this->porter;
	}

	private function resetServices(?Entries $currentEntries = null): void
	{
		if ($currentEntries === null || $this->boundEntries !== $currentEntries) {
			$this->lazyBlueprintsEntriesObjectId = 0;
		}
		$this->boundEntries = $currentEntries;
		$this->menuRegistry = null;
		$this->treeBuilder = null;
		$this->hierarchyManager = null;
		$this->porter = null;
	}

	public function markup(): MarkupNavigation
	{
		$modules = $this->wire()->modules;
		if ($modules->isInstalled('MarkupNavigation')) {
			$mod = $modules->getModule('MarkupNavigation', ['noPermissionCheck' => true]);
			if ($mod instanceof MarkupNavigation) {
				return $mod;
			}
		}

		$instance = new MarkupNavigation();
		$this->wire($instance);
		return $instance;
	}

	/**
	 * Hook point for navigation lifecycle events (`navigation.saved`, `navigation.reordered`,
	 * `navigation.deleted`). Optional integrations hook after it to deliver webhooks.
	 *
	 * @param array<string, mixed> $payload
	 */
	public function ___dispatchEvent(string $event, array $payload = []): void {}

	public function ___install(): void
	{
		$this->uninstalling = false;
		$entries = Entries::instance($this);
		if ($entries instanceof Entries) {
			NavigationBlueprints::register($entries, true);
			$this->registerLazyBlueprints($entries);
		}
	}

	public function ___upgrade(int|string $fromVersion, int|string $toVersion): void
	{
		unset($fromVersion, $toVersion);
		$this->resetPullDiscoveryCache();
		$this->clearCache();
		$this->wire()->cache->deleteFor(self::CACHE_NAMESPACE);

		$entries = Entries::instance($this);
		if ($entries instanceof Entries) {
			NavigationBlueprints::register($entries, true);
			$this->registerLazyBlueprints($entries);
		}

		$permissions = $this->wire()->permissions;
		$sanitizer = $this->wire()->sanitizer;
		$requiredPermissions = [
			'navigation' => 'Manage navigation menus and nodes',
			'navigation-admin' => 'Create, configure, import, and delete navigation schemas',
		];
		foreach ($requiredPermissions as $permName => $permTitle) {
			$safePerm = $sanitizer->selectorValue($permName);
			$existing = $permissions->get("name={$safePerm}");
			if (!$existing instanceof Permission || !$existing->id) {
				$created = $permissions->add($permName);
				if ($created instanceof Permission && $created->id) {
					$created->title = $permTitle;
					$created->save();
				}
			}
		}
	}

	public function ___uninstall(): void
	{
		foreach ($this->hookIds as $hookId) {
			if ($hookId !== '') {
				$this->removeHook($hookId);
			}
		}
		$this->hookIds = [];
		$this->hooksRegistered = false;
		$this->resetPullDiscoveryCache();
		$this->pageSyncManager?->unregisterHooks();
		$this->unhookIntegrations();
		$this->pageSyncManager = null;

		$entries = Entries::instance($this);
		/** @var array<string, true> $typesToPurge */
		$typesToPurge = [];
		if ($entries instanceof Entries) {
			NavigationBlueprints::register($entries, true);

			$typesToPurge = [
				NavigationBlueprints::TYPE_MENUS => true,
				NavigationBlueprints::TYPE_NODES => true,
			];
			try {
				foreach ($this->menus() as $menuDef) {
					$typesToPurge[$menuDef->nodeBlueprintName()] = true;
				}
			} catch (\Throwable $e) {
				$this->wire()->log->error('Navigation::uninstall failed collecting registered menus: ' . $e->getMessage());
			}

			try {
				$menuEntries = $entries->find('type=' . NavigationBlueprints::TYPE_MENUS . ', include=all, limit=5000');
				foreach ($menuEntries as $menuEntry) {
					if (!$menuEntry instanceof EntryItem) {
						continue;
					}
					$menuDef = MenuDefinition::fromEntryItem($menuEntry);
					if ($menuDef !== null) {
						$typesToPurge[$menuDef->nodeBlueprintName()] = true;
					}
				}
			} catch (\Throwable $e) {
				$this->wire()->log->error('Navigation::uninstall failed inspecting persisted menus: ' . $e->getMessage());
			}

			$registry = $entries->registry();
			foreach (array_keys($registry->all(null, true)) as $bpName) {
				$cleanBpName = (string) $bpName;
				if (NavigationBlueprints::isNavigationType($cleanBpName)) {
					$typesToPurge[$cleanBpName] = true;
				}
			}

			try {
				if ($entries->tableManager()->tablesExist()) {
					$database = $this->wire()->database;
					foreach (['entries_items', 'entries_index', 'entries_history'] as $tableName) {
						$safeTable = $database->escapeTable($tableName);
						$stmt = $database->prepare("SELECT DISTINCT `type` FROM `{$safeTable}` WHERE `type` LIKE 'navigation-%'");
						$database->execute($stmt);
						$fetched = $stmt->fetchAll(\PDO::FETCH_COLUMN);
						if (is_array($fetched)) {
							foreach ($fetched as $dbType) {
								$cleanDbType = trim((string) (is_scalar($dbType) ? $dbType : ''));
								if ($cleanDbType !== '' && NavigationBlueprints::isNavigationType($cleanDbType)) {
									$typesToPurge[$cleanDbType] = true;
								}
							}
						}
					}
				}
			} catch (\Throwable $e) {
				$this->wire()->log->error('Navigation::uninstall failed collecting persisted navigation types: ' . $e->getMessage());
			}
		}

		$this->uninstalling = true;
		$this->wire()->fuel->remove('navigation');

		$permissions = $this->wire()->permissions;
		foreach (['navigation', 'navigation-admin'] as $permName) {
			foreach ($permissions->find("name={$permName}, include=all, limit=20") as $perm) {
				if ($perm && $perm->id) {
					try {
						$permissions->delete($perm);
					} catch (\Throwable $e) {
						$this->wire()->log->error(sprintf(
							'Navigation::uninstall failed deleting permission "%s": %s',
							$permName,
							$e->getMessage()
						));
					}
				}
			}
		}
		$this->wire()->pages->uncacheAll();

		if ($entries instanceof Entries) {
			try {
				$entries->purgeTypes(array_keys($typesToPurge), 'navigation');
			} catch (\Throwable $e) {
				$this->wire()->log->error('Navigation::uninstall failed purging navigation entry types: ' . $e->getMessage());
			}
		}

		$this->treeCache?->clear();
		$this->treeCache = null;
		$this->menuRegistry?->clearCache();
		$this->resetServices(null);
		React::forgetSharedWorkspace('navigation', $this->wire());
		React::forgetSharedWidget('navigation-overview', $this->wire());
		React::forgetDeferredRegistrations($this);
		$reactFuel = $this->wire()->fuel->get('react');
		if ($reactFuel instanceof React) {
			if ($reactFuel->isWorkspacesResolved()) {
				$reactFuel->workspaces()->unregister('navigation');
			}
			if ($reactFuel->isWidgetsResolved()) {
				$reactFuel->widgets()->unregister('navigation-overview');
			}
			if ($reactFuel->isCommandSearchResolved()) {
				$reactFuel->commandSearch()->unregister('navigation');
			}
		}
		$this->wire()->cache->deleteFor(self::CACHE_NAMESPACE);
		$this->wire()->log->delete('navigation');
	}
}
